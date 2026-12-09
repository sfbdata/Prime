<?php

declare(strict_types=1);

namespace App\Voto\Exception;

/**
 * A pessoa vê a mensagem do Canal com a mesa, mas não pode responder nem encaminhar (não conduz a assembleia nem recebeu
 * a mensagem encaminhada). O controller responde 403.
 */
final class SemPermissaoNoCanalDaMesaException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Sem permissão para responder ou encaminhar esta mensagem.');
    }
}
