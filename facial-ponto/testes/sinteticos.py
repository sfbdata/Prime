"""Detecções, quadros e vetores sintéticos para os testes: nenhuma foto de pessoa."""

from __future__ import annotations

import math

import numpy as np

from facial import vida

LARGURA = 320
ALTURA = 240
# Metade da distância entre os olhos, em pixels, no rosto sintético.
MEIO_OLHO = 30.0


def rosto(giro: float = 0.0, confianca: float = 0.95, lado: float = 120.0, inclinacao: float = 0.0,
          cx: float = 160.0, cy: float = 100.0) -> vida.Deteccao:
    """Um rosto cujo `vida.giro` dá exatamente `giro`; `inclinacao` (graus) gira os 5 pontos em volta do centro."""
    pontos = [
        (-MEIO_OLHO, 0.0),  # olho que aparece à esquerda da imagem
        (MEIO_OLHO, 0.0),
        (giro * 2 * MEIO_OLHO, 25.0),  # nariz: o centro dos olhos e da boca fica em (0, 25)
        (-25.0, 50.0),
        (25.0, 50.0),
    ]
    angulo = math.radians(inclinacao)
    cos, sen = math.cos(angulo), math.sin(angulo)
    girados = tuple((cx + x * cos - y * sen, cy + x * sen + y * cos) for x, y in pontos)
    linha = (cx - lado / 2, cy - lado / 3, lado, lado * 1.2, *[v for p in girados for v in p], confianca)
    return vida.Deteccao.da_linha(linha)


def quadro(*rostos: vida.Deteccao) -> vida.QuadroDetectado:
    return vida.QuadroDetectado(LARGURA, ALTURA, tuple(rostos))


def quadros_com_giros(giros: list[float]) -> list[vida.QuadroDetectado]:
    return [quadro(rosto(g)) for g in giros]


def cinzas(quantidade: int) -> list[np.ndarray]:
    """Quadros em tons de cinza com ruído próprio: diferentes entre si, como os de uma câmera de verdade."""
    return [np.random.default_rng(i).integers(0, 256, (ALTURA, LARGURA), dtype=np.uint8) for i in range(quantidade)]


def vetor_base(semente: int = 7) -> np.ndarray:
    return vida.normalizar(np.random.default_rng(semente).normal(size=128))


def extrator(vetores: list[np.ndarray]):
    """O `extrair_vetor` da prova de vida, guardando os índices pedidos."""
    pedidos: list[int] = []

    def extrair(indice: int) -> np.ndarray:
        pedidos.append(indice)
        return vetores[indice]

    extrair.pedidos = pedidos  # type: ignore[attr-defined]
    return extrair


def vetores_do_mesmo_rosto(quantidade: int, ruido: float = 0.05) -> list[np.ndarray]:
    base = vetor_base()
    rng = np.random.default_rng(99)
    return [vida.normalizar(base + ruido * rng.normal(size=128)) for _ in range(quantidade)]
