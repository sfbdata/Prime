"""Servidor HTTP do serviço facial do Ponto (spec docs/specs/facial-sem-fornecedor-m19-1.md, seção 3), só com a
biblioteca padrão, no molde do validador-pdf.

- `GET /saude` (sem token): `{"ok": true}` com o nome dos modelos carregados.
- `POST /analisar` (com `Authorization: Bearer <PONTO_FACIAL_TOKEN>`): corpo JSON
  `{"desafio": "esquerda"|"direita", "quadros": ["<jpeg base64>", ...]}`, de 6 a 12 quadros de até 60 KB cada.
  Resposta 200: `{"ok": true, "vetor": [128 números], "vida": {"passou": true}}` ou `{"ok": false, "motivo": ...}`
  (motivos em `vida`). Erro do pedido: `{"erro": ...}` com 400, 401, 404, 405, 411, 413, 500 ou 503.
- `POST /pose` (com o mesmo token): corpo JSON `{"desafio": "esquerda"|"direita", "quadro": "<jpeg base64>"}`, um quadro
  de até 60 KB. Resposta 200: `{"pose": ...}` com `frente`, `virado`, `oposto`, `transicao`, `sem_rosto`,
  `mais_de_um_rosto` ou `rosto_pequeno` (`vida.pose`). Com exatamente um rosto, vai também
  `"rosto": {"x", "y", "largura", "altura"}` (`vida.posicao_do_rosto`), que nunca vai a log. Quadro que não é um JPEG aceito: 400 `quadro_invalido`. É só a
  detecção, para a tela guiar a pessoa ao vivo; quem decide é sempre o `/analisar`.

Token comparado em tempo constante; token vazio na configuração = 503 `nao_configurado` (nunca aceita chamada sem
token). Corpo até 1 MB e cada quadro até 60 KB (413). Uma análise por vez, com fila curta (503 `ocupado`). As consultas de
pose não disputam essa vaga: têm detector e fila próprios, até 8 ao mesmo tempo (503 `ocupado` acima disso). Até 16
conexões abertas, 8 delas sempre livres para as análises, e 10 s para o pedido inteiro chegar.

Nada é gravado: os quadros e o vetor só existem em memória durante o pedido. O log tem só rota, situação, tempo,
quantidade de quadros e o resultado (`ok` ou o motivo); nunca imagem, base64, vetor, caixa ou ponto do rosto. Na
consulta de pose, a resposta certa, o 400 e o `ocupado` só saem no nível de depuração (a tela faz até 3 por segundo).
"""

from __future__ import annotations

import base64
import binascii
import hmac
import io
import json
import logging
import socket
import sys
import threading
import time
from http import HTTPStatus
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlsplit

from . import configuracao as c
from . import vida
from .configuracao import Configuracao

log = logging.getLogger('facial.servidor')


class Resposta(Exception):
    """Interrompe o atendimento com uma resposta JSON de erro pronta."""

    def __init__(self, situacao: int, erro: str, cabecalhos: dict[str, str] | None = None):
        super().__init__(erro)
        self.situacao = situacao
        self.erro = erro
        self.cabecalhos = cabecalhos or {}


class ServidorFacial(ThreadingHTTPServer):
    daemon_threads = True

    def __init__(self, configuracao: Configuracao, motor):
        """`motor` tem `analisar(desafio, jpegs) -> vida.Resultado` e `pose(desafio, jpeg) -> dict | None` (o `motor.Motor`
        de verdade, ou um dublê)."""
        self.configuracao = configuracao
        self.motor = motor
        self.vaga = threading.BoundedSemaphore(1)
        self.vaga_da_pose = threading.Lock()
        self.poses = threading.BoundedSemaphore(configuracao.poses_simultaneas)
        self.conexoes = threading.BoundedSemaphore(configuracao.conexoes_simultaneas)
        super().__init__((configuracao.endereco, configuracao.porta), Manipulador)

    def process_request(self, request, client_address):
        # Roda no fio que aceita as conexões: nunca espera. Sem lugar, fecha a conexão nova sem resposta.
        if not self.conexoes.acquire(blocking=False):
            log.warning('conexao recusada: %d conexoes abertas', self.configuracao.conexoes_simultaneas)
            self.shutdown_request(request)
            return
        try:
            super().process_request(request, client_address)
        except BaseException:
            self.conexoes.release()
            raise

    def process_request_thread(self, request, client_address):
        try:
            super().process_request_thread(request, client_address)
        finally:
            self.conexoes.release()

    def handle_error(self, request, client_address):
        # Quem pediu desistiu (o PHP tem prazo): uma linha, sem o traceback da biblioteca padrão.
        if isinstance(sys.exception(), ConnectionError):
            log.info('o cliente desistiu antes do fim da resposta')
            return
        super().handle_error(request, client_address)


