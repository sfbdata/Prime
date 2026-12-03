"""Protocolo HTTP de ponta a ponta: servidor de verdade em 127.0.0.1, com um motor dublê (sem modelo)."""

from __future__ import annotations

import base64
import http.client
import json
import logging
import socket
import struct
import threading
import time
from dataclasses import replace

import pytest

from facial import configuracao as c
from facial import vida
from facial.configuracao import Configuracao

from .cliente import TOKEN, esperar_no_log, pedir, pedir_json, servidor_no_ar

VETOR = tuple(float(i) / 1000 for i in range(c.TAMANHO_DO_VETOR))

ROSTO = {'x': 0.512, 'y': 0.437, 'largura': 0.391, 'altura': 0.613}


class MotorDuble:
    """Guarda o que recebeu e devolve o resultado combinado."""

    def __init__(self, resultado: vida.Resultado | None = None):
        self.resultado = resultado or vida.Resultado(True, vetor=VETOR)
        self.pose_combinada: dict | None = {'pose': vida.FRENTE, 'rosto': ROSTO}
        self.chamadas: list[tuple[str, list[bytes]]] = []

    def analisar(self, desafio, jpegs):
        self.chamadas.append((desafio, list(jpegs)))
        return self.resultado

    def pose(self, desafio, jpeg):
        self.chamadas.append((desafio, [jpeg]))
        return self.pose_combinada


def quadros_b64(quantidade: int = 8, tamanho: int = 1000) -> list[str]:
    # Bytes quaisquer: o dublê não decodifica JPEG; aqui só importa o protocolo.
    return [base64.b64encode(bytes([i]) * tamanho).decode() for i in range(quantidade)]


@pytest.fixture
def configuracao():
    return Configuracao(token=TOKEN.encode(), endereco='127.0.0.1', porta=0)


@pytest.fixture
def motor():
    return MotorDuble()


@pytest.fixture
def servidor(configuracao, motor):
    with servidor_no_ar(configuracao, motor) as rodando:
        yield rodando


def analisar(servidor, quadros=None, desafio='esquerda', **kwargs):
    corpo = {'desafio': desafio, 'quadros': quadros if quadros is not None else quadros_b64()}
    return pedir_json(servidor, 'POST', '/analisar', corpo, **kwargs)


# Saúde e rotas ---------------------------------------------------------------------------------------------------


def test_saude_sem_token(servidor):
    situacao, dados, resposta = pedir_json(servidor, 'GET', '/saude', token=None)

    assert situacao == 200
    assert resposta.getheader('Content-Type') == 'application/json'
    assert dados == {'ok': True, 'modelos': {'detector': c.MODELO_DETECTOR, 'reconhecedor': c.MODELO_RECONHECEDOR}}


def test_saude_responde_mesmo_sem_token_configurado(configuracao, motor):
    with servidor_no_ar(replace(configuracao, token=b''), motor) as servidor:
        situacao, _, _ = pedir_json(servidor, 'GET', '/saude', token=None)

    assert situacao == 200


@pytest.mark.parametrize(('metodo', 'caminho'), [('GET', '/analisar'), ('POST', '/saude'), ('POST', '/v1/analisar')])
def test_rota_desconhecida_e_404(servidor, metodo, caminho):
    situacao, dados, _ = pedir_json(servidor, metodo, caminho, b'{}')

    assert (situacao, dados) == (404, {'erro': 'nao_encontrado'})


@pytest.mark.parametrize('metodo', ['PUT', 'DELETE', 'OPTIONS', 'PATCH'])
def test_outro_metodo_e_405(servidor, metodo):
    situacao, dados, resposta = pedir_json(servidor, metodo, '/analisar', b'{}')

    assert (situacao, dados) == (405, {'erro': 'metodo_nao_permitido'})
    assert resposta.getheader('Allow') == 'GET, POST'


# Token -----------------------------------------------------------------------------------------------------------


@pytest.mark.parametrize('token', [None, '', 'errado', TOKEN + 'x', TOKEN[:-1]])
def test_sem_token_ou_token_errado_e_401_sem_chamar_o_motor(servidor, motor, token):
    situacao, dados, resposta = analisar(servidor, token=token)

    assert (situacao, dados) == (401, {'erro': 'nao_autorizado'})
    assert resposta.getheader('WWW-Authenticate') == 'Bearer'
    assert motor.chamadas == []


def test_token_sem_o_prefixo_bearer_e_401(servidor):
    situacao, _, _ = analisar(servidor, token=None, cabecalhos={'Authorization': TOKEN})

    assert situacao == 401


