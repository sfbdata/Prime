"""Configuração do serviço facial do Ponto (spec docs/specs/facial-sem-fornecedor-m19-1.md, seção 3).

Tudo que muda entre produção e teste passa por aqui: os testes montam a `Configuracao` direto, sem env. Os limiares
da prova de vida são constantes nomeadas, cada uma com o porquê; a calibração com pessoas de verdade é do PR 5
(medição antes de ligar a chave `ponto-facial` no Master).
"""

from __future__ import annotations

import os
from dataclasses import dataclass, field

# Protocolo ---------------------------------------------------------------------------------------------------------

# De 6 a 12 quadros por pedido: menos que 6 não dá para ver o trecho de frente, o giro e a volta; mais que 12 só
# gasta tempo (o PHP espera no máximo 5 s pela resposta).
QUADROS_MINIMOS = 6
QUADROS_MAXIMOS = 12
# Cada quadro, já decodificado do base64: um JPEG de 320 px de largura fica bem abaixo disso. Acima, 413.
QUADRO_MAXIMO = 60 * 1024
# Teto do corpo inteiro (413 acima disso): 12 quadros no teto, em base64 (4/3), mais o JSON em volta.
TETO_DO_CORPO = 1024 * 1024
# Lados aceitos do quadro, lidos do cabeçalho do JPEG ANTES de decodificar: um JPEG de 60 KB pode declarar uma
# imagem enorme (bomba de descompressão). O front manda 320 px de largura: até 640 px sobra folga (o dobro) sem abrir
# espaço para quadro grande à toa; abaixo de 160 px o rosto não tem detalhe.
LADO_MINIMO_DO_QUADRO = 160
LADO_MAXIMO_DO_QUADRO = 640

# Prova de vida -----------------------------------------------------------------------------------------------------

# Confiança a partir da qual o YuNet conta um rosto no quadro. Mais baixa que a do rosto principal de propósito: uma
# segunda pessoa meio apagada no fundo também conta, e o quadro sai "mais_de_um_rosto".
CONFIANCA_DE_DETECCAO = 0.7
# Confiança mínima do único rosto do quadro. Abaixo disso o rosto está tapado, borrado ou escuro demais para o SFace
# confiar no vetor, e o quadro conta como "sem_rosto".
CONFIANCA_MINIMA = 0.9
# Lado menor da caixa do rosto, em fração do lado menor do quadro. Abaixo de 20% (64 px num quadro de 320) a pessoa
# está longe da câmera ou fora da área de marcação, e o alinhamento do SFace (112 px) perde detalhe: "rosto_pequeno".
ROSTO_MINIMO = 0.20
# Giro estimado pelos 5 pontos do YuNet (vida.giro): deslocamento do nariz em relação ao centro dos olhos e da boca,
# dividido pela distância entre os olhos. Num rosto de proporções médias vale cerca de 0,3 x tg(ângulo).
# Até 0,10 (uns 18 graus) o quadro conta como "de frente": ninguém fica perfeitamente reto diante da câmera.
GIRO_DE_FRENTE = 0.10
# A partir de 0,18 (uns 30 graus) o quadro conta como "virado" para um lado: o giro que se pede na tela.
GIRO_MINIMO = 0.18
# Quadros virados para o lado do desafio exigidos no meio da sequência. Dois, e não um: um único quadro pode sair
# "virado" por erro de um ponto do detector.
QUADROS_GIRADOS_MINIMOS = 2
# Quadros de frente seguidos exigidos no começo e no fim da sequência (o "trecho de frente"). Dois, pelo mesmo motivo:
# um único quadro "de frente" pode ser só o rosto passando pelo meio do giro. Com os 2 virados, o mínimo de quadros
# por pedido (6) continua dando: 2 de frente, 2 virados, 2 de frente.
QUADROS_DE_FRENTE_MINIMOS = 2
# Diferença média mínima (níveis de cinza, 0 a 255) entre dois quadros quaisquer da sequência. Câmera de verdade tem
# ruído do sensor e da compressão acima disso mesmo com a pessoa parada; abaixo é a mesma imagem reenviada ("foto
# parada"): "quadros_iguais".
DIFERENCA_MINIMA_ENTRE_QUADROS = 0.3
# Similaridade de cosseno mínima entre dois quadros DE FRENTE (todos os pares, e cada um com a âncora, o primeiro
# quadro de frente): o limiar de identidade do opencv_zoo para o SFace (0,363). Comparar par a par, e não com a média,
# é o que pega a troca de pessoa no meio da sequência (A de frente, B de frente no fim: com a média, cada um ficaria
# perto de 0,707 e passaria).
SIMILARIDADE_MESMA_PESSOA = 0.363
# Similaridade de cosseno mínima entre cada quadro VIRADO (ou de transição) e a âncora. Mais baixa que a de cima porque
# o giro tira semelhança do rosto; ainda assim, o rosto de outra pessoa fica bem abaixo: "rostos_diferentes".
SIMILARIDADE_MINIMA_ENTRE_QUADROS = 0.30

