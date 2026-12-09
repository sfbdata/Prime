<?php

declare(strict_types=1);

namespace App\Voto\Message;

/**
 * Pede o envio automático do comprovante de participação ao e-mail cadastrado da unidade, logo depois do voto (desenho
 * "18 - Voto - VS 09.12.26", bloco 1). Vai para a fila `comercial`, a dos e-mails. Leva só o id da participação
 * (unidade, pauta e hora): nada que diga em quê a unidade votou.
 */
final class EnviarComprovanteDoVoto
{
    public function __construct(public readonly int $participacaoId)
    {
    }
}
