<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Repository\UserTenantRepository;
use App\Service\PermissionChecker;

/**
 * Quem pode receber uma conversa transferida (F45, "Transferir atendimento"): vínculo ativo NESTE escritório e acesso
 * ao módulo `whatsapp` (a permissão `modules.whatsapp.view` ou o primário). O Master da plataforma sem vínculo fica de
 * fora, mesmo passando no `PermissionChecker` (B5).
 */
final readonly class EquipeDoWhatsapp
{
    private const MODULO = 'whatsapp';

    public function __construct(
        private UserTenantRepository $vinculos,
        private PermissionChecker $permissionChecker,
        private PrimarioDoWhatsapp $primario,
    ) {
    }

    /** A pessoa da equipe pelo id, se ela pode receber a conversa; senão, nulo. */
    public function membro(Tenant $tenant, int $usuarioId): ?User
    {
        if ($usuarioId <= 0) {
            return null;
        }
        $vinculo = $this->vinculos->findOneBy(['user' => $usuarioId, 'tenant' => $tenant, 'isActive' => true]);
        if (null === $vinculo) {
            return null;
        }
        $usuario = $vinculo->getUser();

        return $this->temOModulo($usuario, $tenant) ? $usuario : null;
    }

    /**
     * As pessoas que podem receber a conversa, em ordem de nome (o modal "Transferir atendimento").
     *
     * @return list<User>
     */
    public function quemPodeReceber(Tenant $tenant): array
    {
        $usuarios = [];
        foreach ($this->vinculos->findAtivosComPerfilPorTenant($tenant) as $vinculo) {
            if ($this->temOModulo($vinculo->getUser(), $tenant)) {
                $usuarios[] = $vinculo->getUser();
            }
        }

        return $usuarios;
    }

    private function temOModulo(User $usuario, Tenant $tenant): bool
    {
        return $this->primario->ehPrimario($usuario, $tenant)
            || $this->permissionChecker->canAccessModule($usuario, $tenant, self::MODULO);
    }
}
