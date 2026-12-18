<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Repository\UserTenantRepository;
use App\Tenant\Service\RegraDosPrimarios;
use App\Whatsapp\Exception\SoOPrimarioConectaOWhatsappException;

/**
 * A guarda das ações "do primário" no WhatsApp (spec whatsapp-api-oficial-1812, §5 e B3): qualquer usuário primário do
 * escritório, com vínculo ativo ({@see RegraDosPrimarios::ehPrimario()}), não só o titular. O Master sem vínculo de
 * primário não passa: o papel dele no WhatsApp para em ligar a chave e liberar o escritório. Molde:
 * {@see \App\Integracao\Service\PrimarioDoEscritorio}.
 */
final class PrimarioDoWhatsapp
{
    public function __construct(
        private readonly UserTenantRepository $vinculos,
        private readonly RegraDosPrimarios $regraDosPrimarios,
    ) {
    }

    public function ehPrimario(User $usuario, Tenant $tenant): bool
    {
        $vinculo = $this->vinculos->findAtivoPorUserETenant($usuario, $tenant);

        return $vinculo !== null && $this->regraDosPrimarios->ehPrimario($vinculo);
    }

    /** @throws SoOPrimarioConectaOWhatsappException */
    public function exigir(User $usuario, Tenant $tenant): void
    {
        if (!$this->ehPrimario($usuario, $tenant)) {
            throw new SoOPrimarioConectaOWhatsappException();
        }
    }
}