class _LeitorComPrazo(io.RawIOBase):
    """Leitura do socket presa ao prazo do pedido inteiro, não só ao de cada leitura (como no validador-pdf)."""

    def __init__(self, soquete: socket.socket, manipulador: Manipulador):
        super().__init__()
        self._soquete = soquete
        self._manipulador = manipulador

    def readable(self) -> bool:
        return True

    def readinto(self, destino) -> int:
        restante = self._manipulador.prazo - time.monotonic()
        if restante <= 0:
            raise TimeoutError('prazo do pedido esgotado')
        self._soquete.settimeout(min(restante, self._manipulador.timeout))
        try:
            return self._soquete.recv_into(destino)
        finally:
            self._soquete.settimeout(self._manipulador.timeout)


class Manipulador(BaseHTTPRequestHandler):
    server: ServidorFacial
    server_version = 'facial-ponto'
    sys_version = ''
    timeout = 10
    prazo = 0.0
    _respondendo = False

    def setup(self):
        super().setup()
        self.rfile.close()
        self.rfile = io.BufferedReader(_LeitorComPrazo(self.connection, self))

    def handle_one_request(self):
        self.prazo = time.monotonic() + self.server.configuracao.prazo_do_pedido
        self._respondendo = False
        super().handle_one_request()

    # Respostas ------------------------------------------------------------------------------------------

    def _enviar_json(self, situacao: int, dados: dict, cabecalhos: dict[str, str] | None = None) -> None:
        corpo = json.dumps(dados, ensure_ascii=False, separators=(',', ':')).encode('utf-8')
        self._respondendo = True
        self.send_response(situacao)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(corpo)))
        self.send_header('Cache-Control', 'no-store')
        self.send_header('X-Content-Type-Options', 'nosniff')
        for nome, valor in (cabecalhos or {}).items():
            self.send_header(nome, valor)
        self.end_headers()
        if self.command != 'HEAD':
            self.wfile.write(corpo)

    def _enviar_erro(self, resposta: Resposta) -> None:
        self._enviar_json(resposta.situacao, {'erro': resposta.erro}, resposta.cabecalhos)

    def log_message(self, formato, *argumentos):  # noqa: D401 (o log padrão traz o caminho e o IP; o nosso é outro)
        return

    def _registrar(self, situacao: int, inicio: float, quadros: int, resultado: str, nivel: int = logging.INFO) -> None:
        rota = urlsplit(self.path).path if self.path else '-'
        log.log(
            nivel, '%s %s %d ms=%d quadros=%d resultado=%s',
            self.command[:16], rota[:64], situacao, int((time.monotonic() - inicio) * 1000), quadros, resultado,
        )

    # Rotas ----------------------------------------------------------------------------------------------

    def do_GET(self):  # noqa: N802 (nome da biblioteca padrão)
        inicio = time.monotonic()
        if urlsplit(self.path).path != '/saude':
            self._enviar_erro(Resposta(HTTPStatus.NOT_FOUND, 'nao_encontrado'))
            self._registrar(HTTPStatus.NOT_FOUND, inicio, 0, 'nao_encontrado')
            return
        self._enviar_json(HTTPStatus.OK, {
            'ok': True,
            'modelos': {'detector': c.MODELO_DETECTOR, 'reconhecedor': c.MODELO_RECONHECEDOR},
        })

    def do_POST(self):  # noqa: N802
        inicio = time.monotonic()
        quadros = 0
        rota = ''
        try:
            rota = urlsplit(self.path).path
            if rota not in ('/analisar', '/pose'):
                raise Resposta(HTTPStatus.NOT_FOUND, 'nao_encontrado')
            self._autenticar()
            if rota == '/pose':
                quadros = 1
                dados = self._consultar_pose()
                descricao, nivel = dados['pose'], logging.DEBUG
            else:
                desafio, jpegs = ler_pedido(self._ler_corpo(), self.server.configuracao)
                if jpegs is None:
                    resultado = vida.Resultado.recusa(vida.QUADROS_INVALIDOS)
                else:
                    quadros = len(jpegs)
                    resultado = self._analisar_na_vaga(desafio, jpegs)
                dados, descricao, nivel = resultado.para_json(), 'ok' if resultado.ok else str(resultado.motivo), logging.INFO
        except Resposta as resposta:
            if resposta.situacao in (HTTPStatus.UNAUTHORIZED, HTTPStatus.SERVICE_UNAVAILABLE,
                                     HTTPStatus.REQUEST_ENTITY_TOO_LARGE, HTTPStatus.LENGTH_REQUIRED,
                                     HTTPStatus.NOT_FOUND):
                # O corpo pode não ter sido lido: fecha a conexão para não ler o resto como outro pedido.
                self.close_connection = True
            self._enviar_erro(resposta)
            # Na pose, pedido recusado e fila cheia são esperados: a tela repete várias vezes por segundo.
            esperada = rota == '/pose' and (resposta.situacao == HTTPStatus.BAD_REQUEST or resposta.erro == 'ocupado')
            self._registrar(resposta.situacao, inicio, quadros, resposta.erro, logging.DEBUG if esperada else logging.INFO)
            return
        except (TimeoutError, ConnectionError):
            raise  # prazo do pedido ou cliente que desistiu: a conexão fecha sem resposta
        except Exception as erro:  # noqa: BLE001 (defeito: 500, nunca o traceback, que pode trazer dado do pedido)
            self._erro_inesperado(erro, inicio, quadros)
            return
        self._enviar_json(HTTPStatus.OK, dados)
        self._registrar(HTTPStatus.OK, inicio, quadros, descricao, nivel)

    def _erro_inesperado(self, erro: Exception, inicio: float, quadros: int) -> None:
        # Só o tipo vai para o log: a mensagem de uma exceção pode trazer dado do pedido.
        log.error('erro inesperado no atendimento: %s', type(erro).__name__)
        self.close_connection = True
        if self._respondendo:
            return
        try:
            self._enviar_erro(Resposta(HTTPStatus.INTERNAL_SERVER_ERROR, 'erro_interno'))
        except OSError:
            return
        self._registrar(HTTPStatus.INTERNAL_SERVER_ERROR, inicio, quadros, 'erro_interno')

    def __getattr__(self, nome: str):
        # Todo método fora de GET e POST responde 405 em JSON (a biblioteca padrão responderia 501 em HTML).
        if nome.startswith('do_'):
            return self._metodo_nao_permitido
        raise AttributeError(nome)

    def _metodo_nao_permitido(self):
        inicio = time.monotonic()
        self.close_connection = True
        self._enviar_erro(Resposta(HTTPStatus.METHOD_NOT_ALLOWED, 'metodo_nao_permitido', {'Allow': 'GET, POST'}))
        self._registrar(HTTPStatus.METHOD_NOT_ALLOWED, inicio, 0, 'metodo_nao_permitido')

    # Etapas ---------------------------------------------------------------------------------------------

    def _autenticar(self) -> None:
        esperado = self.server.configuracao.token
        enviado = self.headers.get('Authorization', '')
        prefixo = 'Bearer '
        token = enviado[len(prefixo):].strip().encode('utf-8', 'replace') if enviado.startswith(prefixo) else b''
        # compare_digest roda sempre, mesmo com o token vazio, para o tempo não denunciar nada.
        confere = hmac.compare_digest(token, esperado)
        if not esperado:
            raise Resposta(HTTPStatus.SERVICE_UNAVAILABLE, 'nao_configurado')
        if not confere:
            raise Resposta(HTTPStatus.UNAUTHORIZED, 'nao_autorizado', {'WWW-Authenticate': 'Bearer'})

    def _ler_corpo(self) -> bytes:
        if self.headers.get('Transfer-Encoding'):
            raise Resposta(HTTPStatus.LENGTH_REQUIRED, 'tamanho_ausente')
        declarado = self.headers.get('Content-Length')
        try:
            tamanho = int(declarado) if declarado is not None else -1
        except ValueError:
            tamanho = -1
        if tamanho < 0:
            raise Resposta(HTTPStatus.LENGTH_REQUIRED, 'tamanho_ausente')
        if tamanho > self.server.configuracao.teto_do_corpo:
            raise Resposta(HTTPStatus.REQUEST_ENTITY_TOO_LARGE, 'corpo_grande_demais')
        corpo = self.rfile.read(tamanho)
        if len(corpo) != tamanho:
            self.close_connection = True
            raise Resposta(HTTPStatus.BAD_REQUEST, 'json_invalido')
        return corpo

    def _analisar_na_vaga(self, desafio: str, jpegs: list[bytes]) -> vida.Resultado:
        if not self.server.vaga.acquire(timeout=self.server.configuracao.espera_na_fila):
            raise Resposta(HTTPStatus.SERVICE_UNAVAILABLE, 'ocupado', {'Retry-After': '5'})
        try:
            return self.server.motor.analisar(desafio, jpegs)
        finally:
            self.server.vaga.release()

    def _consultar_pose(self) -> dict:
        # O lugar é pedido antes de ler o corpo: a consulta que sobra não segura a conexão de uma análise.
        if not self.server.poses.acquire(blocking=False):
            raise Resposta(HTTPStatus.SERVICE_UNAVAILABLE, 'ocupado', {'Retry-After': '1'})
        try:
            desafio, jpeg = ler_pedido_da_pose(self._ler_corpo(), self.server.configuracao)
            with self.server.vaga_da_pose:
                pose = self.server.motor.pose(desafio, jpeg)
        finally:
            self.server.poses.release()
        if pose is None:
            raise Resposta(HTTPStatus.BAD_REQUEST, 'quadro_invalido')
        return pose