@pytest.mark.parametrize('token', [None, '', 'qualquer'])
def test_token_vazio_na_configuracao_e_503_nao_configurado(configuracao, motor, token):
    with servidor_no_ar(replace(configuracao, token=b''), motor) as servidor:
        situacao, dados, _ = analisar(servidor, token=token)

    assert (situacao, dados) == (503, {'erro': 'nao_configurado'})
    assert motor.chamadas == []


# Corpo -----------------------------------------------------------------------------------------------------------


def test_corpo_acima_do_teto_e_413_sem_ler(configuracao, motor):
    with servidor_no_ar(replace(configuracao, teto_do_corpo=2000), motor) as servidor:
        situacao, dados, _ = analisar(servidor)

    assert (situacao, dados) == (413, {'erro': 'corpo_grande_demais'})
    assert motor.chamadas == []


def test_teto_padrao_cabe_12_quadros_no_maximo():
    no_teto = quadros_b64(c.QUADROS_MAXIMOS, c.QUADRO_MAXIMO)
    corpo = ('{"desafio":"esquerda","quadros":["' + '","'.join(no_teto) + '"]}').encode()

    assert len(corpo) <= c.TETO_DO_CORPO


def test_quadro_acima_de_60_kb_e_413(servidor, motor):
    quadros = quadros_b64()
    quadros[2] = base64.b64encode(b'x' * (c.QUADRO_MAXIMO + 1)).decode()

    situacao, dados, _ = analisar(servidor, quadros)

    assert (situacao, dados) == (413, {'erro': 'quadro_grande_demais'})
    assert motor.chamadas == []


def test_quadro_de_exatamente_60_kb_passa(servidor, motor):
    quadros = quadros_b64()
    quadros[0] = base64.b64encode(b'x' * c.QUADRO_MAXIMO).decode()

    situacao, _, _ = analisar(servidor, quadros)

    assert situacao == 200
    assert len(motor.chamadas[0][1][0]) == c.QUADRO_MAXIMO


def test_sem_content_length_e_411(servidor):
    conexao = http.client.HTTPConnection('127.0.0.1', servidor.server_address[1], timeout=10)
    conexao.putrequest('POST', '/analisar')
    conexao.putheader('Authorization', f'Bearer {TOKEN}')
    conexao.putheader('Transfer-Encoding', 'chunked')
    conexao.endheaders()
    conexao.send(b'0\r\n\r\n')
    resposta = conexao.getresponse()

    assert resposta.status == 411
    conexao.close()


@pytest.mark.parametrize(
    'corpo',
    [b'nao e json', b'\xff\xfe', b'[]', b'"texto"', b'{"desafio":"esquerda"}', b'{"desafio":"esquerda","quadros":"x"}',
     b'{"desafio":"esquerda","quadros":[1,2,3,4,5,6]}'],
    ids=['texto', 'binario', 'lista', 'string', 'sem_quadros', 'quadros_texto', 'quadros_numeros'],
)
def test_json_invalido_e_400(servidor, motor, corpo):
    situacao, dados, _ = pedir_json(servidor, 'POST', '/analisar', corpo)

    assert (situacao, dados) == (400, {'erro': 'json_invalido'})
    assert motor.chamadas == []


def test_json_aninhado_fundo_demais_e_400_sem_derrubar_o_servidor(servidor, motor):
    # 150 mil colchetes abertos e fechados (300 KB, abaixo do teto): estoura a pilha do decodificador (RecursionError).
    corpo = b'{"desafio":"esquerda","quadros":' + b'[' * 150_000 + b']' * 150_000 + b'}'

    situacao, dados, _ = pedir_json(servidor, 'POST', '/analisar', corpo)

    assert (situacao, dados) == (400, {'erro': 'json_invalido'})
    assert motor.chamadas == []
    situacao, _, _ = pedir_json(servidor, 'GET', '/saude', token=None)
    assert situacao == 200


@pytest.mark.parametrize('desafio', [None, '', 'cima', 'ESQUERDA', 1])
def test_desafio_fora_do_protocolo_e_400(servidor, motor, desafio):
    situacao, dados, _ = analisar(servidor, desafio=desafio)

    assert (situacao, dados) == (400, {'erro': 'desafio_invalido'})
    assert motor.chamadas == []


