<?php

declare(strict_types=1);

namespace App\Tenant\Controller;

use App\Auth\DTO\CriarConviteEscritorioInput;
use App\Auth\Service\ConviteMailer;
use App\Auth\UseCase\CriarConviteEscritorioUseCase;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Form\EditUserTenantRoleType;
use App\Ponto\Enum\TipoJustificativa;
use App\Profile\DTO\DadosPessoaisInput;
use App\Profile\Form\DadosPessoaisType;
use App\Profile\Repository\UserProfileRepository;
use App\Repository\TenantRepository;
use App\Repository\TenantRoleRepository;
use App\Repository\UserRepository;
use App\Repository\UserTenantRepository;
use App\Service\PermissionChecker;
use App\Tenant\Repository\SaidaDaEquipeRepository;
use App\Tenant\Service\FolhaDoPontoNaFicha;
use App\Tenant\Service\HierarquiaDePerfis;
use App\Tenant\Service\RegraDosPrimarios;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * O colaborador desligado (desenho 20 VS 30.11.26, pedido M8.2 etapa 3, spec editar-colaborador-desenho-20 §8).
 *
 * "Ver" (D4): a mesma ficha da edição, todas as abas, tudo desabilitado, com o aviso do desenho. Mostra o que o sistema
 * ainda tem (nome, e-mail, dados pessoais da conta, ponto, justificativas e horas pagas); o que a saída apagou (código,
 * cargo, lotação, admissão, controladoria, acessos, home office, jornada) aparece vazio. O código e o perfil do
 * cabeçalho vêm do rastro da remoção, como na lista. Nada aqui grava: a remoção não muda.
 *
 * "Reativar colaborador" (D3): um convite novo para o e-mail da pessoa, com o aceite dela, pelo mesmo caso de uso do
 * convite (vaga, hierarquia, primários, e-mail confirmado de quem convida). Ela volta sem os acessos de antes.
 *
 * Quem vê: quem edita colaboradores do escritório da URL (admin.users.manage) ou o Master. Quem reativa: o mesmo, com
 * admin.users.invite. A pessoa precisa ser desligada DESTE escritório (saída registrada e nenhum vínculo ativo).
 */
