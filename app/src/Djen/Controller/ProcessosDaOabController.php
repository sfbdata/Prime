<?php

declare(strict_types=1);

namespace App\Djen\Controller;

use App\Djen\Enum\MotivoFalhaDjen;
use App\Djen\Exception\AcompanhamentoInvalidoException;
use App\Djen\Enum\SituacaoDoPrazoDoProcesso;
use App\Djen\Repository\OabMonitoradaRepository;
use App\Djen\Repository\PublicacaoDoDiarioDaOabRepository;
use App\Djen\Repository\ProcessosDaOabRepository;
use App\Djen\Repository\PublicacaoDjenRepository;
use App\Djen\Service\ClassificacaoDoProcesso;
use App\Djen\Service\FiltroDeProcessosDaOab;
use App\Djen\UseCase\AcervoPorJurisdicaoUseCase;
use App\Djen\UseCase\AtualizarAnotacoesDoProcessoUseCase;
use App\Djen\UseCase\BuscarProcessosDaOabUseCase;
use App\Djen\UseCase\CadastrarProcessoNoPushUseCase;
use App\Djen\UseCase\ExcluirProcessoDoPushUseCase;
use App\Djen\UseCase\IncluirProcessoCadastradoNoPushUseCase;
use App\Djen\UseCase\IncluirProcessoNoAcompanhamentoUseCase;
use App\Djen\UseCase\PararDeAcompanharProcessoUseCase;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\Entity\Pasta;
use App\Pasta\Service\AcessoAPasta;
use App\Processo\DTO\CadastroDoProcessoInput;
use App\Processo\Exception\DadosDoProcessoInvalidosException;
use App\Processo\Service\ConsultasDoCnjGuardadas;
use App\Processo\Repository\ProcessoRepository;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Aba "Processos da OAB" do Push Processual (desenho 11): processos acompanhados, Relatório (números que a
 * OAB trouxe e ainda não são acompanhados), inclusão por número, anotações, parar de acompanhar e exportação.
 *
 * Acesso: módulos `djen` (Push) e `processos`, os dois. Toda leitura leva o escritório explícito.
 */
#[Route('/push-processual/processos')]
final class ProcessosDaOabController extends AbstractController
{
    private const POR_PAGINA = 25;
    /** Ordem das sub-abas na tela; a primeira (acervo) abre por padrão. Pedido do dono em 27/11: Acervo por jurisdição, Processos acompanhados, Processos relacionados. Os cartões (KPIs) levam sub=acompanhados porque o acervo ignora os filtros. */
    private const SUBABAS = ['acervo', 'acompanhados', 'relatorio'];

    public function __construct(
        private readonly PublicacaoDoDiarioDaOabRepository $diarioRepository,
        private readonly TenantContext $tenantContext,
        private readonly PermissionChecker $permissionChecker,
        private readonly ProcessosDaOabRepository $processosDaOab,
        private readonly FiltroDeProcessosDaOab $filtro,
        private readonly OabMonitoradaRepository $oabRepository,
        private readonly PublicacaoDjenRepository $publicacaoRepository,
        private readonly ProcessoRepository $processoRepository,
        private readonly AcessoAPasta $acessoAPasta,
        private readonly IncluirProcessoNoAcompanhamentoUseCase $incluir,
        private readonly PararDeAcompanharProcessoUseCase $parar,
        private readonly AtualizarAnotacoesDoProcessoUseCase $anotar,
        private readonly ExcluirProcessoDoPushUseCase $excluir,
        private readonly CadastrarProcessoNoPushUseCase $cadastrar,
        private readonly IncluirProcessoCadastradoNoPushUseCase $incluirCadastrado,
        private readonly ConsultasDoCnjGuardadas $consultasDoCnj,
        private readonly BuscarProcessosDaOabUseCase $buscar,
        private readonly AcervoPorJurisdicaoUseCase $acervoPorJurisdicao,
    ) {
    }

    #[Route('', name: 'push_processual_processos', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $tenant = $this->tenantComAcesso();
        if ($tenant === null) {
            return $this->negarAcesso();
        }

