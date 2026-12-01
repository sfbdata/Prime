# syntax=docker/dockerfile:1
# Serviço facial do Ponto (docs/specs/facial-sem-fornecedor-m19-1.md, seção 3): prova de vida e vetor do rosto, sem
# fornecedor. Dois alvos: `producao` (o serviço facial do compose) e `teste` (a mesma base com pytest e os testes):
#   docker build --target teste -t bluejus-facial-ponto:teste facial-ponto
#   docker run --rm --network none --read-only --tmpfs /tmp bluejus-facial-ponto:teste
# O build do alvo `teste` já roda o pytest: um teste vermelho derruba o build.
# Python fixado pela tag e pelo digest, o MESMO do validador-pdf (nunca latest): trocar de versão é um PR que muda esta
# linha e refaz os hashes dos requirements.
FROM python:3.12.16-slim-trixie@sha256:5e2bdb1b0d542d5039cffb8181c65930093949194a65c365dfb1b0fe13a4fa5b AS base

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    PIP_NO_CACHE_DIR=1 \
    PIP_DISABLE_PIP_VERSION_CHECK=1 \
    PIP_ROOT_USER_ACTION=ignore

# Dependências num venv sem pip: só wheels (nada compila) e só com o hash conferido.
FROM base AS dependencias
COPY requirements.txt /tmp/requirements.txt
RUN python -m venv --without-pip /opt/venv \
 && pip --python /opt/venv/bin/python install --require-hashes --only-binary=:all: -r /tmp/requirements.txt

FROM dependencias AS dependencias-teste
COPY requirements-teste.txt /tmp/requirements-teste.txt
RUN pip --python /opt/venv/bin/python install --require-hashes --only-binary=:all: -r /tmp/requirements-teste.txt

# Os pesos do opencv_zoo (github.com/opencv/opencv_zoo), fixados no commit 48b10fa505aeb51fbd127fc60a5c660040e823b7 e
# conferidos pelo sha256 no próprio ADD: arquivo diferente derruba o build. Os .onnx ficam no Git LFS: a URL é a de
# mídia do GitHub, que entrega o arquivo de verdade (a URL raw entregaria só o ponteiro do LFS). Os sha256 são os
# mesmos do ponteiro do LFS no commit fixado e os do facial/configuracao.py (FacialPontoInfraArquiteturaTest confere).
# YuNet 2023mar: detecção do rosto e 5 pontos, licença MIT. SFace 2021dec: vetor de 128 números, licença Apache 2.0.
FROM base AS modelos
ADD --checksum=sha256:8f2383e4dd3cfbb4553ea8718107fc0423210dc964f9f4280604804ed2552fa4 --chmod=444 \
    https://media.githubusercontent.com/media/opencv/opencv_zoo/48b10fa505aeb51fbd127fc60a5c660040e823b7/models/face_detection_yunet/face_detection_yunet_2023mar.onnx \
    /opt/modelos/face_detection_yunet_2023mar.onnx
ADD --checksum=sha256:0ba9fbfa01b5270c96627c4ef784da859931e02f04419c829e83484087c34e79 --chmod=444 \
    https://media.githubusercontent.com/media/opencv/opencv_zoo/48b10fa505aeb51fbd127fc60a5c660040e823b7/models/face_recognition_sface/face_recognition_sface_2021dec.onnx \
    /opt/modelos/face_recognition_sface_2021dec.onnx

# O que roda: sem pip, usuário sem root. Em produção o compose monta a raiz só de leitura e /tmp em tmpfs; o serviço
# não grava nada (nem quadro, nem vetor).
FROM base AS execucao
RUN python -m pip uninstall --yes --quiet pip \
 && useradd --system --uid 10001 --user-group --no-create-home --home-dir /nonexistent \
        --shell /usr/sbin/nologin facial
COPY --from=modelos /opt/modelos /opt/modelos
ENV PATH=/opt/venv/bin:$PATH
WORKDIR /app

FROM execucao AS teste
COPY --from=dependencias-teste /opt/venv /opt/venv
COPY facial /app/facial
COPY testes /app/testes
COPY pytest.ini /app/pytest.ini
USER 10001:10001
RUN python -m pytest -q
CMD ["python", "-m", "pytest", "-q"]

FROM execucao AS producao
COPY --from=dependencias /opt/venv /opt/venv
COPY facial /app/facial
RUN python -m compileall -q /app/facial
USER 10001:10001
EXPOSE 8080
# O /saude responde assim que a porta abre: os dois modelos carregam antes (modelo ilegível derruba o contêiner).
HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
    CMD ["python", "-c", "import urllib.request; urllib.request.urlopen('http://127.0.0.1:8080/saude', timeout=4)"]
CMD ["python", "-m", "facial"]
