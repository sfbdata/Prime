"""Leitura dos quadros JPEG: o cabeçalho é conferido antes de decodificar (bomba de descompressão)."""

from __future__ import annotations

import struct

import cv2
import numpy as np
import pytest

from facial import configuracao as c
from facial import imagens


def jpeg(largura: int = 320, altura: int = 240, semente: int = 0, qualidade: int = 80) -> bytes:
    """Um JPEG de ruído (nenhuma foto de pessoa)."""
    pixels = np.random.default_rng(semente).integers(0, 256, (altura, largura, 3), dtype=np.uint8)
    ok, dados = cv2.imencode('.jpg', pixels, [cv2.IMWRITE_JPEG_QUALITY, qualidade])
    assert ok
    return dados.tobytes()


def com_dimensoes_declaradas(dados: bytes, largura: int, altura: int) -> bytes:
    """O mesmo JPEG com outra largura e altura escritas no SOF0 (o corpo continua o do original)."""
    posicao = dados.index(b'\xff\xc0')
    return dados[:posicao + 5] + struct.pack('>HH', altura, largura) + dados[posicao + 9:]


def test_le_as_dimensoes_do_cabecalho():
    assert imagens.dimensoes_do_jpeg(jpeg(320, 240)) == (320, 240)
    assert imagens.dimensoes_do_jpeg(jpeg(240, 320)) == (240, 320)


@pytest.mark.parametrize(
    'dados',
    [b'', b'\xff\xd8', b'nao e jpeg', b'\x89PNG\r\n\x1a\n' + b'\x00' * 20, b'\xff\xd8\xff\xd9'],
    ids=['vazio', 'curto', 'texto', 'png', 'sem_sof'],
)
def test_sem_cabecalho_de_jpeg_nao_tem_dimensoes(dados):
    assert imagens.dimensoes_do_jpeg(dados) is None
    assert imagens.decodificar(dados) is None


def test_jpeg_cortado_antes_do_sof():
    dados = jpeg()
    assert imagens.dimensoes_do_jpeg(dados[:dados.index(b'\xff\xc0') + 4]) is None


def test_decodifica_o_quadro_aceito_em_bgr():
    imagem = imagens.decodificar(jpeg(320, 240))

    assert imagem is not None
    assert imagem.shape == (240, 320, 3)


@pytest.mark.parametrize(
    ('largura', 'altura'),
    [(c.LADO_MINIMO_DO_QUADRO - 1, 240), (320, c.LADO_MINIMO_DO_QUADRO - 1)],
    ids=['estreito', 'baixo'],
)
def test_recusa_quadro_pequeno_demais(largura, altura):
    assert imagens.decodificar(jpeg(largura, altura)) is None


@pytest.mark.parametrize(
    ('largura', 'altura'),
    [(c.LADO_MAXIMO_DO_QUADRO + 1, 240), (320, c.LADO_MAXIMO_DO_QUADRO + 1)],
    ids=['largo', 'alto'],
)
def test_recusa_quadro_acima_de_640_px(largura, altura):
    assert c.LADO_MAXIMO_DO_QUADRO == 640
    assert imagens.decodificar(jpeg(largura, altura)) is None


def test_aceita_quadro_no_teto_de_640_px():
    imagem = imagens.decodificar(jpeg(640, 640))

    assert imagem is not None
    assert imagem.shape == (640, 640, 3)


def test_recusa_bomba_de_descompressao_sem_decodificar():
    # Cabeçalho que declara 30.000 x 30.000 pixels (2,7 GB em BGR): recusado pelo cabeçalho, antes do imdecode.
    bomba = com_dimensoes_declaradas(jpeg(), 30000, 30000)

    assert imagens.dimensoes_do_jpeg(bomba) == (30000, 30000)
    assert imagens.dimensoes_aceitas(30000, 30000) is False
    assert imagens.decodificar(bomba) is None


def test_cabecalho_que_nao_bate_com_o_corpo_fica_preso_ao_tamanho_declarado():
    # Declara 400 x 300 (aceito) com o corpo de 320 x 240: o libjpeg completa o que falta com cinza. A memória fica
    # presa ao tamanho declarado, que já passou pela conferência; o rosto (ou a falta dele) decide o resto.
    imagem = imagens.decodificar(com_dimensoes_declaradas(jpeg(), 400, 300))

    assert imagem is None or imagem.shape == (300, 400, 3)


def test_recusa_jpeg_sem_os_dados_da_imagem():
    # Cabeçalho inteiro, sem nada depois do SOS: o decodificador não tem o que ler.
    dados = jpeg()
    assert imagens.decodificar(dados[:dados.index(b'\xff\xda')]) is None