#[Route('/tenant')]
final class ColaboradorDesligadoController extends AbstractController
{
    public function __construct(
        private readonly TenantRepository $tenants,
        private readonly UserTenantRepository $vinculos,
        private readonly UserRepository $users,
        private readonly SaidaDaEquipeRepository $saidas,
        private readonly PermissionChecker $permissionChecker,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/{tenantId}/user/{id}/desligado', name: 'app_tenant_user_desligado', requirements: ['tenantId' => '\d+', 'id' => '\d+'], methods: ['GET'])]
    public function ver(
        int $tenantId,
        int $id,
        Request $request,
        FolhaDoPontoNaFicha $folhaDoPonto,
        UserProfileRepository $perfis,
        TenantRoleRepository $tenantRoles,
        HierarquiaDePerfis $hierarquia,
        RegraDosPrimarios $regraDosPrimarios,
    ): Response {
        [$tenant, $quem, $user, $saida] = $this->autorizar($tenantId, $id);
        $podeReativar = $this->permissionChecker->canAdminister($quem, $tenant, 'admin.users.invite');
        $perfisParaReativar = $podeReativar ? $this->perfisParaReativar($quem, $tenant, $tenantRoles, $hierarquia, $regraDosPrimarios) : [];

        return $this->render('tenant/edit_user_role.html.twig', [
            'form'                       => $this->formDoPerfilVazio(),
            'formDadosPessoais'          => $this->formDosDadosPessoais($user, $perfis),
            'user'                       => $user,
            'tenantId'                   => $tenantId,
            'cabecalho'                  => ['codigo' => $saida['codigo'], 'perfil' => $saida['perfil_de_sistema'] ? TenantRole::NOME_EXIBIDO_PRIMARIO : $saida['perfil']],
            'registraPonto'              => false,
            'userAccesses'               => [],
            'resourceLabels'             => [],
            'tiposJustificativa'         => TipoJustificativa::asPlanarChoices(),
            'podeAnalisarJustificativas' => false,
            'colegas'                    => [],
            'desligado'                  => [
                'saiuEm'           => new \DateTimeImmutable($saida['saiu_em']),
                'motivo'           => $saida['motivo'],
                'podeReativar'     => $perfisParaReativar !== [],
                'perfis'           => $perfisParaReativar,
                'perfilSugeridoId' => $this->perfilSugerido($perfisParaReativar, $saida['perfil']),
            ],
        ] + $folhaDoPonto->montar($user, $tenant, (string) $request->query->get('competencia', '')));
    }

    #[Route('/{tenantId}/user/{id}/reativar', name: 'app_tenant_user_reativar', requirements: ['tenantId' => '\d+', 'id' => '\d+'], methods: ['POST'])]
    public function reativar(
        int $tenantId,
        int $id,
        Request $request,
        TenantRoleRepository $tenantRoles,
        CriarConviteEscritorioUseCase $criarConvite,
        ConviteMailer $mailer,
        RateLimiterFactory $conviteCriarLimiter,
    ): Response {
        [$tenant, $quem, $user] = $this->autorizar($tenantId, $id);
        if (!$this->permissionChecker->canAdminister($quem, $tenant, 'admin.users.invite')) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->isCsrfTokenValid('reativar_' . $user->getId(), $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF inválido.');
        }
        if (!$conviteCriarLimiter->create((string) $quem->getId())->consume()->isAccepted()) {
            throw new TooManyRequestsHttpException();
        }
        $perfil = $tenantRoles->find($request->request->getInt('tenant_role_id'));
        if (!$perfil instanceof TenantRole || $perfil->getTenant()?->getId() !== $tenant->getId()) {
            $this->addFlash('danger', $this->translator->trans('escritorio.flash.reativar_perfil_invalido'));
        } else {
            $this->convidarDeNovo(new CriarConviteEscritorioInput((string) $user->getEmail(), $user->getFullName(), $tenant, $perfil, $quem), $criarConvite, $mailer);
        }

        return $this->redirectToRoute('app_tenant_user_desligado', ['tenantId' => $tenantId, 'id' => $user->getId()]);
    }

    /** O convite pelo mesmo caminho da página de convites: recusa do caso de uso e falha do e-mail viram aviso. */
    private function convidarDeNovo(CriarConviteEscritorioInput $input, CriarConviteEscritorioUseCase $criarConvite, ConviteMailer $mailer): void
    {
        try {
            $emitido = $criarConvite->executar($input);
        } catch (\DomainException $recusa) {
            $this->addFlash('danger', $recusa->getMessage());

            return;
        }

        try {
            $mailer->enviarConviteEscritorio($emitido->convite, $emitido->token);
            $this->addFlash('success', $this->translator->trans('escritorio.flash.reativar_enviado', ['email' => $emitido->convite->getEmail()]));
        } catch (\RuntimeException) {
            $this->addFlash('danger', $this->translator->trans('escritorio.flash.reativar_email_falhou'));
        }
    }

    /**
     * Quem executa antes do alvo (auditoria 1.08): o alvo só é carregado depois das permissões, então de fora do
     * escritório a resposta é 403 com o alvo existente, inexistente, ativo ou desligado.
     *
     * @return array{Tenant, User, User, array{user_id: int, nome: string, email: string, codigo: ?string, perfil: ?string, perfil_de_sistema: bool, saiu_em: string, motivo: ?string}}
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
        // A consulta dos desligados já exige saída registrada neste escritório e nenhum vínculo ativo.
        $saida = $this->saidas->desligadosDoEscritorio((int) $tenant->getId(), $alvoId)[0] ?? null;
        $alvo = $saida === null ? null : $this->users->find($alvoId);
        if (!$alvo instanceof User) {
            throw $this->createNotFoundException();
        }

        return [$tenant, $quem, $alvo, $saida];
    }

    /** O form do perfil desabilitado e sem dado: o vínculo foi apagado na saída (D4). Nada é submetido aqui. */
    private function formDoPerfilVazio(): \Symfony\Component\Form\FormView
    {
        return $this->createForm(EditUserTenantRoleType::class, null, [
            'tenant_roles'              => [],
            'tenant_cargos'             => [],
            'tenant_lotacoes'           => [],
            'pode_marcar_controladoria' => true,
            'disabled'                  => true,
        ])->createView();
    }

    /** Os dados pessoais são da conta, não do vínculo: continuam e aparecem desabilitados. Sem perfil, nada é criado. */
    private function formDosDadosPessoais(User $user, UserProfileRepository $perfis): \Symfony\Component\Form\FormView
    {
        $perfil = $perfis->buscarPorUsuario($user);
        $dados = new DadosPessoaisInput();
        $dados->nomeCompleto = $perfil?->getNomeCompleto();
        $dados->cpf = $perfil?->getCpf();
        $dados->dataNascimento = $perfil?->getDataNascimento();
        $dados->ctps = $perfil?->getCtps();
        $dados->serie = $perfil?->getSerie();

        return $this->createForm(DadosPessoaisType::class, $dados, ['disabled' => true])->createView();
    }

    /**
     * Os perfis que quem reativa pode dar, como no convite: o de sistema só para primário ou Master (spec perfis-master
     * D4) e, para os demais, só perfil contido no de quem convida (C5). O caso de uso confere de novo.
     *
     * @return list<array{id: int, nome: string, rastro: ?string}>
     */
    private function perfisParaReativar(User $quem, Tenant $tenant, TenantRoleRepository $tenantRoles, HierarquiaDePerfis $hierarquia, RegraDosPrimarios $regraDosPrimarios): array
    {
        $podeGerirPrimarios = $regraDosPrimarios->podeGerirPrimarios($quem, $tenant);
        $perfis = [];
        foreach ($tenantRoles->findByTenantId((int) $tenant->getId()) as $perfil) {
            if (($perfil->isSystem() && !$podeGerirPrimarios) || !$hierarquia->podeAtribuirPerfil($quem, $tenant, $perfil)) {
                continue;
            }
            $perfis[] = ['id' => (int) $perfil->getId(), 'nome' => $perfil->getNomeExibido(), 'rastro' => $perfil->getName()];
        }

        return $perfis;
    }

    /** @param list<array{id: int, nome: string, rastro: ?string}> $perfis */
    private function perfilSugerido(array $perfis, ?string $perfilDaSaida): ?int
    {
        foreach ($perfis as $perfil) {
            if ($perfilDaSaida !== null && $perfil['rastro'] === $perfilDaSaida) {
                return $perfil['id'];
            }
        }

        return null;
    }
}
