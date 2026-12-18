<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Tenant\Tenant;
use App\Repository\TenantRepository;
use App\Whatsapp\Exception\EscritorioDoPlanoBNaoEncontrado;

/** O escritório que o Master escolheu no painel para o plano B: existe, está ativo e não foi excluído. */
final class EscritorioDoPlanoB
{
    public function __construct(
        private readonly TenantRepository $tenants,
    ) {
    }

    /** @throws EscritorioDoPlanoBNaoEncontrado */
    public function ativo(int $tenantId): Tenant
    {
        $tenant = $tenantId > 0 ? $this->tenants->find($tenantId) : null;
        if (!$tenant instanceof Tenant || true !== $tenant->isActive() || null !== $tenant->getExcluidoEm()) {
            throw new EscritorioDoPlanoBNaoEncontrado();
        }

        return $tenant;
    }
}
