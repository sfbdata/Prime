<?php

declare(strict_types=1);

namespace App\Whatsapp\Enum;

/**
 * Onde a campanha está (spec §4.6). `rascunho` fica reservado para a tela guardar sem disparar; o back-end cria já
 * `agendada` ou `enviando`. `concluida` e `cancelada` não voltam.
 */
enum SituacaoDaCampanha: string
{
    case Rascunho = 'rascunho';
    case Agendada = 'agendada';
    case Enviando = 'enviando';
    case Pausada = 'pausada';
    case Concluida = 'concluida';
    case Cancelada = 'cancelada';

    public function encerrada(): bool
    {
        return self::Concluida === $this || self::Cancelada === $this;
    }

    /** A que segura a fila do escritório: uma por vez. */
    public function ativa(): bool
    {
        return self::Enviando === $this || self::Pausada === $this;
    }
}
