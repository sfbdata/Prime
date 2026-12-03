"""Prova de vida, separada do detector: funções puras sobre as detecções do YuNet e os vetores do SFace.

Nada aqui abre modelo nem decodifica imagem: o `motor` faz isso e entrega o que foi detectado. Os testes montam as
detecções à mão (testes/test_vida.py), um caso para cada motivo e o caminho feliz.

Regras (spec docs/specs/facial-sem-fornecedor-m19-1.md, seção 3, e decisão P3):
1. exatamente 1 rosto por quadro, com confiança e tamanho mínimos;
2. um trecho de frente no começo e outro no fim (QUADROS_DE_FRENTE_MINIMOS seguidos cada um); entre eles, o giro
   para o lado do desafio (QUADROS_GIRADOS_MINIMOS), com quadro de frente ou de transição tolerado no meio; nenhum
   quadro virado para o lado oposto;
3. nenhum par de quadros praticamente igual (foto parada ou o mesmo quadro reenviado);
4. todos os quadros do mesmo rosto: a âncora é o primeiro quadro de frente; os quadros de frente, comparados com a
   âncora e entre si (todos os pares), com o limiar de mesma pessoa; os outros, só com a âncora, com um limiar mais
   baixo (o giro tira semelhança).
O vetor devolvido é a média dos vetores dos quadros de frente, normalizada (L2), só depois da regra 4.

Convenção de lado (importante): o servidor NÃO espelha a imagem. Ele recebe o quadro como a câmera entrega, como numa
foto tirada por outra pessoa: o olho esquerdo de quem bate o ponto aparece do lado DIREITO da imagem. "Esquerda" e
"direita" são sempre da pessoa: quando ela vira o rosto para a esquerda dela, o nariz anda para a direita da imagem
(giro positivo). A pré-visualização da câmera no navegador costuma ser espelhada (como um espelho), e isso é só
aparência: o front precisa desenhar no canvas o quadro SEM espelho. Quadro espelhado inverte o lado, e quem vira
para o lado pedido recebe "desafio_nao_cumprido".
"""

from __future__ import annotations

from collections.abc import Callable, Sequence
from dataclasses import dataclass

import numpy as np

from . import configuracao as c

DESAFIOS = ('esquerda', 'direita')

SEM_ROSTO = 'sem_rosto'
MAIS_DE_UM_ROSTO = 'mais_de_um_rosto'
ROSTO_PEQUENO = 'rosto_pequeno'
DESAFIO_NAO_CUMPRIDO = 'desafio_nao_cumprido'
QUADROS_IGUAIS = 'quadros_iguais'
ROSTOS_DIFERENTES = 'rostos_diferentes'
QUADROS_INVALIDOS = 'quadros_invalidos'

# Classe de cada quadro pelo giro, já no sentido do desafio.
FRENTE = 'frente'
VIRADO = 'virado'
OPOSTO = 'oposto'
TRANSICAO = 'transicao'


@dataclass(frozen=True)
class Deteccao:
    """Um rosto achado pelo YuNet: caixa, os 5 pontos e a confiança.

    `linha` guarda os 15 números do YuNet como vieram (o SFace precisa deles para alinhar o rosto). Os pontos seguem a
    ordem do YuNet (olhos, nariz, cantos da boca), mas o giro não depende de qual olho vem primeiro.
    """

    x: float
    y: float
    largura: float
    altura: float
    pontos: tuple[tuple[float, float], ...]
    confianca: float
    linha: tuple[float, ...] = ()

    @staticmethod
    def da_linha(linha: Sequence[float]) -> Deteccao:
        valores = tuple(float(v) for v in linha)
        pontos = tuple((valores[4 + 2 * i], valores[5 + 2 * i]) for i in range(5))
        return Deteccao(valores[0], valores[1], valores[2], valores[3], pontos, valores[14], valores)


@dataclass(frozen=True)
class QuadroDetectado:
    largura: int
    altura: int
    rostos: tuple[Deteccao, ...]


@dataclass(frozen=True)
class Resultado:
    ok: bool
    motivo: str | None = None
    vetor: tuple[float, ...] = ()

    @staticmethod
    def recusa(motivo: str) -> Resultado:
        return Resultado(False, motivo)

    def para_json(self) -> dict:
        if self.ok:
            return {'ok': True, 'vetor': list(self.vetor), 'vida': {'passou': True}}
        return {'ok': False, 'motivo': self.motivo}