def ler_pedido(corpo: bytes, configuracao: Configuracao) -> tuple[str, list[bytes] | None]:
    """O desafio e os quadros já decodificados do base64.

    Formato errado é 400 (`json_invalido` ou `desafio_invalido`); quadro acima do teto é 413 (`quadro_grande_demais`).
    Quantidade fora de 6 a 12 ou base64 ilegível não é erro do pedido: os quadros voltam None, e a resposta é a recusa
    `quadros_invalidos`, sem passar pelo motor.
    """
    dados = _ler_json(corpo)
    if not isinstance(dados.get('quadros'), list):
        raise Resposta(HTTPStatus.BAD_REQUEST, 'json_invalido')
    if dados.get('desafio') not in vida.DESAFIOS:
        raise Resposta(HTTPStatus.BAD_REQUEST, 'desafio_invalido')
    quadros = dados['quadros']
    if not all(isinstance(q, str) for q in quadros):
        raise Resposta(HTTPStatus.BAD_REQUEST, 'json_invalido')
    _recusar_base64_grande(quadros, configuracao)
    if not c.QUADROS_MINIMOS <= len(quadros) <= c.QUADROS_MAXIMOS:
        return dados['desafio'], None
    return dados['desafio'], _do_base64(quadros, configuracao)


def ler_pedido_da_pose(corpo: bytes, configuracao: Configuracao) -> tuple[str, bytes]:
    """O desafio e o quadro já decodificado do base64, com os mesmos erros do `ler_pedido`; base64 ilegível é 400
    `quadro_invalido`."""
    dados = _ler_json(corpo)
    if not isinstance(dados.get('quadro'), str):
        raise Resposta(HTTPStatus.BAD_REQUEST, 'json_invalido')
    if dados.get('desafio') not in vida.DESAFIOS:
        raise Resposta(HTTPStatus.BAD_REQUEST, 'desafio_invalido')
    _recusar_base64_grande([dados['quadro']], configuracao)
    jpegs = _do_base64([dados['quadro']], configuracao)
    if jpegs is None:
        raise Resposta(HTTPStatus.BAD_REQUEST, 'quadro_invalido')
    return dados['desafio'], jpegs[0]


