<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Master\Service\RegraDosMasters;
use App\Repository\UserTenantRepository;
use App\Tenant\Service\RegraDosPrimarios;
use App\Whatsapp\Exception\SoOPrimarioConfiguraOWhatsapp;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * A guarda das ações da aba Conexão (spec whatsapp-api-oficial-1812, §5 e B3): qualquer usuário primário do escritório,
 * com vínculo ativo ({@see RegraDosPrimarios::ehPrimario()}), não só o titular. O Master sem vínculo de primário não
 * passa aqui: o papel dele é o plano B, pela guarda própria ({@see exigirMaster()}). Conferida no controller e de novo
 * em cada caso de uso.
 */
final class PrimarioNaConexaoDoWhatsapp
{
    public function __construct(
        private readonly UserTenantRepository $vinculos,
        private readonly RegraDosPrimarios $regraDosPrimarios,
    ) {
    }

    public function ehPrimario(User $usuario, Tenant $tenant): bool
    {
        $vinculo = $this->vinculos->findAtivoPorUserETenant($usuario, $tenant);

        return null !== $vinculo && $this->regraDosPrimarios->ehPrimario($vinculo);
    }

    /** @throws SoOPrimarioConfiguraOWhatsapp */
    public function exigir(User $usuario, Tenant $tenant): void
    {
        if (!$this->ehPrimario($usuario, $tenant)) {
            throw new SoOPrimarioConfiguraOWhatsapp();
        }
    }

    /** O plano B e o desconectar pelo painel são só do Master da plataforma. */
    public function exigirMaster(User $usuario): void
    {
        if (!\in_array(RegraDosMasters::PAPEL_MASTER, $usuario->getRoles(), true) || !$this->regraDosPrimarios->ehMaster($usuario)) {
            throw new AccessDeniedException('Só o Master da plataforma liga o WhatsApp pelo plano B.');
        }
    }
}