def giro(rosto: Deteccao) -> float:
    """Giro do rosto, sem unidade: positivo quando a pessoa vira para a ESQUERDA dela (nariz para a direita da imagem).

    Medido no eixo dos olhos (não no eixo x da imagem), para a cabeça inclinada não virar giro: o deslocamento do
    nariz em relação ao centro dos olhos e dos cantos da boca, dividido pela distância entre os olhos. O nariz fica à
    frente do plano dos olhos e da boca, então anda mais que eles quando a cabeça gira.
    """
    pontos = np.asarray(rosto.pontos, dtype=np.float64)
    olhos = pontos[:2][np.argsort(pontos[:2, 0])]  # da esquerda para a direita da imagem
    eixo = olhos[1] - olhos[0]
    distancia = float(np.linalg.norm(eixo))
    if distancia < 1e-6:
        return 0.0
    centro = (olhos.mean(axis=0) + pontos[3:5].mean(axis=0)) / 2
    return float(np.dot(pontos[2] - centro, eixo / distancia) / distancia)


def classificar(valor: float, desafio: str) -> str:
    """A classe do quadro pelo giro, no sentido do desafio (`esquerda` = giro positivo)."""
    no_sentido = valor if desafio == 'esquerda' else -valor
    if abs(no_sentido) <= c.GIRO_DE_FRENTE:
        return FRENTE
    if no_sentido >= c.GIRO_MINIMO:
        return VIRADO
    if no_sentido <= -c.GIRO_MINIMO:
        return OPOSTO
    return TRANSICAO


def conferir_rostos(quadros: Sequence[QuadroDetectado]) -> str | None:
    """Regra 1: exatamente 1 rosto por quadro, com confiança e tamanho mínimos. Devolve o motivo do primeiro quadro
    que falhar, ou None."""
    for quadro in quadros:
        rostos = [r for r in quadro.rostos if r.confianca >= c.CONFIANCA_DE_DETECCAO]
        if not rostos:
            return SEM_ROSTO
        if len(rostos) > 1:
            return MAIS_DE_UM_ROSTO
        rosto = rostos[0]
        if rosto.confianca < c.CONFIANCA_MINIMA:
            return SEM_ROSTO
        if min(rosto.largura, rosto.altura) < c.ROSTO_MINIMO * min(quadro.largura, quadro.altura):
            return ROSTO_PEQUENO
    return None


def pose(desafio: str, quadro: QuadroDetectado) -> str:
    """A pose de um quadro só, para a tela guiar a pessoa ao vivo: o motivo da regra 1, ou a classe do giro.

    São as mesmas contas e os mesmos limiares do `avaliar`: o quadro que sai daqui `frente` ou `virado` conta assim
    também na análise. Não prova vida nem identidade, e não libera nada: quem decide é sempre o `avaliar`.
    """
    if desafio not in DESAFIOS:
        raise ValueError('desafio fora do protocolo')
    return conferir_rostos([quadro]) or classificar(giro(_unico_rosto(quadro)), desafio)


def posicao_do_rosto(quadro: QuadroDetectado) -> dict[str, float]:
    """Centro (`x`, `y`) e tamanho da caixa do único rosto, em fração da imagem como chegou (sem espelho), de 0 a 1.

    É só para a tela enquadrar a pessoa. A caixa do YuNet pode passar da borda: cada valor fica preso entre 0 e 1.
    """
    rosto = _unico_rosto(quadro)
    fracoes = {
        'x': (rosto.x + rosto.largura / 2) / quadro.largura,
        'y': (rosto.y + rosto.altura / 2) / quadro.altura,
        'largura': rosto.largura / quadro.largura,
        'altura': rosto.altura / quadro.altura,
    }
    return {nome: round(min(max(valor, 0.0), 1.0), 3) for nome, valor in fracoes.items()}


def responder_pose(desafio: str, quadro: QuadroDetectado) -> dict:
    """`{"pose": ...}` e, quando há exatamente um rosto (inclusive pequeno), `"rosto"` com a posição dele."""
    resultado = pose(desafio, quadro)
    if resultado in (SEM_ROSTO, MAIS_DE_UM_ROSTO):
        return {'pose': resultado}
    return {'pose': resultado, 'rosto': posicao_do_rosto(quadro)}


def _frente_seguida(classes: Sequence[str]) -> int:
    """Quantos quadros de frente seguidos abrem a sequência."""
    quantidade = 0
    for classe in classes:
        if classe != FRENTE:
            break
        quantidade += 1
    return quantidade


def conferir_desafio(desafio: str, giros: Sequence[float]) -> str | None:
    """Regra 2: frente, frente, ..., virado(s), ..., frente, frente.

    O trecho de frente do começo e o do fim têm ao menos QUADROS_DE_FRENTE_MINIMOS quadros seguidos; os virados para o
    lado do desafio (ao menos QUADROS_GIRADOS_MINIMOS) ficam entre os dois trechos, e no meio deles quadro de frente ou
    de transição é tolerado. Quadro virado para o lado oposto, em qualquer lugar, recusa: quem balança a cabeça para
    os dois lados não cumpre um desafio sorteado.
    """
    classes = [classificar(g, desafio) for g in giros]
    inicio = _frente_seguida(classes)
    fim = _frente_seguida(classes[::-1])
    if inicio < c.QUADROS_DE_FRENTE_MINIMOS or fim < c.QUADROS_DE_FRENTE_MINIMOS or OPOSTO in classes:
        return DESAFIO_NAO_CUMPRIDO
    # Com os dois trechos só de frente, todo quadro virado está entre eles; sequência toda de frente não tem meio.
    meio = classes[inicio:len(classes) - fim] if inicio + fim < len(classes) else []
    if meio.count(VIRADO) < c.QUADROS_GIRADOS_MINIMOS:
        return DESAFIO_NAO_CUMPRIDO
    return None


