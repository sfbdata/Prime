<?php

declare(strict_types=1);

namespace App\Ponto\Controller;

use App\Ponto\Entity\BlocoJornada;
use App\Ponto\Entity\BlocoJornadaColaborador;
use App\Ponto\Entity\JornadaColaborador;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\Repository\JornadaColaboradorRepository;
use App\Ponto\DTO\AlterarAssinaturaComSelfieInput;
use App\Ponto\DTO\AlterarRegistroDePontoInput;
use App\Ponto\DTO\VersaoDaJornadaInput;
use App\Ponto\Exception\AssinaturaComSelfieRecusadaException;
use App\Ponto\Exception\ChoqueDeJornadaException;
use App\Ponto\Exception\VersaoDaJornadaNaoEncontradaException;
use App\Ponto\Exception\VersaoDaJornadaRecusadaException;
use App\Ponto\Service\AssinaturaComSelfie;
use App\Ponto\Service\ChoqueDaJornadaProposta;
use App\Ponto\Service\TextoDoPonto;
use App\Ponto\Service\HistoricoDeJornadas;
use App\Ponto\UseCase\AlterarAssinaturaComSelfieUseCase;
use App\Ponto\UseCase\AlterarRegistroDePontoUseCase;
use App\Ponto\UseCase\ExcluirVersaoDaJornadaUseCase;
use App\Ponto\UseCase\LimparJornadaPessoalUseCase;
use App\Ponto\UseCase\SalvarVersaoDaJornadaUseCase;
use App\Repository\TenantRepository;
use App\Repository\UserTenantRepository;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use App\Shared\Trait\ValidaCsrfAjaxTrait;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/tenant/{tenantId}/user/{id}')]
final class JornadaColaboradorController extends AbstractController
{
    use ValidaCsrfAjaxTrait;

