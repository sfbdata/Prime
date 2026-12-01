"""O motor: YuNet (detecção e 5 pontos) e SFace (vetor de 128 números), ambos do opencv_zoo, pelo OpenCV.

Recebe os bytes JPEG dos quadros e devolve um `vida.Resultado`. Tudo em memória: nenhum quadro, vetor ou caixa vai
para o disco ou para o log. As regras da prova de vida moram em `vida` (funções puras); aqui só se decodifica, detecta
e extrai.

As redes do OpenCV não são seguras entre fios: o servidor deixa uma análise por vez (`ServidorFacial.vaga`).
"""

from __future__ import annotations

import os
from collections.abc import Sequence

import cv2
import numpy as np

from . import configuracao as c
from . import imagens, vida

# Sobreposição máxima entre duas caixas antes de o YuNet juntá-las numa só (o valor dos exemplos do opencv_zoo).
_SUPRESSAO = 0.3
# Rostos guardados por quadro antes da supressão (o valor dos exemplos do opencv_zoo).
_CANDIDATOS = 5000


class Motor:
    def __init__(self, diretorio_dos_modelos: str = c.DIRETORIO_DOS_MODELOS):
        # 1 CPU no contêiner: um fio só deixa o tempo de cada análise previsível.
        cv2.setNumThreads(1)
        self._detector = cv2.FaceDetectorYN.create(
            os.path.join(diretorio_dos_modelos, c.MODELO_DETECTOR), '', (320, 320),
            c.CONFIANCA_DE_DETECCAO, _SUPRESSAO, _CANDIDATOS,
        )
        self._reconhecedor = cv2.FaceRecognizerSF.create(
            os.path.join(diretorio_dos_modelos, c.MODELO_RECONHECEDOR), '',
        )

    def analisar(self, desafio: str, jpegs: Sequence[bytes]) -> vida.Resultado:
        if not c.QUADROS_MINIMOS <= len(jpegs) <= c.QUADROS_MAXIMOS:
            return vida.Resultado.recusa(vida.QUADROS_INVALIDOS)
        imagens_bgr = [imagens.decodificar(dados) for dados in jpegs]
        if any(imagem is None for imagem in imagens_bgr):
            return vida.Resultado.recusa(vida.QUADROS_INVALIDOS)
        quadros = [self._detectar(imagem) for imagem in imagens_bgr]
        cinzas = [cv2.cvtColor(imagem, cv2.COLOR_BGR2GRAY) for imagem in imagens_bgr]

        def extrair_vetor(indice: int) -> np.ndarray:
            rosto = next(r for r in quadros[indice].rostos if r.confianca >= c.CONFIANCA_DE_DETECCAO)
            alinhado = self._reconhecedor.alignCrop(imagens_bgr[indice], np.asarray(rosto.linha, dtype=np.float32))
            return np.asarray(self._reconhecedor.feature(alinhado), dtype=np.float64).reshape(-1)

        return vida.avaliar(desafio, quadros, cinzas, extrair_vetor)

    def _detectar(self, imagem: np.ndarray) -> vida.QuadroDetectado:
        altura, largura = imagem.shape[:2]
        self._detector.setInputSize((largura, altura))
        _, linhas = self._detector.detect(imagem)
        rostos = tuple(vida.Deteccao.da_linha(linha) for linha in (linhas if linhas is not None else ()))
        return vida.QuadroDetectado(largura, altura, rostos)