def diferenca_media(a: np.ndarray, b: np.ndarray) -> float:
    """Diferença média absoluta entre dois quadros em tons de cinza (0 a 255); tamanhos diferentes = muito diferentes."""
    if a.shape != b.shape:
        return float('inf')
    return float(np.mean(np.abs(a.astype(np.float32) - b.astype(np.float32))))


def conferir_quadros_distintos(cinzas: Sequence[np.ndarray]) -> str | None:
    """Regra 3: nenhum par de quadros (todos contra todos, não só os vizinhos) praticamente igual."""
    for i in range(len(cinzas)):
        for j in range(i + 1, len(cinzas)):
            if diferenca_media(cinzas[i], cinzas[j]) < c.DIFERENCA_MINIMA_ENTRE_QUADROS:
                return QUADROS_IGUAIS
    return None


def normalizar(vetor: np.ndarray) -> np.ndarray:
    vetor = np.asarray(vetor, dtype=np.float64).reshape(-1)
    norma = float(np.linalg.norm(vetor))
    return vetor / norma if norma > 0 else vetor


def vetor_de_frente(vetores: Sequence[np.ndarray], de_frente: Sequence[int]) -> np.ndarray:
    """A média dos vetores dos quadros de frente, cada um normalizado antes, e a média normalizada de novo (L2)."""
    return normalizar(np.mean([normalizar(vetores[i]) for i in de_frente], axis=0))


def similaridade(a: np.ndarray, b: np.ndarray) -> float:
    """Similaridade de cosseno entre dois vetores do SFace."""
    return float(np.dot(normalizar(a), normalizar(b)))


def conferir_mesmo_rosto(vetores: Sequence[np.ndarray], de_frente: Sequence[int]) -> str | None:
    """Regra 4, antes de qualquer média: a âncora é o primeiro quadro de frente.

    Os quadros de frente, todos os pares entre si (o que inclui cada um com a âncora), com SIMILARIDADE_MESMA_PESSOA;
    os outros quadros (virados ou de transição), só com a âncora, com SIMILARIDADE_MINIMA_ENTRE_QUADROS. Comparar
    com a média deixaria passar a troca de pessoa no meio da sequência.
    """
    if not de_frente:
        return ROSTOS_DIFERENTES
    ancora = vetores[de_frente[0]]
    for posicao, i in enumerate(de_frente):
        for j in de_frente[posicao + 1:]:
            if similaridade(vetores[i], vetores[j]) < c.SIMILARIDADE_MESMA_PESSOA:
                return ROSTOS_DIFERENTES
    frente = set(de_frente)
    for i, vetor in enumerate(vetores):
        if i not in frente and similaridade(vetor, ancora) < c.SIMILARIDADE_MINIMA_ENTRE_QUADROS:
            return ROSTOS_DIFERENTES
    return None


def avaliar(
    desafio: str,
    quadros: Sequence[QuadroDetectado],
    cinzas: Sequence[np.ndarray],
    extrair_vetor: Callable[[int], np.ndarray],
) -> Resultado:
    """As 4 regras em ordem, da mais barata para a mais cara: o SFace (`extrair_vetor`, por índice do quadro) só roda
    depois que as detecções, o giro e a diferença entre os quadros passaram."""
    if desafio not in DESAFIOS:
        raise ValueError('desafio fora do protocolo')
    if not c.QUADROS_MINIMOS <= len(quadros) <= c.QUADROS_MAXIMOS or len(cinzas) != len(quadros):
        return Resultado.recusa(QUADROS_INVALIDOS)
    motivo = conferir_rostos(quadros)
    if motivo is not None:
        return Resultado.recusa(motivo)
    giros = [giro(_unico_rosto(q)) for q in quadros]
    motivo = conferir_desafio(desafio, giros) or conferir_quadros_distintos(cinzas)
    if motivo is not None:
        return Resultado.recusa(motivo)
    de_frente = [i for i, g in enumerate(giros) if classificar(g, desafio) == FRENTE]
    vetores = [extrair_vetor(i) for i in range(len(quadros))]
    motivo = conferir_mesmo_rosto(vetores, de_frente)
    if motivo is not None:
        return Resultado.recusa(motivo)
    return Resultado(True, vetor=tuple(float(v) for v in vetor_de_frente(vetores, de_frente)))


def _unico_rosto(quadro: QuadroDetectado) -> Deteccao:
    return next(r for r in quadro.rostos if r.confianca >= c.CONFIANCA_DE_DETECCAO)
