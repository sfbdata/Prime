<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;

/** O papel de quem agiu, como a trilha guarda (filtro "papel" da auditoria): primário ou colaborador. */
final readonly class PapelNaTrilha
{
    public const PRIMARIO = 'Primário';
    public const COLABORADOR = 'Colaborador';

    public function __construct(private PrimarioDoWhatsapp $primario)
    {
    }

    public function de(User $usuario, Tenant $tenant): string
    {
        return $this->primario->ehPrimario($usuario, $tenant) ? self::PRIMARIO : self::COLABORADOR;
    }
}