@pytest.mark.parametrize('quantidade', [0, c.QUADROS_MINIMOS - 1, c.QUADROS_MAXIMOS + 1])
def test_quantidade_fora_de_6_a_12_e_recusa_quadros_invalidos(servidor, motor, quantidade):
    situacao, dados, _ = analisar(servidor, quadros_b64(quantidade))

    assert (situacao, dados) == (200, {'ok': False, 'motivo': 'quadros_invalidos'})
    assert motor.chamadas == []


def test_base64_ilegivel_e_recusa_quadros_invalidos(servidor, motor):
    quadros = quadros_b64()
    quadros[4] = 'isto não é base64!'

    situacao, dados, _ = analisar(servidor, quadros)

    assert (situacao, dados) == (200, {'ok': False, 'motivo': 'quadros_invalidos'})
    assert motor.chamadas == []


# Análise ---------------------------------------------------------------------------------------------------------


def test_caminho_feliz_devolve_o_vetor_e_a_vida(servidor, motor):
    quadros = quadros_b64(8)

    situacao, dados, resposta = analisar(servidor, quadros, desafio='direita')

    assert situacao == 200
    assert resposta.getheader('Cache-Control') == 'no-store'
    assert dados == {'ok': True, 'vetor': list(VETOR), 'vida': {'passou': True}}
    assert motor.chamadas == [('direita', [base64.b64decode(q) for q in quadros])]


@pytest.mark.parametrize('motivo', [
    vida.SEM_ROSTO, vida.MAIS_DE_UM_ROSTO, vida.ROSTO_PEQUENO, vida.DESAFIO_NAO_CUMPRIDO, vida.QUADROS_IGUAIS,
    vida.ROSTOS_DIFERENTES, vida.QUADROS_INVALIDOS,
])
def test_recusa_do_motor_volta_com_o_motivo(configuracao, motivo):
    with servidor_no_ar(configuracao, MotorDuble(vida.Resultado.recusa(motivo))) as servidor:
        situacao, dados, _ = analisar(servidor)

    assert (situacao, dados) == (200, {'ok': False, 'motivo': motivo})


def test_defeito_no_motor_e_500_sem_detalhe(configuracao):
    class MotorQuebrado:
        def analisar(self, desafio, jpegs):
            raise RuntimeError('detalhe que não pode sair')

    with servidor_no_ar(configuracao, MotorQuebrado()) as servidor:
        situacao, dados, _ = analisar(servidor)

    assert (situacao, dados) == (500, {'erro': 'erro_interno'})


def test_vaga_ocupada_e_503_ocupado(configuracao, motor):
    with servidor_no_ar(replace(configuracao, espera_na_fila=0.1), motor) as servidor:
        servidor.vaga.acquire()
        try:
            situacao, dados, resposta = analisar(servidor)
        finally:
            servidor.vaga.release()

    assert (situacao, dados) == (503, {'erro': 'ocupado'})
    assert resposta.getheader('Retry-After') == '5'
    assert motor.chamadas == []


def test_uma_analise_por_vez(configuracao):
    dentro = threading.Event()
    soltar = threading.Event()
    simultaneas = []

    class MotorLento(MotorDuble):
        ativas = 0

        def analisar(self, desafio, jpegs):
            MotorLento.ativas += 1
            simultaneas.append(MotorLento.ativas)
            dentro.set()
            soltar.wait(5)
            MotorLento.ativas -= 1
            return self.resultado

    with servidor_no_ar(configuracao, MotorLento()) as servidor:
        primeira = threading.Thread(target=analisar, args=(servidor,))
        primeira.start()
        dentro.wait(5)
        segunda = threading.Thread(target=analisar, args=(servidor,))
        segunda.start()
        soltar.set()
        primeira.join(10)
        segunda.join(10)

    assert simultaneas == [1, 1]


# Pose de um quadro -----------------------------------------------------------------------------------------------


def consultar_pose(servidor, quadro=None, desafio='esquerda', **kwargs):
    corpo = {'desafio': desafio, 'quadro': quadro if quadro is not None else quadros_b64(1)[0]}
    return pedir_json(servidor, 'POST', '/pose', corpo, **kwargs)


@pytest.mark.parametrize('pose', [
    vida.FRENTE, vida.VIRADO, vida.OPOSTO, vida.TRANSICAO, vida.SEM_ROSTO, vida.MAIS_DE_UM_ROSTO, vida.ROSTO_PEQUENO,
])
def test_pose_devolve_so_a_pose(servidor, motor, pose):
    motor.pose_combinada = {'pose': pose}

    situacao, dados, resposta = consultar_pose(servidor, desafio='direita')

    assert (situacao, dados) == (200, {'pose': pose})
    assert resposta.getheader('Cache-Control') == 'no-store'
    assert motor.chamadas == [('direita', [base64.b64decode(quadros_b64(1)[0])])]