def _ler_json(corpo: bytes) -> dict:
    try:
        dados = json.loads(corpo)
    except (UnicodeDecodeError, ValueError, RecursionError):
        # RecursionError: JSON aninhado fundo demais ([[[[...]]]]) estoura a pilha do decodificador.
        raise Resposta(HTTPStatus.BAD_REQUEST, 'json_invalido') from None
    if not isinstance(dados, dict):
        raise Resposta(HTTPStatus.BAD_REQUEST, 'json_invalido')
    return dados


def _recusar_base64_grande(quadros: list[str], configuracao: Configuracao) -> None:
    # O base64 de N bytes tem 4 * ceil(N / 3) caracteres: acima disso, nem decodifica.
    teto_em_base64 = 4 * -(-configuracao.quadro_maximo // 3)
    if any(len(q) > teto_em_base64 for q in quadros):
        raise Resposta(HTTPStatus.REQUEST_ENTITY_TOO_LARGE, 'quadro_grande_demais')


def _do_base64(quadros: list[str], configuracao: Configuracao) -> list[bytes] | None:
    """Os bytes de cada quadro, ou None se algum não for base64."""
    try:
        jpegs = [base64.b64decode(q, validate=True) for q in quadros]
    except (binascii.Error, ValueError):
        return None
    if any(len(j) > configuracao.quadro_maximo for j in jpegs):
        raise Resposta(HTTPStatus.REQUEST_ENTITY_TOO_LARGE, 'quadro_grande_demais')
    return jpegs