# Modelos (opencv_zoo) ----------------------------------------------------------------------------------------------

# Baixados no build (Dockerfile, ADD --checksum) e conferidos de novo pelos testes da imagem. Trocar de modelo = PR
# que muda o Dockerfile e estas linhas juntos (FacialPontoInfraArquiteturaTest confere que batem).
DIRETORIO_DOS_MODELOS = '/opt/modelos'
MODELO_DETECTOR = 'face_detection_yunet_2023mar.onnx'
MODELO_DETECTOR_SHA256 = '8f2383e4dd3cfbb4553ea8718107fc0423210dc964f9f4280604804ed2552fa4'
MODELO_RECONHECEDOR = 'face_recognition_sface_2021dec.onnx'
MODELO_RECONHECEDOR_SHA256 = '0ba9fbfa01b5270c96627c4ef784da859931e02f04419c829e83484087c34e79'
# Tamanho do vetor do SFace.
TAMANHO_DO_VETOR = 128

# Servidor ----------------------------------------------------------------------------------------------------------

# Uma análise por vez (as redes do OpenCV não são seguras entre fios, e o contêiner tem 1 CPU). Quem chega com a vaga
# ocupada espera até 3 s; passou, 503 `ocupado` (o PHP espera 5 s no total e trata como indisponível).
ESPERA_NA_FILA = 3.0
# Conexões abertas ao mesmo tempo (cada uma é um fio e pode guardar até 1 MB de corpo); acima disso a conexão nova é
# fechada sem resposta. Prazo total para chegar o pedido inteiro (cabeçalhos e corpo), como no validador-pdf.
CONEXOES_SIMULTANEAS = 16
# Consultas de pose atendidas ao mesmo tempo, contando a que está no detector: as outras 8 conexões ficam sempre para as
# análises. Acima disso, 503 `ocupado` na hora. Cada consulta leva poucos milésimos, então a fila cheia anda rápido.
POSES_SIMULTANEAS = 8
PRAZO_DO_PEDIDO = 10.0


@dataclass(frozen=True)
class Configuracao:
    # Fora do repr: a configuração pode aparecer num traceback ou num log de depuração.
    token: bytes = field(default=b'', repr=False)
    endereco: str = '0.0.0.0'
    porta: int = 8080
    teto_do_corpo: int = TETO_DO_CORPO
    quadro_maximo: int = QUADRO_MAXIMO
    espera_na_fila: float = ESPERA_NA_FILA
    conexoes_simultaneas: int = CONEXOES_SIMULTANEAS
    poses_simultaneas: int = POSES_SIMULTANEAS
    prazo_do_pedido: float = PRAZO_DO_PEDIDO
    diretorio_dos_modelos: str = DIRETORIO_DOS_MODELOS

    @staticmethod
    def do_ambiente(ambiente: dict[str, str] | None = None) -> Configuracao:
        env = os.environ if ambiente is None else ambiente
        return Configuracao(
            # Vazio = não configurado: toda chamada ao /analisar e ao /pose responde 503 `nao_configurado`.
            token=env.get('PONTO_FACIAL_TOKEN', '').strip().encode('utf-8'),
            porta=int(env.get('PONTO_FACIAL_PORTA', '8080')),
        )