        $hoje = new \DateTimeImmutable('today');
        $sub = (string) $request->query->get('sub', self::SUBABAS[0]);
        $sub = \in_array($sub, self::SUBABAS, true) ? $sub : self::SUBABAS[0];
        $criterios = $this->criterios($request);

        $acompanhados = $this->acompanhados($tenant);
        $relatorio = $this->processosDaOab->relatorio($tenant, $this->idsOcultos(), $this->idsDasPastasOcultas());
        $filtroDoAcervo = $this->filtroDoAcervo($request);
        $acervo = $this->acervoPorJurisdicao->executar($tenant, $hoje, $filtroDoAcervo['grupo'], $filtroDoAcervo['orgao'], $filtroDoAcervo['q'], $this->idsOcultos());
        $semPasta = $this->filtro->semPastaDeTodos($acompanhados, $relatorio);
        $conjunto = $this->conjuntoDaLista($sub, $criterios['pasta'], $acompanhados, $relatorio, $semPasta);
        $filtradas = $sub === 'acervo' ? $acervo->linhas : $this->filtro->filtrar($conjunto, $criterios, $hoje);

        $pagina = max(1, (int) $request->query->get('pagina', 1));
        $totalPaginas = max(1, (int) ceil(\count($filtradas) / self::POR_PAGINA));
        $pagina = min($pagina, $totalPaginas);

