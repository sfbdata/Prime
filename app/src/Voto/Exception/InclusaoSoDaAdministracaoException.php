<?php

declare(strict_types=1);

namespace App\Voto\Exception;

/**
 * Quem não é a Administração (Master ou primário ativo do escritório) tentou incluir participante com a assembleia
 * iniciada. Vira 403 no controller.
 */
final class InclusaoSoDaAdministracaoException extends \DomainException
{
}
