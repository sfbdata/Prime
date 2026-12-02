<?php

declare(strict_types=1);

namespace App\Integracao\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Integracao\Exception\SemPermissaoNaIntegracaoException;
use App\Repository\UserTenantRepository;
use App\Tenant\Service\RegraDosPrimarios;

/**
 * A guarda da seção INTEGRAÇÕES: só o usuário primário do escritório, com vínculo ativo (desenho bj-config.js, "Só o
 * usuário primário do escritório vê e altera esta área"). O Master sem vínculo de primário não passa: diferente dos
 * Módulos, o desenho não o inclui.
 */
final class PrimarioDoEscritorio
{
    public function __construct(
        private readonly UserTenantRepository $vinculos,
        private readonly RegraDosPrimarios $regraDosPrimarios,
    ) {
    }

    /** @throws SemPermissaoNaIntegracaoException */
    public function exigir(User $usuario, Tenant $tenant): void
    {
        $vinculo = $this->vinculos->findAtivoPorUserETenant($usuario, $tenant);
        if ($vinculo === null || !$this->regraDosPrimarios->ehPrimario($vinculo)) {
            throw new SemPermissaoNaIntegracaoException();
        }
    }
}
