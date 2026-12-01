"""Servidor de verdade em 127.0.0.1 (porta livre) e cliente HTTP para os testes do protocolo."""

from __future__ import annotations

import http.client
import json
import threading
import time
from contextlib import contextmanager

from facial.configuracao import Configuracao
from facial.servidor import ServidorFacial

TOKEN = 'token-de-teste-do-facial-com-tamanho-razoavel'


@contextmanager
def servidor_no_ar(configuracao: Configuracao, motor):
    servidor = ServidorFacial(configuracao, motor)
    # Intervalo curto: o shutdown espera uma volta do laço, e cada teste sobe o seu servidor.
    fio = threading.Thread(target=servidor.serve_forever, kwargs={'poll_interval': 0.05}, daemon=True)
    fio.start()
    try:
        yield servidor
    finally:
        servidor.shutdown()
        servidor.server_close()


def pedir(servidor, metodo, caminho, corpo=None, token=TOKEN, cabecalhos=None):
    conexao = http.client.HTTPConnection('127.0.0.1', servidor.server_address[1], timeout=30)
    todos = {'Content-Type': 'application/json'}
    if token is not None:
        todos['Authorization'] = f'Bearer {token}'
    todos.update(cabecalhos or {})
    conexao.request(metodo, caminho, body=corpo, headers=todos)
    resposta = conexao.getresponse()
    dados = resposta.read()
    conexao.close()
    return resposta, dados


def pedir_json(servidor, metodo, caminho, corpo=None, **kwargs):
    if isinstance(corpo, dict):
        corpo = json.dumps(corpo).encode('utf-8')
    resposta, dados = pedir(servidor, metodo, caminho, corpo, **kwargs)
    return resposta.status, json.loads(dados), resposta


def esperar_no_log(caplog, *linhas: str, limite: float = 5.0) -> None:
    """O servidor escreve a linha do log depois de mandar a resposta: espera ela sair. Chame dentro do
    `caplog.at_level(...)`."""
    fim = time.monotonic() + limite
    while not all(linha in caplog.text for linha in linhas) and time.monotonic() < fim:
        time.sleep(0.02)