    /** Dois salvamentos da mesma jornada ao mesmo tempo: o segundo bate no índice único (spec seguranca-b-jornada). */
    public const JORNADA_ALTERADA_AO_MESMO_TEMPO = 'Esta jornada acabou de ser alterada; recarregue e tente de novo.';

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly UserTenantRepository $userTenantRepository,
        private readonly TenantRepository $tenantRepository,
        private readonly JornadaColaboradorRepository $jornadas,
        private readonly ChoqueDaJornadaProposta $choqueDaProposta,
        private readonly ClockInterface $relogio,
        private readonly TranslatorInterface $tradutor,
        private readonly AssinaturaComSelfie $assinaturaComSelfie,
    ) {}

    #[Route('/jornada-colaborador', name: 'app_jornada_colaborador_get', methods: ['GET'])]
    public function get(
        int $tenantId,
        User $user,
        PermissionChecker $permissionChecker
    ): JsonResponse {
        $currentUser = $this->getUser();

        if (!$currentUser) {
            throw $this->createAccessDeniedException();
        }

        $isSuperAdmin = in_array('ROLE_SUPER_ADMIN', $currentUser->getRoles(), true);
        $tenant       = $this->tenantContext->getCurrentTenant();
        $isOwnTenant  = $tenant?->getId() === $tenantId;

        if (!$isSuperAdmin && !($isOwnTenant && $permissionChecker->canAdminister($currentUser, $tenant, 'admin.users.manage'))) {
            throw $this->createAccessDeniedException('Sem permissão para gerenciar jornadas.');
        }

        // O usuário-alvo precisa pertencer ao tenant da URL — vale também para super-admin
        // (escopo pela URL, consistente com as rotas admin de ponto).
        $urlTenant = $this->tenantRepository->find($tenantId);
        if ($urlTenant === null || !$this->userTenantRepository->existeVinculoAtivo($user, $urlTenant)) {
            throw $this->createNotFoundException('Usuário não pertence a este tenant.');
        }

        $hoje          = $this->relogio->now();
        $historico     = $this->jornadas->historicoDe($user, $urlTenant);
        $jornada       = $historico?->vigenteEm($hoje);
        $jornadaTenant = $urlTenant->getJornadaTenant();

        $blocosTenant = $jornadaTenant !== null ? $this->blocosEmLista($jornadaTenant->getBlocos()) : [];

        $cargaUsuario = $jornada?->getCargaHorariaSemanal();
        $cargaEfetiva = $cargaUsuario ?? $jornadaTenant?->getCargaHorariaSemanal() ?? 2400;

        $temBlocosUsuario = $jornada !== null && !$jornada->getBlocos()->isEmpty();
        $temCamposLegados = $jornada !== null && !$temBlocosUsuario && (
            $jornada->getEntrada1() !== null || $jornada->getSaida1() !== null
        );

        $blocosUsuario = $temBlocosUsuario ? $this->blocosEmLista($jornada->getBlocos()) : [];

        return $this->json([
            'hoje'                 => $hoje->format('Y-m-d'),
            'versaoVigenteId'      => $jornada?->getId(),
            'versoes'              => $this->versoesEmLista($historico, $jornada, $hoje),
            'cargaHorariaSemanal'  => $cargaEfetiva,
            'alertaHabilitado'     => $jornada?->isAlertaHabilitado() ?? true,
            // M16.1: a escolha da versão vigente (null segue o escritório), o padrão do escritório e o Global do Master.
            'assinaturaComSelfie'  => $jornada?->getAssinaturaComSelfie(),
            'assinaturaComSelfieDoEscritorio' => ['ligada' => $this->assinaturaComSelfie->padraoDoEscritorio($urlTenant), 'liberada' => $this->assinaturaComSelfie->liberadaPeloMaster()],
            'blocos'               => $blocosUsuario,
            'temBlocosUsuario'     => $temBlocosUsuario,
            'temCamposLegados'     => $temCamposLegados,
            'jornadaTenant'        => [
                'cargaHorariaSemanal' => $jornadaTenant?->getCargaHorariaSemanal(),
                'alertaHabilitado'    => $jornadaTenant?->isAlertaHabilitado() ?? true,
                'blocos'              => $blocosTenant,
            ],
        ]);
    }

    #[Route('/jornada-colaborador', name: 'app_jornada_colaborador_save', methods: ['POST'])]
    public function save(
        int $tenantId,
        User $user,
        Request $request,
        PermissionChecker $permissionChecker,
        SalvarVersaoDaJornadaUseCase $salvarVersao,
    ): JsonResponse {
        $currentUser = $this->getUser();

        if (!$currentUser) {
            throw $this->createAccessDeniedException();
        }

        $isSuperAdmin = in_array('ROLE_SUPER_ADMIN', $currentUser->getRoles(), true);
        $tenant       = $this->tenantContext->getCurrentTenant();
        $isOwnTenant  = $tenant?->getId() === $tenantId;

        if (!$isSuperAdmin && !($isOwnTenant && $permissionChecker->canAdminister($currentUser, $tenant, 'admin.users.manage'))) {
            throw $this->createAccessDeniedException('Sem permissão para gerenciar jornadas.');
        }

        // O usuário-alvo precisa pertencer ao tenant da URL — vale também para super-admin
        // (escopo pela URL, consistente com as rotas admin de ponto).
        $urlTenant = $this->tenantRepository->find($tenantId);
        if ($urlTenant === null || !$this->userTenantRepository->existeVinculoAtivo($user, $urlTenant)) {
            throw $this->createNotFoundException('Usuário não pertence a este tenant.');
        }

        // CSRF após os guards de autorização (a falha de autz/tenant tem prioridade e fica testável).
        $this->validarCsrfAjax($request);

        $data = json_decode((string) $request->getContent(), true);

        $selfie = is_array($data) ? self::assinaturaComSelfieDaRequisicao($data) : null;   // M16.1: [informou, valor] ou null (fora do formato)
        if ($selfie === null) {
            return $this->json(['erro' => $this->tradutor->trans('ponto_servidor.comum.payload_invalido')], Response::HTTP_BAD_REQUEST);
        }

        $carga  = (int) ($data['cargaHorariaSemanal'] ?? 0);
        $alerta = (bool) ($data['alertaHabilitado'] ?? true);
        $blocos = $data['blocos'] ?? [];

        if ($carga < 60 || $carga > 2640) {
            return $this->json(['erro' => $this->tradutor->trans('ponto_servidor.jornada.carga_semanal')], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (!is_array($blocos) || count($blocos) > 7) {
            return $this->json(['erro' => $this->tradutor->trans('ponto_servidor.jornada.max_blocos')], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $erros = $this->validarBlocos($blocos, $carga);
        if ($erros !== null) {
            return $this->json(['erro' => $erros], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Spec ponto-jornada-vigencia §10.2: sem a data, a nova versão vale a partir de hoje; editar exige a data.
        $versaoId      = $data['versaoId'] ?? null;
        $valeAPartirDe = $this->dataDaRequisicao($data['valeAPartirDe'] ?? null, $versaoId === null);
        if ($valeAPartirDe === null) {
            return $this->json(['erro' => $this->tradutor->trans('ponto_servidor.jornada.data_vigencia')], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($versaoId !== null && (!is_int($versaoId) || $versaoId < 1)) {
            return $this->json(['erro' => $this->tradutor->trans('ponto_servidor.comum.payload_invalido')], Response::HTTP_BAD_REQUEST);
        }

        $blocosPropostos = array_map($this->blocoDaRequisicao(...), $blocos);
        $historico       = $this->jornadas->historicoDe($user, $urlTenant);
        if (($choque = $this->choqueDaProposta->texto($user, $urlTenant, $historico?->vigenteEm($valeAPartirDe), $blocosPropostos)) !== null) {
            return $this->json(['erro' => $choque->traduzir($this->tradutor)], Response::HTTP_UNPROCESSABLE_ENTITY);   // regra 3: quem marcou primeiro fica
        }
        // Mudar a data de uma versão pode deixar valendo hoje outra (a anterior): ela também passa pela conferência.
        if ($historico !== null && $versaoId !== null
            && ($choque = $this->choqueDoQueValeHojeDepoisDeMudarAData($user, $urlTenant, $historico, $versaoId, $valeAPartirDe)) !== null) {
            return $this->json(['erro' => $choque->traduzir($this->tradutor)], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $salvarVersao->executar($user, $urlTenant, new VersaoDaJornadaInput($valeAPartirDe, $carga, $alerta, $blocosPropostos, $versaoId, null, $selfie[0], $selfie[1]));
        } catch (VersaoDaJornadaNaoEncontradaException $naoEncontrada) {
            return $this->json(['erro' => $this->tradutor->trans($naoEncontrada->chave())], Response::HTTP_NOT_FOUND);
        } catch (VersaoDaJornadaRecusadaException $recusada) {
            return $this->json(['erro' => $this->tradutor->trans($recusada->chave(), $recusada->parametros())], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (UniqueConstraintViolationException) {
            // Dois salvamentos ao mesmo tempo na mesma data: 409, não 500.
            return $this->json(['erro' => $this->tradutor->trans('ponto_servidor.comum.jornada_alterada')], Response::HTTP_CONFLICT);
        }

        return $this->json(['ok' => true]);
    }

    /**
     * A assinatura da folha com selfie e localização da versão (spec ponto-folha-code128-e-selfie, M16.1, §5): sem a
     * chave `assinaturaComSelfie`, não informou (a versão fica com o que tinha); `null` segue o escritório; `true` ou
     * `false`. Outro valor: null (pedido fora do formato).
     *
     * @param array<mixed> $data
     *
     * @return array{bool, ?bool}|null
     */
    private static function assinaturaComSelfieDaRequisicao(array $data): ?array
    {
        if (!array_key_exists('assinaturaComSelfie', $data)) {
            return [false, null];
        }
        $valor = $data['assinaturaComSelfie'];

        return $valor === null || is_bool($valor) ? [true, $valor] : null;
    }

    #[Route('/jornada-colaborador', name: 'app_jornada_colaborador_delete', methods: ['DELETE'])]
    public function delete(
        int $tenantId,
        User $user,
        Request $request,
        PermissionChecker $permissionChecker,
        LimparJornadaPessoalUseCase $limparJornada,
    ): JsonResponse {
        $currentUser = $this->getUser();

        if (!$currentUser) {
            throw $this->createAccessDeniedException();
        }

        $isSuperAdmin = in_array('ROLE_SUPER_ADMIN', $currentUser->getRoles(), true);
        $tenant       = $this->tenantContext->getCurrentTenant();
        $isOwnTenant  = $tenant?->getId() === $tenantId;

        if (!$isSuperAdmin && !($isOwnTenant && $permissionChecker->canAdminister($currentUser, $tenant, 'admin.users.manage'))) {
            throw $this->createAccessDeniedException('Sem permissão para gerenciar jornadas.');
        }

        // O usuário-alvo precisa pertencer ao tenant da URL — vale também para super-admin
        // (escopo pela URL, consistente com as rotas admin de ponto).
        $urlTenant = $this->tenantRepository->find($tenantId);
        if ($urlTenant === null || !$this->userTenantRepository->existeVinculoAtivo($user, $urlTenant)) {
            throw $this->createNotFoundException('Usuário não pertence a este tenant.');
        }

        // CSRF após os guards de autorização (a falha de autz/tenant tem prioridade e fica testável).
        $this->validarCsrfAjax($request);

        // Spec ponto-jornada-vigencia §10.2.5: apaga todas as versões; a folha volta a usar a padrão.
        $vigenteHoje = $this->jornadas->findByUserETenant($user, $urlTenant);
        if ($vigenteHoje !== null && ($choque = $this->choqueDaProposta->texto($user, $urlTenant, $vigenteHoje, [])) !== null) {
            return $this->json(['erro' => $choque->traduzir($this->tradutor)], Response::HTTP_UNPROCESSABLE_ENTITY);   // sem a pessoal vale a padrão
        }

        $limparJornada->executar($user, $urlTenant);

        return $this->json(['ok' => true]);
    }

    /**
     * Exclui uma versão do histórico (spec ponto-jornada-vigencia §10.2.4): os dias dela passam para a versão vizinha.
     * Quando a excluída é a que vale hoje, a que passa a valer hoje passa pela conferência de choque entre escritórios.
     */
    #[Route('/jornada-colaborador/versao/{versaoId}', name: 'app_jornada_colaborador_versao_delete', requirements: ['versaoId' => '\d+'], methods: ['DELETE'])]
    public function excluirVersao(
        int $tenantId,
        User $user,
        int $versaoId,
        Request $request,
        PermissionChecker $permissionChecker,
        ExcluirVersaoDaJornadaUseCase $excluirVersao,
    ): JsonResponse {
        $urlTenant = $this->exigirAdminDoEscritorioDaPessoa($tenantId, $user, $permissionChecker);
        $this->validarCsrfAjax($request);

        $historico   = $this->jornadas->historicoDe($user, $urlTenant);
        $vigenteHoje = $historico?->vigenteEm($this->relogio->now());
        if ($historico !== null && $vigenteHoje !== null && $vigenteHoje->getId() === $versaoId
            && ($choque = $this->choqueDoQuePassaAValerHoje($user, $urlTenant, $historico, $vigenteHoje)) !== null) {
            return $this->json(['erro' => $choque->traduzir($this->tradutor)], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $excluirVersao->executar($user, $urlTenant, $versaoId);
        } catch (VersaoDaJornadaNaoEncontradaException $naoEncontrada) {
            return $this->json(['erro' => $this->tradutor->trans($naoEncontrada->chave())], Response::HTTP_NOT_FOUND);
        } catch (VersaoDaJornadaRecusadaException $recusada) {
            return $this->json(['erro' => $this->tradutor->trans($recusada->chave(), $recusada->parametros())], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(['ok' => true]);
    }

    /**
     * Liga ou desliga a chave "Registra ponto eletrônico" da pessoa NESTE escritório (spec seguranca-b-jornada, regras 2
     * e 3). Mesma guarda da jornada: `admin.users.manage` no escritório da sessão (ou Master) e vínculo ativo da pessoa
     * no escritório da URL. Ligar recusa com 422 quando a jornada daqui bate com outro escritório.
     */
    #[Route('/registra-ponto', name: 'app_jornada_colaborador_registra_ponto', methods: ['POST'])]
    public function registraPonto(
        int $tenantId,
        User $user,
        Request $request,
        PermissionChecker $permissionChecker,
        AlterarRegistroDePontoUseCase $alterarRegistroDePonto,
    ): JsonResponse {
        $urlTenant = $this->exigirAdminDoEscritorioDaPessoa($tenantId, $user, $permissionChecker);
        $this->validarCsrfAjax($request);

        $data = json_decode((string) $request->getContent(), true);
        if (!is_array($data) || !is_bool($data['registraPonto'] ?? null)) {
            return $this->json(['erro' => $this->tradutor->trans('ponto_servidor.comum.payload_invalido')], Response::HTTP_BAD_REQUEST);
        }

        try {
            $alterarRegistroDePonto->executar(new AlterarRegistroDePontoInput($user, $urlTenant, $data['registraPonto']));
        } catch (ChoqueDeJornadaException $choque) {
            return $this->json(['erro' => $choque->texto()->traduzir($this->tradutor)], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(['ok' => true, 'registraPonto' => $data['registraPonto']]);
    }

    /**
     * Liga ou desliga a chave "Assinatura da folha com selfie e localização" da pessoa NESTE escritório (spec
     * ponto-folha-code128-e-selfie, M16.1, §5): grava na hora a escolha explícita na versão da jornada que vale hoje.
     * Mesma guarda da chave "Registra ponto eletrônico". Sem a liberação do Master, ou sem versão valendo hoje: 422.
     */
    #[Route('/assinatura-com-selfie', name: 'app_jornada_colaborador_assinatura_com_selfie', methods: ['POST'])]
    public function assinaturaComSelfie(
        int $tenantId,
        User $user,
        Request $request,
        PermissionChecker $permissionChecker,
        AlterarAssinaturaComSelfieUseCase $alterarAssinaturaComSelfie,
    ): JsonResponse {
        $urlTenant = $this->exigirAdminDoEscritorioDaPessoa($tenantId, $user, $permissionChecker);
        $this->validarCsrfAjax($request);

        $data = json_decode((string) $request->getContent(), true);
        if (!is_array($data) || !is_bool($data['assinaturaComSelfie'] ?? null)) {
            return $this->json(['erro' => $this->tradutor->trans('ponto_servidor.comum.payload_invalido')], Response::HTTP_BAD_REQUEST);
        }

        try {
            $alterarAssinaturaComSelfie->executar(new AlterarAssinaturaComSelfieInput($user, $urlTenant, $data['assinaturaComSelfie']));
        } catch (AssinaturaComSelfieRecusadaException $recusada) {
            return $this->json(['erro' => $this->tradutor->trans($recusada->chave())], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(['ok' => true, 'assinaturaComSelfie' => $data['assinaturaComSelfie']]);
    }

    /** A guarda das rotas da página do colaborador: devolve o escritório da URL, onde a pessoa tem vínculo ativo. */
    private function exigirAdminDoEscritorioDaPessoa(int $tenantId, User $user, PermissionChecker $permissionChecker): Tenant
    {
        $currentUser = $this->getUser();
        if (!$currentUser instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $tenant = $this->tenantContext->getCurrentTenant();
        $isSuperAdmin = in_array('ROLE_SUPER_ADMIN', $currentUser->getRoles(), true);
        $isOwnTenant = $tenant?->getId() === $tenantId;
        if (!$isSuperAdmin && !($isOwnTenant && $permissionChecker->canAdminister($currentUser, $tenant, 'admin.users.manage'))) {
            throw $this->createAccessDeniedException('Sem permissão para gerenciar o ponto.');
        }
        $urlTenant = $this->tenantRepository->find($tenantId);
        if ($urlTenant === null || !$this->userTenantRepository->existeVinculoAtivo($user, $urlTenant)) {
            throw $this->createNotFoundException('Usuário não pertence a este tenant.');
        }

        return $urlTenant;
    }

    /** Sem a versão de hoje (excluída), vale hoje a vizinha, ou a padrão: ela não pode bater com outro escritório. */
    private function choqueDoQuePassaAValerHoje(User $user, Tenant $tenant, HistoricoDeJornadas $historico, JornadaColaborador $sai): ?TextoDoPonto
    {
        $passaAValer = $historico->semA($sai)?->vigenteEm($this->relogio->now());

        return $this->choqueDaProposta->texto($user, $tenant, $passaAValer, $passaAValer?->getBlocos()->toArray() ?? []);
    }

    /**
     * O que vale hoje depois de a versão `$versaoId` passar para `$data`, conferido contra os outros escritórios. Nada a
     * conferir quando segue valendo o mesmo de antes, ou quando passa a valer a própria editada (os blocos propostos já
     * foram conferidos). Versão que não é do histórico fica para o UseCase recusar.
     */
    private function choqueDoQueValeHojeDepoisDeMudarAData(
        User $user,
        Tenant $tenant,
        HistoricoDeJornadas $historico,
        int $versaoId,
        \DateTimeImmutable $data,
    ): ?TextoDoPonto {
        $editada = null;
        foreach ($historico->versoes() as $versao) {
            if ($versao->getId() === $versaoId) {
                $editada = $versao;
            }
        }
        if ($editada === null) {
            return null;
        }

        $hoje   = $this->relogio->now();
        $movida = $editada->propostaComBlocos([])->setValeAPartirDe($data);
        $depois = HistoricoDeJornadas::das([...($historico->semA($editada)?->versoes() ?? []), $movida])?->vigenteEm($hoje);
        if ($depois === $movida || $depois === $historico->vigenteEm($hoje)) {
            return null;
        }

        return $this->choqueDaProposta->texto($user, $tenant, $depois, $depois?->getBlocos()->toArray() ?? []);
    }

    /** @param array<string, mixed> $blocoData */
    private function blocoDaRequisicao(array $blocoData): BlocoJornadaColaborador
    {
        $bloco = new BlocoJornadaColaborador();
        $bloco->setDiasSemana(array_map('intval', (array) ($blocoData['diasSemana'] ?? [])));
        $bloco->setEntrada((string) ($blocoData['entrada'] ?? '09:00'));
        $bloco->setRepouso(($blocoData['repouso'] ?? '') !== '' ? (string) $blocoData['repouso'] : null);
        $bloco->setRetorno(($blocoData['retorno'] ?? '') !== '' ? (string) $blocoData['retorno'] : null);
        $bloco->setSaida((string) ($blocoData['saida'] ?? '18:00'));
        $bloco->setMinutosBloco($this->calcularMinutosBloco($bloco));

        return $bloco;
    }

    /** `Y-m-d` válido entre 2000 e 2099 vira a data; ausente vira hoje quando `$hojeSeAusente`; o resto, `null`. */
    private function dataDaRequisicao(mixed $valor, bool $hojeSeAusente): ?\DateTimeImmutable
    {
        if ($valor === null || $valor === '') {
            return $hojeSeAusente ? $this->relogio->now()->setTime(0, 0) : null;
        }
        if (!is_string($valor)) {
            return null;
        }
        $data = \DateTimeImmutable::createFromFormat('!Y-m-d', $valor);
        if ($data === false || $data->format('Y-m-d') !== $valor) {
            return null;
        }

        return $valor >= '2000-01-01' && $valor <= '2099-12-31' ? $data : null;
    }

    /**
     * As versões para o histórico da aba, da mais antiga para a mais nova. `ate` é a véspera da seguinte (`null` na
     * última); `valeParaTras` marca a mais antiga quando ela cobre os dias antes da data dela (§10.1).
     *
     * @return list<array<string, mixed>>
     */
    private function versoesEmLista(?HistoricoDeJornadas $historico, ?JornadaColaborador $vigente, \DateTimeImmutable $hoje): array
    {
        if ($historico === null) {
            return [];
        }
        $versoes = $historico->versoes();
        $lista   = [];
        foreach ($versoes as $i => $versao) {
            $inicio  = $versao->getValeAPartirDe();
            $seguinte = $versoes[$i + 1] ?? null;
            $lista[] = [
                'id'                  => $versao->getId(),
                'valeAPartirDe'       => $inicio->format('Y-m-d'),
                'ate'                 => $seguinte?->getValeAPartirDe()->modify('-1 day')->format('Y-m-d'),
                'valeParaTras'        => $i === 0 && $historico->vigenteEm($inicio->modify('-1 day')) === $versao,
                'vigente'             => $versao === $vigente,
                'agendada'            => $inicio->format('Y-m-d') > $hoje->format('Y-m-d'),
                'cargaHorariaSemanal' => $versao->getCargaHorariaSemanal(),
                'blocos'              => $this->blocosEmLista($versao->getBlocos()),
            ];
        }

        return $lista;
    }

    /**
     * @param iterable<BlocoJornada|BlocoJornadaColaborador> $blocos blocos da jornada pessoal ou da padrão
     *
     * @return list<array<string, mixed>>
     */
    private function blocosEmLista(iterable $blocos): array
    {
        $lista = [];
        foreach ($blocos as $b) {
            $lista[] = [
                'diasSemana'   => $b->getDiasSemana(),
                'entrada'      => $b->getEntrada(),
                'repouso'      => $b->getRepouso(),
                'retorno'      => $b->getRetorno(),
                'saida'        => $b->getSaida(),
                'minutosBloco' => $b->getMinutosBloco(),
            ];
        }

        return $lista;
    }

    private function validarBlocos(array $blocos, int $cargaSemanal): ?string
    {
        $diasUsados   = [];
        $totalMinutos = 0;

        foreach ($blocos as $i => $b) {
            $dias = array_map('intval', (array) ($b['diasSemana'] ?? []));

            if (empty($dias)) {
                return $this->tradutor->trans('ponto_servidor.jornada.bloco_sem_dias', ['n' => $i + 1]);
            }

            foreach ($dias as $dia) {
                if ($dia < 1 || $dia > 7) {
                    return $this->tradutor->trans('ponto_servidor.jornada.dia_invalido', ['n' => $i + 1, 'dia' => $dia]);
                }
                if (in_array($dia, $diasUsados, true)) {
                    return $this->tradutor->trans('ponto_servidor.jornada.dia_repetido', ['dia' => $dia]);
                }
                $diasUsados[] = $dia;
            }

            $bloco = new BlocoJornadaColaborador();
            $bloco->setEntrada((string) ($b['entrada'] ?? '09:00'));
            $bloco->setRepouso($b['repouso'] !== '' ? (string) ($b['repouso'] ?? null) : null);
            $bloco->setRetorno($b['retorno'] !== '' ? (string) ($b['retorno'] ?? null) : null);
            $bloco->setSaida((string) ($b['saida'] ?? '18:00'));

            $minutos = $this->calcularMinutosBloco($bloco);

            if ($minutos <= 0) {
                return $this->tradutor->trans('ponto_servidor.jornada.bloco_carga_invalida', ['n' => $i + 1]);
            }

            $totalMinutos += $minutos * count($dias);
        }

        if (!empty($blocos) && $totalMinutos !== $cargaSemanal) {
            return $this->tradutor->trans('ponto_servidor.jornada.soma_blocos', [
                'soma' => sprintf('%dh%02dm', intdiv($totalMinutos, 60), $totalMinutos % 60),
                'carga' => sprintf('%dh%02dm', intdiv($cargaSemanal, 60), $cargaSemanal % 60),
            ]);
        }

        return null;
    }

    private function calcularMinutosBloco(BlocoJornadaColaborador $bloco): int
    {
        [$hE, $mE] = array_map('intval', explode(':', $bloco->getEntrada()));
        [$hS, $mS] = array_map('intval', explode(':', $bloco->getSaida()));

        $total = ($hS * 60 + $mS) - ($hE * 60 + $mE);

        if ($bloco->getRepouso() !== null && $bloco->getRetorno() !== null) {
            [$hR, $mR]   = array_map('intval', explode(':', $bloco->getRepouso()));
            [$hRt, $mRt] = array_map('intval', explode(':', $bloco->getRetorno()));
            $total -= ($hRt * 60 + $mRt) - ($hR * 60 + $mR);
        }

        return max(0, $total);
    }
}
