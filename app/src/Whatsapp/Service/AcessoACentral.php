<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * As travas de toda rota da central, na ordem do PR 2.2 ({@see \App\Whatsapp\Controller\CentralDoWhatsappController}):
 * usuário com escritório e `modules.whatsapp.view`, o escritório liberado pelo Master e a guarda da B5 (o Master que
 * não é membro do escritório não lê conversas). Qualquer falha vira 403.
 */
final readonly class AcessoACentral
{
    private const MODULO = 'whatsapp';

    public function __construct(
        private Security $security,
        private TenantContext $tenantContext,
        private PermissionChecker $permissionChecker,
        private LiberacaoDoWhatsappNoEscritorio $liberacao,
        private MasterNaoLeConversas $masterNaoLe,
        private TranslatorInterface $tradutor,
    ) {
    }

    /**
     * @return array{User, Tenant}
     *
     * @throws AccessDeniedException
     */
    public function exigir(): array
    {
        $usuario = $this->security->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();
        if (!$usuario instanceof User || null === $tenant || !$this->permissionChecker->canAccessModule($usuario, $tenant, self::MODULO)) {
            throw new AccessDeniedException();
        }
        if (!$this->liberacao->liberadoParaOUsuarioAtual()) {
            throw new AccessDeniedException($this->tradutor->trans('whatsapp.recusa.nao_liberado'));
        }
        $this->masterNaoLe->exigirQueNaoSejaSoMaster($usuario, $tenant);

        return [$usuario, $tenant];
    }
}