        return $this->render('djen/processos.html.twig', [
            'abas' => $this->contagensDasAbas($tenant, \count($acompanhados)),
            'sub' => $sub,
            'sub_contagens' => ['acompanhados' => \count($acompanhados), 'relatorio' => \count($relatorio), 'acervo' => $acervo->totalDeOrgaos],
            'acervo' => $acervo,
            'acervo_grupo' => $filtroDoAcervo['grupo'],
            'acervo_orgao' => $filtroDoAcervo['orgao'],
            'acervo_q' => $filtroDoAcervo['q'],
            'indicadores' => ['semPasta' => \count($semPasta)] + $this->filtro->indicadores($acompanhados, $hoje),
            'numeros_do_relatorio' => array_map(static fn ($l): string => $l->numero, $relatorio),
            'linhas' => \array_slice($filtradas, ($pagina - 1) * self::POR_PAGINA, self::POR_PAGINA),
            'total' => \count($filtradas),
            'pagina' => $pagina,
            'total_paginas' => $totalPaginas,
        ] + $this->dadosFixosDaTela($tenant, $hoje, $criterios));
    }

    /**
     * @param array<string, string> $criterios
     *
     * @return array<string, mixed>
     */
    private function dadosFixosDaTela(Tenant $tenant, \DateTimeImmutable $hoje, array $criterios): array
    {
        return [
            'criterios' => $criterios,
            'tem_filtro' => array_filter($criterios) !== [],
            'oabs_opcoes' => $this->oabsDoFiltro($tenant),
            'areas' => ClassificacaoDoProcesso::AREAS,
            'fases' => ClassificacaoDoProcesso::FASES,
            'grupo_da_fase' => ClassificacaoDoProcesso::grupoDeCadaFase(),
            'hoje' => $hoje,
            'email_padrao' => $this->emailPadrao(),
        ];
    }

    #[Route('/exportar', name: 'push_processual_processos_exportar', methods: ['GET'])]
    public function exportar(Request $request): Response
    {
        $tenant = $this->tenantComAcesso();
        if ($tenant === null) {
            return $this->negarAcesso();
        }

        $hoje = new \DateTimeImmutable('today');
        $criterios = $this->criterios($request);
        $acompanhados = $this->acompanhados($tenant);
        $conjunto = $criterios['pasta'] === 's'
            ? $this->filtro->semPastaDeTodos($acompanhados, $this->processosDaOab->relatorio($tenant, $this->idsOcultos(), $this->idsDasPastasOcultas()))
            : $acompanhados;
        $linhas = $this->filtro->filtrar($conjunto, $criterios, $hoje);

        $resposta = new StreamedResponse(static function () use ($linhas, $hoje): void {
            $saida = fopen('php://output', 'wb');
            if ($saida === false) {
                return;
            }
            fwrite($saida, "\xEF\xBB\xBF");
            fputcsv($saida, ['Processo', 'Tribunal', 'Partes', 'Órgão', 'Área', 'Fase', 'Último movimento', 'Dias parado', 'OAB', 'Pasta', 'Observação'], ';');
            foreach ($linhas as $l) {
                fputcsv($saida, [
                    $l->numeroComMascara(), $l->tribunal, $l->partes, $l->orgao, $l->area ?? '', $l->fase ?? '',
                    $l->ultimoMovimento?->format('d/m/Y') ?? '', $l->diasParado($hoje) ?? '', $l->oab ?? '', $l->pastaNup ?? '', $l->observacao ?? '',
                ], ';');
            }
            fclose($saida);
        });
        $resposta->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $resposta->headers->set('Content-Disposition', 'attachment; filename="processos-da-oab.csv"');

        return $resposta;
    }

    #[Route('/incluir', name: 'push_processual_processos_incluir', methods: ['POST'])]
    public function incluir(Request $request): Response
    {
        $tenant = $this->tenantComAcesso();
        if ($tenant === null) {
            return $this->negarAcesso();
        }
        if (!$this->csrfValido($request)) {
            return $this->voltar('danger', 'Token de segurança inválido.');
        }

        /** @var User $usuario */
        $usuario = $this->getUser();
        $numero = (string) $request->request->get('numero', '');
        try {
            $this->incluir->executar($tenant, $usuario, $numero, $this->idsOcultos(), fn (Pasta $pasta): bool => $this->acessoAPasta->podeEditar($usuario, $pasta), (string) $request->request->get('email', ''), (string) $request->request->get('observacao', ''));
        } catch (AcompanhamentoInvalidoException $e) {
            return $this->voltar('danger', $e->getMessage());
        }

        return $this->voltar('success', sprintf('Processo %s incluído para acompanhamento.', trim($numero)));
    }

    #[Route('/incluir-do-relatorio', name: 'push_processual_processos_incluir_relatorio', methods: ['POST'])]
    public function incluirDoRelatorio(Request $request): Response
    {
        $tenant = $this->tenantComAcesso();
        if ($tenant === null) {
            return $this->negarAcesso();
        }
        if (!$this->csrfValido($request)) {
            return $this->voltar('danger', 'Token de segurança inválido.', ['sub' => 'relatorio']);
        }

        /** @var User $usuario */
        $usuario = $this->getUser();
        $incluidos = 0;
        foreach ($this->numeros($request) as $numero) {
            try {
                $this->incluir->executar($tenant, $usuario, $numero, $this->idsOcultos(), fn (Pasta $pasta): bool => $this->acessoAPasta->podeEditar($usuario, $pasta));
                ++$incluidos;
            } catch (AcompanhamentoInvalidoException) {
                // já acompanhado, com baixa ou de pasta oculta: segue com os demais
            }
        }

        return $this->voltar($incluidos > 0 ? 'success' : 'warning', sprintf('%d processo(s) incluído(s) no acompanhamento.', $incluidos), ['sub' => 'relatorio']);
    }

    #[Route('/parar', name: 'push_processual_processos_parar', methods: ['POST'])]
    public function parar(Request $request): Response
    {
        $tenant = $this->tenantComAcesso();
        if ($tenant === null) {
            return $this->negarAcesso();
        }
        if (!$this->csrfValido($request)) {
            return $this->voltar('danger', 'Token de segurança inválido.');
        }

        /** @var User $usuario */
        $usuario = $this->getUser();
        try {
            $parados = $this->parar->executar($tenant, $usuario, $this->numeros($request), $this->idsOcultos(), fn (Pasta $pasta): bool => $this->acessoAPasta->podeEditar($usuario, $pasta));
        } catch (AcompanhamentoInvalidoException $e) {
            return $this->voltar('danger', $e->getMessage());
        }

        return $this->voltar('success', sprintf('%d processo(s) deixaram de ser acompanhados. As publicações já recebidas continuam.', $parados));
    }

    /** Modal "Vincular processo", modo "Buscar processo existente" (desenho 11). */
    #[Route('/cadastrados', name: 'push_processual_processos_cadastrados', methods: ['GET'])]
    public function cadastrados(Request $request): Response
    {
        $tenant = $this->tenantComAcesso();
        if ($tenant === null) {
            return $this->json([], Response::HTTP_FORBIDDEN);
        }

        $user = $this->getUser();
        $ocultos = $user instanceof User ? $this->acessoAPasta->idsDosProcessosOcultos($user, $tenant) : [];
        $achados = $this->processosDaOab->buscarCadastrados($tenant, (string) $request->query->get('q', ''), $ocultos, 8, $user instanceof User ? $this->acessoAPasta->idsDasPastasOcultas($user, $tenant) : []);

        return $this->json($achados);
    }

    #[Route('/incluir-cadastrado', name: 'push_processual_processos_incluir_cadastrado', methods: ['POST'])]
    public function incluirCadastrado(Request $request): Response
    {
        $tenant = $this->tenantComAcesso();
        if ($tenant === null) {
            return $this->negarAcesso();
        }
        if (!$this->csrfValido($request)) {
            return $this->voltar('danger', 'Token de segurança inválido.');
        }

        /** @var User $usuario */
        $usuario = $this->getUser();
        $numero = (string) $request->request->get('numero', '');
        try {
            $this->incluirCadastrado->executarPorNumero($tenant, $usuario, $numero, $this->idsOcultos(), fn (Pasta $pasta): bool => $this->acessoAPasta->podeEditar($usuario, $pasta));
        } catch (AcompanhamentoInvalidoException $e) {
            return $this->voltar('danger', $e->getMessage());
        }

        return $this->voltar('success', sprintf('Processo %s vinculado. As publicações passam a aparecer como Vinculadas.', trim($numero)));
    }

    /** Modal "Vincular processo", modo "Cadastrar novo (CNJ)" (desenho 11). */
    #[Route('/buscar', name: 'push_processual_processos_buscar', methods: ['POST'])]
    public function buscarDaOab(Request $request): Response
    {
        $tenant = $this->tenantComAcesso();
        if ($tenant === null) {
            return $this->negarAcesso();
        }
        if (!$this->csrfValido($request)) {
            return $this->voltar('danger', 'Token de segurança inválido.');
        }

        try {
            $busca = $this->buscar->executar($tenant, new \DateTimeImmutable('today'), $this->idsOcultos());
        } catch (AcompanhamentoInvalidoException $e) {
            $this->addFlash('warning', $e->getMessage());

            return $this->redirectToRoute('push_processual_oabs');
        } catch (\Throwable) {
            return $this->voltar('danger', 'Não foi possível buscar os processos agora. Tente novamente em instantes.');
        }

        $mensagem = sprintf('Busca concluída: %d processos encontrados para %s.', $busca->processos, implode(', ', $busca->oabs));
        // O UseCase já tentou de novo; se o DJEN seguiu "muito ocupado", a OAB ficou sem o histórico.
        $ocupadas = array_keys($busca->resultado->getFalhas(), MotivoFalhaDjen::SistemaOcupado->value, true);
        if ($ocupadas !== []) {
            return $this->voltar('warning', sprintf(
                'Diário Oficial ocupado, tente de novo em alguns minutos. Ficou sem resposta: %s. %s',
                implode(', ', $ocupadas),
                $mensagem,
            ));
        }
        if ($busca->resultado->temFalhas()) {
            return $this->voltar('warning', 'Busca parcial (alguns tribunais não responderam). ' . $mensagem);
        }

        return $this->voltar('success', $mensagem);
    }

    #[Route('/cadastrar', name: 'push_processual_processos_cadastrar', methods: ['POST'])]
    public function cadastrar(Request $request): Response
    {
        $tenant = $this->tenantComAcesso();
        if ($tenant === null) {
            return $this->negarAcesso();
        }
        if (!$this->csrfValido($request)) {
            return $this->voltar('danger', 'Token de segurança inválido.');
        }

        /** @var User $usuario */
        $usuario = $this->getUser();
        $entrada = CadastroDoProcessoInput::fromRequest($request);
        $consulta = $this->consultasDoCnj->buscar($tenant, $usuario, $request->getSession()->getId(), $entrada->numeroSoDigitos());
        $sn = static fn (string $campo): ?bool => match ((string) $request->request->get($campo, '')) {
            '1' => true,
            '0' => false,
            default => null,
        };
        try {
            $this->cadastrar->executar($tenant, $usuario, $entrada, $this->idsOcultos(), fn (Pasta $pasta): bool => $this->acessoAPasta->podeEditar($usuario, $pasta), $consulta, [
                'valorCausa' => (string) $request->request->get('valorCausa', ''),
                'jurisdicao' => (string) $request->request->get('jurisdicao', ''),
                'segredo' => $sn('segredo'),
                'digital' => $sn('digital'),
                'gratuita' => $sn('gratuita'),
                'tutela' => $sn('tutela'),
                'prioridade' => $sn('prioridade'),
            ]);
        } catch (DadosDoProcessoInvalidosException|AcompanhamentoInvalidoException $e) {
            return $this->voltar('danger', $e->getMessage());
        }

        return $this->voltar('success', sprintf('Processo %s cadastrado e incluído no monitoramento.', $entrada->numeroProcesso));
    }

    #[Route('/excluir', name: 'push_processual_processos_excluir', methods: ['POST'])]
    public function excluir(Request $request): Response
    {
        $tenant = $this->tenantComAcesso();
        if ($tenant === null) {
            return $this->negarAcesso();
        }
        if (!$this->csrfValido($request)) {
            return $this->voltar('danger', 'Token de segurança inválido.');
        }

        /** @var User $usuario */
        $usuario = $this->getUser();
        try {
            $this->excluir->executar($tenant, $usuario, (string) $request->request->get('numero', ''));
        } catch (AcompanhamentoInvalidoException $e) {
            return $this->voltar('danger', $e->getMessage());
        }

        return $this->voltar('success', 'Processo excluído.');
    }

    #[Route('/anotacoes', name: 'push_processual_processos_anotacoes', methods: ['POST'])]
    public function anotacoes(Request $request): Response
    {
        $tenant = $this->tenantComAcesso();
        if ($tenant === null) {
            return $this->negarAcesso();
        }
        if (!$this->csrfValido($request)) {
            return $this->voltar('danger', 'Token de segurança inválido.');
        }

        /** @var User $usuario */
        $usuario = $this->getUser();
        $numero = (string) $request->request->get('numero', '');
        try {
            $this->anotar->executar(
                $tenant,
                $usuario,
                $numero,
                (string) $request->request->get('observacao', ''),
                (string) $request->request->get('area', ''),
                (string) $request->request->get('fase', ''),
                (string) $request->request->get('email', ''),
                $this->processoRepository->findByNumeroProcessoDoTenant((string) preg_replace('/\D/', '', $numero), $tenant)?->getId(),
                $this->idsOcultos(),
            );
        } catch (AcompanhamentoInvalidoException $e) {
            return $this->voltar('danger', $e->getMessage());
        }

        return $this->voltar('success', 'Anotações salvas.');
    }

    /**
     * @param list<\App\Djen\DTO\LinhaDoProcessoDaOab> $acompanhados
     * @param list<\App\Djen\DTO\LinhaDoProcessoDaOab> $relatorio
     * @param list<\App\Djen\DTO\LinhaDoProcessoDaOab> $semPasta     acompanhados e Relatório sem pasta
     *
     * @return list<\App\Djen\DTO\LinhaDoProcessoDaOab>
     */
    private function conjuntoDaLista(string $sub, string $pasta, array $acompanhados, array $relatorio, array $semPasta): array
    {
        return match (true) {
            $sub === 'relatorio' => $relatorio,
            $pasta === 's' => $semPasta,
            default => $acompanhados,
        };
    }

    /** @return list<\App\Djen\DTO\LinhaDoProcessoDaOab> */
    private function acompanhados(Tenant $tenant): array
    {
        return $this->processosDaOab->acompanhados($tenant, $this->idsOcultos(), $this->idsDasPastasOcultas());
    }

    /** @return list<int> pastas que a pessoa não vê: não aparecem como pasta do processo */
    private function idsDasPastasOcultas(): array
    {
        $user = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();

        return $user instanceof User && $tenant !== null ? $this->acessoAPasta->idsDasPastasOcultas($user, $tenant) : [];
    }

    /** @return list<int> */
    private function idsOcultos(): array
    {
        $user = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();

        return $user instanceof User && $tenant !== null ? $this->acessoAPasta->idsDosProcessosOcultos($user, $tenant) : [];
    }

    /** @return array{grupo: string, orgao: string, q: string} */
    private function filtroDoAcervo(Request $request): array
    {
        $grupo = (string) $request->query->get('grupo', '');

        return [
            'grupo' => \in_array($grupo, SituacaoDoPrazoDoProcesso::grupos(), true) ? $grupo : '',
            'orgao' => trim((string) $request->query->get('orgao', '')),
            'q' => preg_replace('/\D/', '', (string) $request->query->get('q', '')) ?? '',
        ];
    }

    /** @return array{busca: string, oab: string, mov: string, area: string, fase: string, pasta: string} */
    private function criterios(Request $request): array
    {
        $mov = (string) $request->query->get('mov', '');
        $pasta = (string) $request->query->get('pasta', '');

        return [
            'busca' => trim((string) $request->query->get('busca', '')),
            'oab' => (string) $request->query->get('oab', ''),
            'mov' => \in_array($mov, FiltroDeProcessosDaOab::MOVIMENTACOES, true) ? $mov : '',
            'area' => (string) $request->query->get('area', ''),
            'fase' => (string) $request->query->get('fase', ''),
            'pasta' => \in_array($pasta, ['c', 's'], true) ? $pasta : '',
        ];
    }

    /** @return list<string> */
    private function oabsDoFiltro(Tenant $tenant): array
    {
        return array_map(static fn ($oab): string => $oab->getNumero() . '/' . $oab->getUf(), $this->oabRepository->listarDoTenant($tenant));
    }

    private function emailPadrao(): string
    {
        $user = $this->getUser();

        return $user instanceof User ? (string) $user->getEmail() : '';
    }

    /** @return list<string> */
    private function numeros(Request $request): array
    {
        $numeros = $request->request->all('numeros');

        return array_values(array_filter(array_map('strval', $numeros), static fn (string $n): bool => $n !== ''));
    }

    private function csrfValido(Request $request): bool
    {
        return $this->isCsrfTokenValid('push_processos', (string) $request->request->get('_token'));
    }

    /** @param array<string, string> $parametros */
    private function voltar(string $tipo, string $mensagem, array $parametros = []): Response
    {
        $this->addFlash($tipo, $mensagem);

        // Sem destino dito, volta à lista de acompanhados (de onde saem estas ações), não à aba padrão (acervo).
        return $this->redirectToRoute('push_processual_processos', $parametros !== [] ? $parametros : ['sub' => 'acompanhados']);
    }

    /**
     * @return array{publicacoesNovas: int, processos: int, diarioNovas: int, oabs: int}
     */
    private function contagensDasAbas(Tenant $tenant, int $processos): array
    {
        $user = $this->getUser();
        $ocultos = $user instanceof User ? $this->acessoAPasta->numerosDeProcessoOcultos($user, $tenant) : [];

        return [
            'publicacoesNovas' => $this->publicacaoRepository->contarIndicadoresDoTenant($tenant, new \DateTimeImmutable('today'), $ocultos)['naoLidas'],
            'processos' => $processos,
            'diarioNovas' => $this->getUser() instanceof User ? $this->diarioRepository->contarNaoLidasDoUsuario($tenant, $this->getUser()) : 0,
            'oabs' => \count($this->oabRepository->listarDoTenant($tenant)),
        ];
    }

    private function tenantComAcesso(): ?Tenant
    {
        $user = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();

        if ($user instanceof User && $tenant !== null
            && $this->permissionChecker->canAccessModule($user, $tenant, 'djen')
            && $this->permissionChecker->canAccessModule($user, $tenant, 'processos')) {
            return $tenant;
        }

        return null;
    }

    private function negarAcesso(): Response
    {
        $this->addFlash('warning', 'Você não tem permissão para acessar os processos do Push Processual.');

        return $this->redirectToRoute('homepage');
    }
}
