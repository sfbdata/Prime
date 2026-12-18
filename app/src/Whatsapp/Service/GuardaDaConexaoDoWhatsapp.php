<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use App\Whatsapp\Exception\SoOPrimarioConfiguraOWhatsapp;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * A porta das rotas `whatsapp_conexao_*`, a mesma regra das outras telas do WhatsApp: usuário logado, escritório na
 * sessão, a permissão `modules.whatsapp.view` e a liberação do escritório pelo Master
 * ({@see LiberacaoDoWhatsappNoEscritorio}). A chave `whatsapp` do catálogo do Master já barrou a rota antes, pelo
 * prefixo (`BloqueioDeRecursoDesativado`). Por último, o primário ({@see PrimarioNaConexaoDoWhatsapp}).
 */
final class GuardaDaConexaoDoWhatsapp
{
    private const MODULO = 'whatsapp';

    public function __construct(
        private readonly Security $security,
        private readonly TenantContext $tenantContext,
        private readonly PermissionChecker $permissionChecker,
        private readonly LiberacaoDoWhatsappNoEscritorio $liberacao,
        private readonly PrimarioNaConexaoDoWhatsapp $primario,
    ) {
    }

    /**
     * @return array{0: User, 1: Tenant} quem pede e o escritório da sessão
     *
     * @throws AccessDeniedException         sem login, sem escritório, sem a permissão ou sem a liberação
     * @throws SoOPrimarioConfiguraOWhatsapp quem pede não é primário do escritório
     */
    public function exigir(): array
    {
        $usuario = $this->security->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();
        if (!$usuario instanceof User || null === $tenant || !$this->permissionChecker->canAccessModule($usuario, $tenant, self::MODULO)) {
            throw new AccessDeniedException();
        }
        if (!$this->liberacao->liberadoParaOUsuarioAtual()) {
            throw new AccessDeniedException();
        }
        $this->primario->exigir($usuario, $tenant);

        return [$usuario, $tenant];
    }
}
