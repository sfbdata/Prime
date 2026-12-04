<?php
declare(strict_types=1);
namespace App\Tenant\Controller;

use App\Entity\Auth\User;
use App\Profile\DTO\DadosPessoaisInput;
use App\Profile\Form\DadosPessoaisType;
use App\Profile\Entity\UserProfile;
use App\Profile\UseCase\EditarDadosPessoaisPelaFichaUseCase;
use App\Profile\UseCase\ObterOuCriarPerfilUseCase;
use App\Repository\TenantRepository;
use App\Repository\UserTenantRepository;
use App\Service\PermissionChecker;
use App\Tenant\Service\RegraDosPrimarios;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/tenant')]
final class TenantUserProfileController extends AbstractController
{
    public function __construct(
        private readonly ObterOuCriarPerfilUseCase $obterOuCriarPerfil,
        private readonly EditarDadosPessoaisPelaFichaUseCase $editarDadosPessoais,
        private readonly PermissionChecker $permissionChecker,
        private readonly RegraDosPrimarios $regraDosPrimarios,
    ) {}

    #[Route('/{tenantId}/user/{id}/dados-pessoais', name: 'app_tenant_user_dados_pessoais', methods: ['POST'])]
    public function salvarDadosPessoais(
        int $tenantId,
        User $user,
        Request $request,
        TenantRepository $tenantRepository,
        UserTenantRepository $userTenantRepository,
    ): Response {
        $currentUser = $this->getUser();

        if ($currentUser === null) {
            throw $this->createAccessDeniedException();
        }

        $tenant = $tenantRepository->find($tenantId);
        if (!$tenant) {
            throw $this->createNotFoundException();
        }

        $isSuperAdmin = in_array('ROLE_SUPER_ADMIN', $currentUser->getRoles(), true);
        $isOwnTenant  = $userTenantRepository->existeVinculoAtivo($currentUser, $tenant);

        if (!$isSuperAdmin && !($isOwnTenant && $this->permissionChecker->canAdminister($currentUser, $tenant, 'admin.users.manage'))) {
            throw $this->createAccessDeniedException('Você não tem permissão para editar dados de usuário.');
        }

        // Guarda 2, só depois de quem executa (auditoria 1.08): o alvo pertence ao tenant da URL (vale para todos,
        // incl. SUPER_ADMIN). De fora do escritório, a resposta é 403 com ou sem vínculo do alvo.
        if (!$userTenantRepository->existeVinculoAtivo($user, $tenant)) {
            throw $this->createNotFoundException();
        }

        // Conta do Master: só o próprio Master mexe (spec perfis-master D2, RegraDosPrimarios).
        if (!$currentUser instanceof User || !$this->regraDosPrimarios->podeAlterarConta($currentUser, $user)) {
            throw $this->createAccessDeniedException('A conta do Master só pode ser alterada pelo próprio Master.');
        }

        $perfil = $this->obterOuCriarPerfil->executar($user);
        $input  = $this->dadosAtuaisDaPessoa($perfil);
        $form   = $this->createForm(DadosPessoaisType::class, $input);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->editarDadosPessoais->executar($currentUser, $tenant, $perfil, $input);
            $this->addFlash('success', 'Dados pessoais atualizados com sucesso!');

            return $this->redirectToRoute('app_tenant_user_edit_role', [
                'tenantId' => $tenantId,
                'id'       => $user->getId(),
                'tab'      => 'dados-pessoais',
            ]);
        }

        foreach ($form->getErrors(true) as $error) {
            $this->addFlash('danger', $error->getMessage());
        }

        return $this->redirectToRoute('app_tenant_user_edit_role', [
            'tenantId' => $tenantId,
            'id'       => $user->getId(),
            'tab'      => 'dados-pessoais',
        ]);
    }

    /**
     * Esta tela não edita frase, telefone, chave PIX, gênero nem atuação: o UseCase regrava os valores atuais.
     */
    private function dadosAtuaisDaPessoa(UserProfile $perfil): DadosPessoaisInput
    {
        $input                     = new DadosPessoaisInput();
        $input->cpfInicial         = $perfil->getCpf(); // CPF antigo e não mexido não trava a ficha
        $input->status             = $perfil->getStatus();
        $input->telefone           = $perfil->getTelefone();
        $input->chavePixRecompensa = $perfil->getChavePixRecompensa();
        $input->genero             = $perfil->getGenero();
        $input->atuacao            = $perfil->getAtuacao();

        return $input;
    }
}
