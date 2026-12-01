<?php

declare(strict_types=1);

namespace App\Tenant\Controller;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\Repository\PastaRepository;
use App\Repository\TenantRepository;
use App\Repository\UserRepository;
use App\Repository\UserTenantRepository;
use App\Service\PermissionChecker;
use App\Tenant\DTO\ConcederAcessoAPastaInput;
use App\Tenant\Exception\ConcessaoDeAcessoRecusada;
use App\Tenant\UseCase\ConcederAcessoAPastaUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Conceder acesso a uma pasta" na aba Acessos da edição do colaborador (spec editar-colaborador-desenho-20 §7, D5).
 * Quem concede: quem edita colaboradores do escritório da URL (admin.users.manage, ou o Master) E pode aprovar pedidos
 * de acesso (admin.access_requests.approve, a mesma permissão da aprovação). A pessoa tem vínculo ativo no escritório.
 */
#[Route('/tenant')]
final class AcessoDoColaboradorController extends AbstractController
{
    private const LIMITE_DA_BUSCA = 20;

    public function __construct(
        private readonly TenantRepository $tenants,
        private readonly UserTenantRepository $vinculos,
        private readonly UserRepository $users,
        private readonly PermissionChecker $permissionChecker,
        private readonly PastaRepository $pastas,
        private readonly ConcederAcessoAPastaUseCase $concederAcesso,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/{tenantId}/user/{id}/acessos/pastas', name: 'app_tenant_user_acessos_pastas', requirements: ['tenantId' => '\d+', 'id' => '\d+'], methods: ['GET'])]
    public function buscarPastas(int $tenantId, int $id, Request $request): JsonResponse
    {
        [$tenant, $concedente] = $this->autorizar($tenantId, $id);

        return $this->json(['results' => $this->pastas->buscarParaVinculo(
            $request->query->getString('q'),
            $tenant,
            self::LIMITE_DA_BUSCA,
            [],
            $concedente,
        )]);
    }

    #[Route('/{tenantId}/user/{id}/acessos/conceder', name: 'app_tenant_user_acessos_conceder', requirements: ['tenantId' => '\d+', 'id' => '\d+'], methods: ['POST'])]
    public function conceder(int $tenantId, int $id, Request $request): Response
    {
        [$tenant, $concedente, $user] = $this->autorizar($tenantId, $id);
        if (!$this->isCsrfTokenValid('conceder_acesso_' . $user->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF inválido.');
        }

        try {
            $pasta = $this->concederAcesso->executar(new ConcederAcessoAPastaInput(
                $tenant,
                $concedente,
                $user,
                $request->request->getInt('pasta_id'),
                $request->request->getBoolean('canView'),
                $request->request->getBoolean('canEdit'),
                $request->request->getBoolean('canDelete'),
            ));
            $this->addFlash('success', $this->translator->trans('escritorio.editar_usuario.conceder_feito', ['pasta' => $pasta, 'nome' => $user->getFullName()]));
        } catch (ConcessaoDeAcessoRecusada $recusa) {
            if ($recusa->pastaForaDoAlcance) {
                throw $this->createNotFoundException();
            }
            $this->addFlash('danger', $this->translator->trans('escritorio.editar_usuario.conceder_sem_permissao'));
        }

        return $this->redirectToRoute('app_tenant_user_edit_role', ['tenantId' => $tenantId, 'id' => $user->getId(), 'tab' => 'acessos']);
    }

    /**
     * Quem executa antes do alvo (auditoria 1.08): o alvo só é carregado depois das permissões, então de fora do
     * escritório a resposta é 403 com o alvo existente, inexistente ou sem vínculo.
     *
     * @return array{Tenant, User, User} o escritório, quem concede e a pessoa que recebe
     */
    private function autorizar(int $tenantId, int $alvoId): array
    {
        $quem = $this->getUser();
        if (!$quem instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $tenant = $this->tenants->find($tenantId);
        if ($tenant === null) {
            throw $this->createNotFoundException();
        }
        $master = in_array('ROLE_SUPER_ADMIN', $quem->getRoles(), true);
        $doEscritorio = $this->vinculos->existeVinculoAtivo($quem, $tenant);
        if (!$master && !($doEscritorio && $this->permissionChecker->canAdminister($quem, $tenant, 'admin.users.manage'))) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->permissionChecker->canAdminister($quem, $tenant, 'admin.access_requests.approve')) {
            throw $this->createAccessDeniedException();
        }
        $alvo = $this->users->find($alvoId);
        if ($alvo === null || !$this->vinculos->existeVinculoAtivo($alvo, $tenant)) {
            throw $this->createNotFoundException();
        }

        return [$tenant, $quem, $alvo];
    }
}
