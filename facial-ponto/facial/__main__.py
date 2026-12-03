"""Entrada do contêiner: `python -m facial`."""

from __future__ import annotations

import logging
import signal
import sys
import threading

from .configuracao import Configuracao
from .motor import Motor
from .servidor import ServidorFacial


def principal() -> int:
    logging.basicConfig(
        level=logging.INFO,
        format='%(asctime)s %(levelname)s %(name)s %(message)s',
        stream=sys.stderr,
    )
    log = logging.getLogger('facial')
    configuracao = Configuracao.do_ambiente()
    if not configuracao.token:
        log.warning('PONTO_FACIAL_TOKEN vazio: toda chamada ao /analisar e ao /pose responde 503 nao_configurado')

    # Os dois modelos carregam antes de abrir a porta: modelo ausente ou ilegível derruba o contêiner na subida.
    motor = Motor(configuracao.diretorio_dos_modelos)
    servidor = ServidorFacial(configuracao, motor)

    def encerrar(*_):
        threading.Thread(target=servidor.shutdown, daemon=True).start()

    # Como PID 1 no contêiner, sem tratador o SIGTERM seria ignorado e o `docker stop` esperaria o SIGKILL.
    signal.signal(signal.SIGTERM, encerrar)
    signal.signal(signal.SIGINT, encerrar)
    log.info('facial ouvindo em %s:%d', configuracao.endereco, configuracao.porta)
    try:
        servidor.serve_forever()
    finally:
        servidor.server_close()
    return 0


if __name__ == '__main__':
    sys.exit(principal())