@pytest.mark.parametrize('token', [None, 'errado'])
def test_pose_sem_token_ou_com_token_errado_e_401(servidor, motor, token):
    situacao, dados, _ = consultar_pose(servidor, token=token)

    assert (situacao, dados) == (401, {'erro': 'nao_autorizado'})
    assert motor.chamadas == []


def test_pose_com_token_vazio_na_configuracao_e_503_nao_configurado(configuracao, motor):
    with servidor_no_ar(replace(configuracao, token=b''), motor) as servidor:
        situacao, dados, _ = consultar_pose(servidor)

    assert (situacao, dados) == (503, {'erro': 'nao_configurado'})


@pytest.mark.parametrize(
    ('corpo', 'erro'),
    [
        (b'nao e json', 'json_invalido'),
        (b'[]', 'json_invalido'),
        (b'{"desafio":"esquerda"}', 'json_invalido'),
        (b'{"desafio":"esquerda","quadro":["x"]}', 'json_invalido'),
        (b'{"desafio":"cima","quadro":"eHh4"}', 'desafio_invalido'),
        (b'{"desafio":"esquerda","quadro":"isto nao e base64!"}', 'quadro_invalido'),
    ],
    ids=['texto', 'lista', 'sem_quadro', 'quadro_lista', 'desafio', 'base64'],
)
def test_pose_com_pedido_errado_e_400_sem_chamar_o_motor(servidor, motor, corpo, erro):
    situacao, dados, _ = pedir_json(servidor, 'POST', '/pose', corpo)

    assert (situacao, dados) == (400, {'erro': erro})
    assert motor.chamadas == []


def test_pose_de_quadro_que_o_motor_nao_decodifica_e_400_quadro_invalido(servidor, motor):
    motor.pose_combinada = None

    assert consultar_pose(servidor)[:2] == (400, {'erro': 'quadro_invalido'})


def test_pose_com_quadro_acima_de_60_kb_e_413(servidor, motor):
    situacao, dados, _ = consultar_pose(servidor, base64.b64encode(b'x' * (c.QUADRO_MAXIMO + 1)).decode())

    assert (situacao, dados) == (413, {'erro': 'quadro_grande_demais'})
    assert motor.chamadas == []


def test_pose_e_analise_nao_disputam_a_vaga(configuracao, motor):
    with servidor_no_ar(replace(configuracao, espera_na_fila=0.1), motor) as servidor:
        with servidor.vaga:
            assert consultar_pose(servidor)[0] == 200
        with servidor.vaga_da_pose:
            assert analisar(servidor)[0] == 200


def test_fila_de_poses_cheia_e_503_na_hora_e_a_analise_segue(configuracao, motor):
    with servidor_no_ar(replace(configuracao, poses_simultaneas=1), motor) as servidor:
        with servidor.poses:
            situacao, dados, _ = consultar_pose(servidor)
            assert analisar(servidor)[0] == 200
        assert consultar_pose(servidor)[0] == 200, 'o lugar volta depois de cada consulta'

    assert (situacao, dados) == (503, {'erro': 'ocupado'})


def test_o_lugar_da_pose_volta_mesmo_com_erro(configuracao, motor):
    with servidor_no_ar(replace(configuracao, poses_simultaneas=1), motor) as servidor:
        assert pedir_json(servidor, 'POST', '/pose', b'{}')[0] == 400
        assert consultar_pose(servidor)[0] == 200


def test_sempre_sobram_conexoes_para_as_analises():
    assert c.CONEXOES_SIMULTANEAS - c.POSES_SIMULTANEAS >= 8


def test_pose_leva_a_posicao_do_rosto(servidor):
    assert consultar_pose(servidor)[:2] == (200, {'pose': vida.FRENTE, 'rosto': ROSTO})


def test_pose_que_deu_certo_nao_enche_o_log_e_o_quadro_nunca_sai(servidor, caplog):
    quadro = quadros_b64(1)[0]
    with caplog.at_level(logging.DEBUG, logger='facial'):
        consultar_pose(servidor, quadro)
        esperar_no_log(caplog, 'resultado=frente')

    linhas = [r for r in caplog.records if 'POST /pose' in r.getMessage()]
    assert [r.levelno for r in linhas] == [logging.DEBUG]
    assert quadro[:40] not in caplog.text
    for valor in ROSTO.values():
        assert str(valor) not in caplog.text


