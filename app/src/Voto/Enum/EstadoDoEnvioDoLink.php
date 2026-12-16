<?php

declare(strict_types=1);

namespace App\Voto\Enum;

/**
 * Em que pé está o e-mail com o link de uma unidade. Só o que o sistema sabe: até o servidor de e-mail aceitar a mensagem.
 * Não existe "entregue" nem "aberto": o servidor não avisa o que aconteceu depois (pedido do dono em 16/12/2026).
 */
enum EstadoDoEnvioDoLink: string
{
    case NaoEnviado = 'nao_enviado';
    case SemEmail = 'sem_email';
    case NaFila = 'na_fila';
    /** Está na fila, mas nada sai há 10 minutos. */
    case FilaParada = 'fila_parada';
    /** Falhou e a fila ainda vai tentar de novo sozinha. */
    case TentandoDeNovo = 'tentando';
    case Falhou = 'falhou';
    case Enviado = 'enviado';
    case Reenviado = 'reenviado';

    /** O servidor de e-mail já aceitou o link atual para o e-mail atual. */
    public function saiu(): bool
    {
        return self::Enviado === $this || self::Reenviado === $this;
    }
}
