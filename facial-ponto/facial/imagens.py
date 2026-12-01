"""Leitura dos quadros JPEG: o tamanho declarado no cabeçalho é conferido ANTES de decodificar.

Um JPEG de 60 KB pode declarar uma imagem de dezenas de milhares de pixels de lado (bomba de descompressão): o
decodificador do OpenCV reservaria a memória toda. Aqui o cabeçalho é lido à mão (marcador SOF) e só os quadros com
os lados entre LADO_MINIMO_DO_QUADRO e LADO_MAXIMO_DO_QUADRO seguem para o `cv2.imdecode`. Nada vai para o disco.
"""

from __future__ import annotations

import struct

from . import configuracao as c

# Marcadores SOF (início do quadro) que trazem altura e largura: C0 a CF, menos C4 (tabela Huffman), C8 (reservado)
# e CC (tabela aritmética).
_SOF = frozenset(range(0xC0, 0xD0)) - {0xC4, 0xC8, 0xCC}
# Marcadores sem tamanho depois deles: TEM e RST0 a RST7.
_SEM_TAMANHO = frozenset({0x01, *range(0xD0, 0xD8)})


def dimensoes_do_jpeg(dados: bytes) -> tuple[int, int] | None:
    """(largura, altura) declaradas no primeiro SOF do JPEG, ou None se não for um JPEG legível até lá."""
    if len(dados) < 4 or dados[:3] != b'\xff\xd8\xff':
        return None
    posicao = 2
    while posicao + 4 <= len(dados):
        if dados[posicao] != 0xFF:
            return None
        marcador = dados[posicao + 1]
        if marcador == 0xFF:  # preenchimento entre marcadores
            posicao += 1
            continue
        if marcador in _SEM_TAMANHO:
            posicao += 2
            continue
        if marcador in (0xD9, 0xDA):  # fim da imagem ou início dos dados antes do SOF
            return None
        (tamanho,) = struct.unpack('>H', dados[posicao + 2:posicao + 4])
        if tamanho < 2:
            return None
        if marcador in _SOF:
            if posicao + 9 > len(dados):
                return None
            altura, largura = struct.unpack('>HH', dados[posicao + 5:posicao + 9])
            return largura, altura
        posicao += 2 + tamanho
    return None


def dimensoes_aceitas(largura: int, altura: int) -> bool:
    return all(c.LADO_MINIMO_DO_QUADRO <= lado <= c.LADO_MAXIMO_DO_QUADRO for lado in (largura, altura))


def decodificar(dados: bytes):
    """O quadro em BGR (numpy, como o OpenCV usa), ou None se não for um JPEG aceito.

    O OpenCV entra aqui (e não no topo do módulo) para a leitura do cabeçalho ser testável sem ele.
    """
    dimensoes = dimensoes_do_jpeg(dados)
    if dimensoes is None or not dimensoes_aceitas(*dimensoes):
        return None
    import cv2
    import numpy as np

    # Sem girar pela orientação do EXIF: o quadro do canvas não tem EXIF, e o giro mudaria os lados conferidos acima.
    bandeiras = cv2.IMREAD_COLOR | cv2.IMREAD_IGNORE_ORIENTATION
    imagem = cv2.imdecode(np.frombuffer(dados, dtype=np.uint8), bandeiras)
    if imagem is None or imagem.ndim != 3 or (imagem.shape[1], imagem.shape[0]) != dimensoes:
        return None
    return imagem
