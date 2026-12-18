<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Repository\UserTenantRepository;
use App\Tenant\Service\RegraDosPrimarios;
use App\Whatsapp\Exception\SomenteOPrimario;

/**
 * A regra "só o primário" do WhatsApp (spec whatsapp-api-oficial-1812, §5): qualquer primário do escritório, com
 * vínculo ativo (B3), não só o titular. Sem sessão: serve o controller, o caso de uso e o worker. Molde:
 * {@see \App\Integracao\Service\PrimarioDoEscritorio}.
 */
final readonly class PrimarioDoWhatsapp
{
    public function __construct(
        private UserTenantRepository $vinculos,
        private RegraDosPrimarios $regraDosPrimarios,
    ) {
    }

    public function ehPrimario(User $usuario, Tenant $tenant): bool
    {
        $vinculo = $this->vinculos->findAtivoPorUserETenant($usuario, $tenant);

        return null !== $vinculo && $this->regraDosPrimarios->ehPrimario($vinculo);
    }

    /** @throws SomenteOPrimario */
    public function exigir(User $usuario, Tenant $tenant): void
    {
        if (!$this->ehPrimario($usuario, $tenant)) {
            throw new SomenteOPrimario();
        }
    }
}
