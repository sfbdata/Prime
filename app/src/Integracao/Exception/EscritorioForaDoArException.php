<?php

declare(strict_types=1);

namespace App\Integracao\Exception;

/**
 * A conta do escritório do vínculo está fora do ar: suspensa ou excluída pelo Master, ou suspensa a pedido do primário
 * (contrato §4.1, `403 escritorio_suspenso`). O vínculo continua; volta a responder quando a conta voltar.
 */
final class EscritorioForaDoArException extends \RuntimeException
{
}
