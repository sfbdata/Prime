"""Smoke com os modelos de verdade (os da imagem, em /opt/modelos): sha256, carregamento e a recusa sem rosto.

Nenhuma foto de pessoa: os quadros são cinza liso ou ruído. O caminho feliz com rosto de verdade é conferido nas
funções puras (test_vida.py) e, com pessoas, na medição do PR 5.
"""

from __future__ import annotations

import hashlib
import os
from concurrent.futures import ThreadPoolExecutor

import numpy as np
import pytest

from facial import configuracao as c
from facial import vida
from facial.motor import Motor

from .test_imagens import jpeg


def _sha256(caminho: str) -> str:
    resumo = hashlib.sha256()
    with open(caminho, 'rb') as arquivo:
        for bloco in iter(lambda: arquivo.read(1 << 20), b''):
            resumo.update(bloco)
    return resumo.hexdigest()


@pytest.fixture(scope='module')
def motor():
    return Motor(c.DIRETORIO_DOS_MODELOS)


@pytest.mark.parametrize(
    ('arquivo', 'esperado'),
    [(c.MODELO_DETECTOR, c.MODELO_DETECTOR_SHA256), (c.MODELO_RECONHECEDOR, c.MODELO_RECONHECEDOR_SHA256)],
    ids=['yunet', 'sface'],
)
def test_modelo_da_imagem_confere_com_o_sha256_fixado(arquivo, esperado):
    assert _sha256(os.path.join(c.DIRETORIO_DOS_MODELOS, arquivo)) == esperado


def test_os_dois_modelos_carregam(motor):
    assert motor is not None


def _cinza_liso(tom: int) -> bytes:
    import cv2

    ok, dados = cv2.imencode('.jpg', np.full((240, 320, 3), tom, dtype=np.uint8))
    assert ok
    return dados.tobytes()


def test_quadros_sem_ninguem_sao_sem_rosto(motor):
    quadros = [_cinza_liso(40 + 20 * i) for i in range(8)]

    assert motor.analisar('esquerda', quadros) == vida.Resultado.recusa(vida.SEM_ROSTO)


def test_quadros_de_ruido_sao_sem_rosto(motor):
    quadros = [jpeg(320, 240, semente=i) for i in range(6)]

    assert motor.analisar('direita', quadros).motivo == vida.SEM_ROSTO


def test_quadro_que_nao_e_jpeg_e_quadros_invalidos(motor):
    quadros = [jpeg(semente=i) for i in range(6)]
    quadros[3] = b'nao e jpeg'

    assert motor.analisar('esquerda', quadros).motivo == vida.QUADROS_INVALIDOS


def test_quantidade_fora_de_6_a_12_e_quadros_invalidos(motor):
    assert motor.analisar('esquerda', [jpeg(semente=i) for i in range(5)]).motivo == vida.QUADROS_INVALIDOS


def test_o_sface_devolve_128_numeros(motor):
    # Um recorte qualquer de 112 x 112 (o tamanho que o alinhamento entrega): só confere o formato da saída.
    recorte = np.random.default_rng(3).integers(0, 256, (112, 112, 3), dtype=np.uint8)

    vetor = np.asarray(motor._reconhecedor.feature(recorte)).reshape(-1)

    assert vetor.shape == (c.TAMANHO_DO_VETOR,)
    assert np.all(np.isfinite(vetor))


def test_pose_com_os_modelos_de_verdade(motor):
    assert motor.pose('esquerda', _cinza_liso(120)) == {'pose': vida.SEM_ROSTO}
    assert motor.pose('direita', b'nao e jpeg') is None
    assert motor.pose('direita', jpeg(c.LADO_MAXIMO_DO_QUADRO + 1, 240)) is None


def test_pose_ao_mesmo_tempo_que_a_analise(motor):
    # Cada uma tem o seu detector: as duas juntas, com quadros de tamanhos diferentes, não se atrapalham.
    quadros = [jpeg(320, 240, semente=i) for i in range(8)]
    with ThreadPoolExecutor(2) as fios:
        analises = fios.submit(lambda: [motor.analisar('esquerda', quadros).motivo for _ in range(5)])
        poses = fios.submit(lambda: [motor.pose('esquerda', jpeg(240, 320))['pose'] for _ in range(40)])

        assert set(analises.result(60)) == {vida.SEM_ROSTO}
        assert set(poses.result(60)) == {vida.SEM_ROSTO}