def test_recusa_esperada_da_pose_fica_em_depuracao_e_o_401_nao(configuracao, motor, caplog):
    with servidor_no_ar(replace(configuracao, poses_simultaneas=1), motor) as servidor:
        with caplog.at_level(logging.DEBUG, logger='facial'):
            pedir_json(servidor, 'POST', '/pose', b'{}')
            with servidor.poses:
                consultar_pose(servidor)
            consultar_pose(servidor, token='errado')
            esperar_no_log(caplog, 'json_invalido', 'ocupado', 'nao_autorizado')

    niveis = {r.getMessage().rsplit('=', 1)[1]: r.levelno for r in caplog.records if 'POST /pose' in r.getMessage()}
    assert niveis == {'json_invalido': logging.DEBUG, 'ocupado': logging.DEBUG, 'nao_autorizado': logging.INFO}


def test_cliente_que_desiste_no_meio_nao_gera_traceback(configuracao, caplog, capsys):
    dentro, soltar = threading.Event(), threading.Event()

    class MotorLento(MotorDuble):
        def pose(self, desafio, jpeg):
            dentro.set()
            soltar.wait(5)
            return super().pose(desafio, jpeg)

    corpo = json.dumps({'desafio': 'esquerda', 'quadro': quadros_b64(1)[0]}).encode()
    with servidor_no_ar(configuracao, MotorLento()) as servidor:
        with caplog.at_level(logging.INFO, logger='facial'):
            conexao = socket.create_connection(servidor.server_address)
            conexao.sendall(b'POST /pose HTTP/1.1\r\nAuthorization: Bearer ' + TOKEN.encode()
                            + b'\r\nContent-Length: ' + str(len(corpo)).encode() + b'\r\n\r\n' + corpo)
            assert dentro.wait(5)
            # Fecha com RST, como quem cai no meio: a escrita da resposta falha na hora.
            conexao.setsockopt(socket.SOL_SOCKET, socket.SO_LINGER, struct.pack('ii', 1, 0))
            conexao.close()
            time.sleep(0.1)
            soltar.set()
            esperar_no_log(caplog, 'o cliente desistiu')
        assert consultar_pose(servidor)[0] == 200

    assert 'o cliente desistiu' in caplog.text
    assert 'Traceback' not in capsys.readouterr().err + caplog.text


# Log -------------------------------------------------------------------------------------------------------------


def test_log_so_tem_rota_situacao_tempo_quantidade_e_resultado(servidor, caplog):
    quadros = quadros_b64(7)
    with caplog.at_level(logging.INFO, logger='facial'):
        analisar(servidor, quadros)
        esperar_no_log(caplog, 'resultado=ok')

    assert 'POST /analisar 200 ms=' in caplog.text
    assert 'quadros=7 resultado=ok' in caplog.text
    for quadro in quadros:
        assert quadro[:40] not in caplog.text
    assert str(VETOR[5]) not in caplog.text
    assert TOKEN not in caplog.text


def test_log_da_recusa_leva_so_o_motivo(configuracao, caplog):
    with servidor_no_ar(configuracao, MotorDuble(vida.Resultado.recusa(vida.SEM_ROSTO))) as servidor:
        with caplog.at_level(logging.INFO, logger='facial'):
            analisar(servidor)
            esperar_no_log(caplog, 'resultado=sem_rosto')

    assert 'resultado=sem_rosto' in caplog.text


def test_log_do_defeito_leva_so_o_tipo_da_excecao(configuracao, caplog):
    class MotorQuebrado:
        def analisar(self, desafio, jpegs):
            raise RuntimeError('detalhe que não pode sair')

    with servidor_no_ar(configuracao, MotorQuebrado()) as servidor:
        with caplog.at_level(logging.INFO, logger='facial'):
            analisar(servidor)
            esperar_no_log(caplog, 'resultado=erro_interno')

    assert 'RuntimeError' in caplog.text
    assert 'detalhe que não pode sair' not in caplog.text


# Configuração ----------------------------------------------------------------------------------------------------


def test_configuracao_do_ambiente():
    configuracao = Configuracao.do_ambiente({'PONTO_FACIAL_TOKEN': '  abc  \n', 'PONTO_FACIAL_PORTA': '9090'})

    assert configuracao.token == b'abc'
    assert configuracao.porta == 9090
    assert 'abc' not in repr(configuracao)


def test_configuracao_sem_ambiente_fica_sem_token():
    configuracao = Configuracao.do_ambiente({})

    assert configuracao.token == b''
    assert configuracao.porta == 8080
