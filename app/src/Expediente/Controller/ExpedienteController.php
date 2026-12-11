<?php

declare(strict_types=1);

namespace App\Expediente\Controller;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Cobranca\Service\ResolvedorIdentificadorDaPasta;
use App\Expediente\DTO\ClienteDaNovaPastaOutput;
use App\Expediente\DTO\CriarMarcadorDTO;
use App\Expediente\Exception\ColunasDoExpedienteInvalidasException;
use App\Expediente\Repository\MarcadorRepository;
use App\Expediente\Exception\ClienteForaDoAlcanceException;
use App\Expediente\Service\ClienteDaNovaPasta;
use App\Expediente\Service\DocumentoDaNovaPasta;
use App\Expediente\UseCase\BuscarClientesDaNovaPastaUseCase;
use App\Expediente\UseCase\PainelDoClienteDaNovaPastaUseCase;
use App\Expediente\UseCase\CriarMarcadorUseCase;
use App\Expediente\UseCase\EditarMarcadorUseCase;
use App\Expediente\UseCase\ExcluirMarcadorUseCase;
use App\Expediente\UseCase\GravarColunasDoExpedienteUseCase;
use App\Expediente\UseCase\ObterColunasDoExpedienteUseCase;
use App\Expediente\UseCase\ReordenarMarcadorUseCase;
use App\Expediente\UseCase\SincronizarMarcadoresDaPastaUseCase;
use App\Expediente\Service\CsvDaListaDoExpediente;
use App\Pasta\Attribute\PastaPorId;
use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\NivelDeAcesso;
use App\Pasta\Exception\CadeadoRecusadoException;
use App\Pasta\Exception\PastaDeOutroEscritorioException;
use App\Pasta\Exception\SemPermissaoParaEditarPastaException;
use App\Pasta\Exception\SemPermissaoParaVerPastaException;
use App\Pasta\Repository\PastaCompartilhamentoRepository;
use App\Pasta\Repository\PastaDestaqueRepository;
use App\Pasta\Repository\PastaRepository;
use App\Pasta\Service\AcessoAPasta;
use App\Pasta\Service\EscopoDePastas;
use App\Pasta\Service\NumeracaoDePastaInterface;
use App\Pasta\UseCase\AlternarTrancaDaPastaUseCase;
use App\Pasta\UseCase\DestacarPastaUseCase;
use App\Pasta\UseCase\RenomearClienteDaPastaUseCase;
use App\Profile\UseCase\ObterNomesDasColunasUseCase;
use App\Repository\UserRepository;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use App\Sync\Repository\TenantDriveConexaoRepository;

final class ExpedienteController extends AbstractController
{
    private const PER_PAGE = 50;

    /** "Pastas por página" do Visualizar (desenho 1.1, E12). */
    private const POR_PAGINA = [25, 50, 100];

    /** Token único das ações da Lista (F2, trancar, destacar, reordenar). O pedido de acesso usa o da pasta. */
    public const CSRF_LISTA = 'expediente_lista';

    public function __construct(
        private readonly PastaRepository $pastaRepository,
        private readonly UserRepository $userRepository,
        private readonly MarcadorRepository $marcadorRepository,
        private readonly CriarMarcadorUseCase $criarMarcadorUseCase,
        private readonly ExcluirMarcadorUseCase $excluirMarcadorUseCase,
        private readonly EditarMarcadorUseCase $editarMarcadorUseCase,
        private readonly SincronizarMarcadoresDaPastaUseCase $sincronizarMarcadoresUseCase,
        private readonly \App\Pasta\Service\PastasEditaveisDaPagina $pastasEditaveis,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly ValidatorInterface $validator,
        private readonly PermissionChecker $permissionChecker,
        private readonly TenantContext $tenantContext,
        private readonly ReordenarMarcadorUseCase $reordenarMarcadorUseCase,
        private readonly RenomearClienteDaPastaUseCase $renomearClienteUseCase,
        private readonly AlternarTrancaDaPastaUseCase $alternarTrancaUseCase,
        private readonly DestacarPastaUseCase $destacarPastaUseCase,
        private readonly PastaDestaqueRepository $destaqueRepository,
        private readonly NumeracaoDePastaInterface $numeracaoDePasta,
        private readonly CsvDaListaDoExpediente $csvDaLista,
        private readonly ObterNomesDasColunasUseCase $obterNomesDasColunas,
        private readonly AcessoAPasta $acessoAPasta,
        private readonly GravarColunasDoExpedienteUseCase $gravarColunasUseCase,
        private readonly TenantDriveConexaoRepository $conexoesDoDrive,
        private readonly ObterColunasDoExpedienteUseCase $obterColunasUseCase,
        private readonly ResolvedorIdentificadorDaPasta $identificadorDaPasta,
        private readonly PastaCompartilhamentoRepository $compartilhamentos,
        private readonly EscopoDePastas $escopoDePastas,
        private readonly ClockInterface $relogio,
    ) {
    }

    /**
     * Parâmetros que o deep-link `?painel=acervo-geral` repassa ao XHR do painel. Allowlist de
     * propósito: `busca` fica de fora — é texto livre (pode trazer nome de cliente, PII) e não
     * deve viajar pela barra de endereço (ver a persistência do painel no index.html.twig).
     */
    private const PARAMS_DEEP_LINK_ACERVO = [
        'status', 'responsavel', 'prioridade', 'data_de', 'data_ate', 'criado_por', 'concluida', 'ordenar', 'direcao', 'page',
        'expediente', 'por_pagina',
    ];

    #[Route('/expediente', name: 'expediente_index')]
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user   = $this->getUser();
        $tenant = $this->assertAccess($user);

        return $this->render('expediente/index.html.twig', $this->dadosDoTrilho($tenant) + [
            'painelInicial'    => $this->painelInicialDoDeepLink($request),
            'souAdministrador' => $this->acessoAPasta->podeConfigurar($user, $tenant),
            // "Importar do Google Drive" só aparece com o Drive do escritório conectado (spec importar-do-drive.md).
            'driveConectado'   => $this->conexoesDoDrive->findAtivaDoTenant($tenant) !== null,
        ]);
    }

    /**
     * Só o trilho, para a tela redesenhá-lo depois de criar, editar, excluir ou reordenar um marcador (E12).
     * Também devolve, no cabeçalho, a lista de marcadores para o modal "Mover para".
     */
    #[Route('/expediente/trilho', name: 'expediente_trilho', methods: ['GET'])]
    public function trilho(): Response
    {
        /** @var User $user */
        $user   = $this->getUser();
        $tenant = $this->assertAccess($user);

        return $this->render('expediente/_trilho.html.twig', $this->dadosDoTrilho($tenant));
    }

    /** @return array<string, mixed> */
    private function dadosDoTrilho(Tenant $tenant): array
    {
        /** @var User $usuario */
        $usuario = $this->getUser();

        return [
            'podeExcluirMarcador' => $this->excluirMarcadorUseCase->podeExcluir($usuario, $tenant),
            'pastas'              => $this->marcadorRepository->findRaizPorTenant($tenant),
            'contagemPastas'      => $this->pastaRepository->countPorMarcadores($tenant, $this->quemConsulta()),
            'contagemRaiz'        => $this->pastaRepository->countPorMarcadoresDeTopoComFilhos($tenant, $this->quemConsulta()),
            'contagensExpediente' => $this->pastaRepository->contagensDosFiltrosDoExpediente($tenant, $this->quemConsulta()),
            'totalPastas'         => $this->pastaRepository->countByFilters([], $tenant, $this->quemConsulta()),
        ];
    }

    /**
     * URL do painel que a tela abre de cara quando chega por link (ex.: número clicável do
     * Dashboard): `?painel=acervo-geral&criado_por=5&data_de=...`. Devolve null sem o deep-link,
     * e a tela segue o comportamento de sempre (restaura o estado salvo ou abre o acervo limpo).
     * Os filtros só são repassados; quem os valida e aplica é o próprio endpoint do painel.
     */
    private function painelInicialDoDeepLink(Request $request): ?string
    {
        if ($request->query->get('painel') !== 'acervo-geral') {
            return null;
        }

        $query  = $request->query->all();
        $params = [];
        foreach (self::PARAMS_DEEP_LINK_ACERVO as $chave) {
            $valor = $query[$chave] ?? null;
            if (is_string($valor) && trim($valor) !== '') {
                $params[$chave] = trim($valor);
            }
        }

        return $this->generateUrl('expediente_acervo_geral', $params);
    }

    #[Route('/expediente/marcador', name: 'expediente_marcador_criar', methods: ['POST'])]
    public function criarMarcador(Request $request): JsonResponse
    {
        /** @var User $user */
        $user   = $this->getUser();
        $tenant = $this->assertAccess($user);

        if (!$this->isCsrfTokenValid('marcador', $request->request->get('_token'))) {
            return $this->json(['erro' => 'Token inválido.'], Response::HTTP_FORBIDDEN);
        }

        $cor = $request->request->get('cor');

        $dto = new CriarMarcadorDTO(
            nome:  trim((string) $request->request->get('nome', '')),
            paiId: $request->request->get('pai_id') !== null && $request->request->get('pai_id') !== ''
                ? (int) $request->request->get('pai_id')
                : null,
            cor:   ($cor === '' || $cor === null) ? null : (string) $cor,
            descricao: $request->request->has('descricao') ? (string) $request->request->get('descricao') : null,
        );

        $erros = $this->validator->validate($dto);
        if (count($erros) > 0) {
            return $this->json(['erro' => (string) $erros->get(0)->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $marcador = $this->criarMarcadorUseCase->executar($dto, $user, $tenant);
        } catch (\DomainException $e) {
            return $this->json(['erro' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json([
            'id'          => $marcador->getId(),
            'nome'        => $marcador->getNome(),
            'cor'         => $marcador->getCor(),
            'descricao'   => $marcador->getDescricao(),
            'paiId'       => $marcador->getPai()?->getId(),
            'csrfExcluir' => $this->csrfTokenManager->getToken('excluir_marcador_' . $marcador->getId())->getValue(),
            'csrfEditar'  => $this->csrfTokenManager->getToken('editar_marcador_' . $marcador->getId())->getValue(),
        ], Response::HTTP_CREATED);
    }

    #[Route('/expediente/marcador/{id}', name: 'expediente_marcador_editar', methods: ['PATCH'])]
    public function editarMarcador(int $id, Request $request): JsonResponse
    {
        /** @var User $user */
        $user   = $this->getUser();
        $tenant = $this->assertAccess($user);

        if (!$this->isCsrfTokenValid('editar_marcador_' . $id, $request->request->get('_token'))) {
            return $this->json(['erro' => 'Token inválido.'], Response::HTTP_FORBIDDEN);
        }

        $nome = trim((string) $request->request->get('nome', ''));
        if ($nome === '' || mb_strlen($nome) > 100) {
            return $this->json(['erro' => 'Nome inválido.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $cor = $request->request->get('cor');
        $cor = ($cor === '' || $cor === null) ? null : (string) $cor;

        try {
            // "Dentro de (submarcador)" (E12) só muda o pai quando o campo vem: o modal antigo não o manda.
            $trocarPai = $request->request->has('pai_id');
            $paiId     = (string) $request->request->get('pai_id', '');
            $marcador  = $this->editarMarcadorUseCase->executar(
                $id,
                $nome,
                $cor,
                $tenant,
                $request->request->has('descricao') ? (string) $request->request->get('descricao') : null,
                $trocarPai,
                $paiId === '' ? null : (int) $paiId,
            );
        } catch (\DomainException $e) {
            return $this->json(['erro' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json([
            'id'        => $marcador->getId(),
            'nome'      => $marcador->getNome(),
            'cor'       => $marcador->getCor(),
            'descricao' => $marcador->getDescricao(),
            'paiId'     => $marcador->getPai()?->getId(),
        ]);
    }

    #[Route('/expediente/marcador/{id}', name: 'expediente_marcador_excluir', methods: ['DELETE'])]
    public function excluirMarcador(int $id, Request $request): JsonResponse
    {
        /** @var User $user */
        $user   = $this->getUser();
        $tenant = $this->assertAccess($user);

        if (!$this->isCsrfTokenValid('excluir_marcador_' . $id, $request->request->get('_token'))) {
            return $this->json(['erro' => 'Token inválido.'], Response::HTTP_FORBIDDEN);
        }

        if (!$this->excluirMarcadorUseCase->podeExcluir($user, $tenant)) {
            return $this->json(['erro' => ExcluirMarcadorUseCase::RECUSA], Response::HTTP_FORBIDDEN);
        }

        try {
            $marcador = $this->excluirMarcadorUseCase->executar($id, $tenant, $user);
        } catch (\DomainException $e) {
            return $this->json(['erro' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        }

        return $this->json([
            'id'    => $marcador->getId(),
            'paiId' => $marcador->getPai()?->getId(),
        ]);
    }

    #[Route('/expediente/marcador/{id}/pastas', name: 'expediente_marcador_pastas', methods: ['GET'])]
    public function pastasPorMarcador(int $id, Request $request): Response
    {
        /** @var User $user */
        $user   = $this->getUser();
        $tenant = $this->assertAccess($user);

        if (!$request->isXmlHttpRequest()) {
            return $this->redirectToRoute('expediente_index');
        }

        $marcador = $this->marcadorRepository->findPorTenant($id, $tenant);

        if ($marcador === null) {
            return $this->json(['erro' => 'Marcador não encontrado.'], Response::HTTP_NOT_FOUND);
        }

        $filters             = $this->filtrosDaRequest($request);
        $hasFilters          = array_filter($filters, fn($v) => $v !== '');
        [$ordenar, $direcao] = $this->ordenacaoDaRequest($request);

        $page = max(1, $request->query->getInt('page', 1));

        $totalItems = $hasFilters
            ? $this->pastaRepository->countByFiltrosEMarcador($filters, $marcador, $tenant, $user)
            : $this->pastaRepository->countPorMarcador($marcador, $tenant, $user);

        $porPagina  = $this->porPaginaDaRequest($request);
        $totalPages = max(1, (int) ceil($totalItems / $porPagina));
        $page       = min($page, $totalPages);

        $pastas = $hasFilters
            ? $this->pastaRepository->findByFiltrosEMarcador($filters, $marcador, $tenant, $page, $porPagina, $ordenar, $direcao, $user, $user)
            : $this->pastaRepository->findPorMarcador($marcador, $tenant, $page, $porPagina, $ordenar, $direcao, $user, $user);

        $urlPainel = $this->generateUrl('expediente_marcador_pastas', ['id' => $id]);

        return $this->render('expediente/_painel_marcador.html.twig', [
            'marcador'     => $marcador,
            'pastas'       => $pastas,
            'filters'      => $filters,
            'ordenar'      => $ordenar,
            'direcao'      => $direcao,
            'responsaveis' => $this->userRepository->findColaboradoresAtivosPorTenant($tenant),
            'fotosResponsaveis' => $this->userRepository->findFotoPorColaboradores($tenant),
            'formAction'   => $urlPainel,
            'pagination'   => [
                'current_page' => $page,
                'per_page'     => $porPagina,
                'total_items'  => $totalItems,
                'total_pages'  => $totalPages,
            ],
        ] + $this->extrasDaLista($pastas, $user, $tenant));
    }

    // Pasta excluída (lápide) é somente-leitura: o PastaSomenteLeituraListener recusa pelo id.
    #[Route('/expediente/pasta/{id}/marcadores', name: 'expediente_pasta_marcadores', methods: ['POST'])]
    #[PastaPorId('id')]
    public function atualizarMarcadoresDaPasta(int $id, Request $request): JsonResponse
    {
        /** @var User $user */
        $user   = $this->getUser();
        $tenant = $this->assertAccess($user);

        if (!$this->isCsrfTokenValid('pasta_marcadores_' . $id, $request->request->get('_token'))) {
            return $this->json(['erro' => 'Token inválido.'], Response::HTTP_FORBIDDEN);
        }

        $marcadorIds = $request->request->all('marcadores') ?? [];
        $marcadorIds = array_map('intval', array_filter($marcadorIds, fn($v) => $v !== '' && $v !== null));

        try {
            $pasta = $this->sincronizarMarcadoresUseCase->executar($id, $marcadorIds, $user, $tenant);
        } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e) {
            return $this->json(['erro' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        } catch (\App\Pasta\Exception\SemPermissaoParaEditarPastaException $e) {
            return $this->json(['erro' => $e->getMessage()], Response::HTTP_FORBIDDEN);
        }

        return $this->json([
            'pastaId'    => $pasta->getId(),
            // array_values é obrigatório: removeMarcador() deixa lacunas nos índices da coleção
            // e toArray()/array_map() preservam essas chaves, fazendo json_encode() serializar
            // um OBJETO ({"2":{…}}) em vez de uma lista. O JS consumidor faz marcadores.map(),
            // que estoura TypeError nesse formato — a gravação já ocorreu, mas a tela acusa
            // "Erro de comunicação." e o modal não fecha.
            'marcadores' => array_values(array_map(
                fn($m) => ['id' => $m->getId(), 'nome' => $m->getNome(), 'cor' => $m->getCor()],
                $pasta->getMarcadores()->toArray()
            )),
        ]);
    }

    #[Route('/expediente/marcador/{id}/reordenar', name: 'expediente_marcador_reordenar', methods: ['POST'])]
    public function reordenarMarcador(int $id, Request $request): JsonResponse
    {
        /** @var User $user */
        $user   = $this->getUser();
        $tenant = $this->assertAccess($user);

        if (!$this->isCsrfTokenValid(self::CSRF_LISTA, $request->request->get('_token'))) {
            return $this->json(['erro' => 'Token inválido.'], Response::HTTP_FORBIDDEN);
        }

        try {
            $this->reordenarMarcadorUseCase->executar(
                $id,
                $request->request->getInt('alvo_id'),
                $request->request->getBoolean('depois'),
                $tenant,
            );
        } catch (\DomainException $e) {
            return $this->json(['erro' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(['ok' => true]);
    }

    // F2 da Lista: muda só o identificador da pasta. Lápide recusada pelo PastaSomenteLeituraListener.
    #[Route('/expediente/pasta/{id}/nome', name: 'expediente_pasta_nome', methods: ['POST'])]
    public function renomearClienteDaPasta(Pasta $pasta, Request $request): JsonResponse
    {
        /** @var User $user */
        $user   = $this->getUser();
        $tenant = $this->assertAccess($user);

        if (!$this->isCsrfTokenValid(self::CSRF_LISTA, $request->request->get('_token'))) {
            return $this->json(['erro' => 'Token inválido.'], Response::HTTP_FORBIDDEN);
        }

        try {
            $nome = $this->renomearClienteUseCase->executar($pasta, (string) $request->request->get('nome', ''), $user, $tenant);
        } catch (PastaDeOutroEscritorioException) {
            return $this->json(['erro' => 'Pasta não encontrada.'], Response::HTTP_NOT_FOUND);
        } catch (SemPermissaoParaEditarPastaException $e) {
            return $this->json(['erro' => $e->getMessage()], Response::HTTP_FORBIDDEN);
        } catch (\DomainException $e) {
            return $this->json(['erro' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(['nome' => $nome]);
    }

    #[Route('/expediente/pasta/{id}/trancar', name: 'expediente_pasta_trancar', methods: ['POST'])]
    public function alternarTrancaDaPasta(Pasta $pasta, Request $request): JsonResponse
    {
        /** @var User $user */
        $user   = $this->getUser();
        $tenant = $this->assertAccess($user);

        if (!$this->isCsrfTokenValid(self::CSRF_LISTA, $request->request->get('_token'))) {
            return $this->json(['erro' => 'Token inválido.'], Response::HTTP_FORBIDDEN);
        }

        try {
            $cadeado = $this->alternarTrancaUseCase->executar($pasta, $user, $tenant);
        } catch (PastaDeOutroEscritorioException) {
            return $this->json(['erro' => 'Pasta não encontrada.'], Response::HTTP_NOT_FOUND);
        } catch (CadeadoRecusadoException $e) {
            return $this->json(['erro' => $e->getMessage()], Response::HTTP_FORBIDDEN);
        }

        return $this->json([
            'trancada' => $cadeado->temCadeado,
            'por'      => $cadeado->temCadeado ? $user->getFullName() : null,
            'em'       => $cadeado->temCadeado ? (new \DateTimeImmutable())->format('d/m/Y') : null,
        ]);
    }

    #[Route('/expediente/pasta/{id}/destaque', name: 'expediente_pasta_destaque', methods: ['POST'])]
    public function destacarPasta(Pasta $pasta, Request $request): JsonResponse
    {
        /** @var User $user */
        $user   = $this->getUser();
        $tenant = $this->assertAccess($user);

        if (!$this->isCsrfTokenValid(self::CSRF_LISTA, $request->request->get('_token'))) {
            return $this->json(['erro' => 'Token inválido.'], Response::HTTP_FORBIDDEN);
        }

        $cor = (string) $request->request->get('cor', '');

        try {
            $final = $this->destacarPastaUseCase->executar($pasta, $cor === '' ? null : $cor, $user, $tenant);
        } catch (PastaDeOutroEscritorioException) {
            return $this->json(['erro' => 'Pasta não encontrada.'], Response::HTTP_NOT_FOUND);
        } catch (SemPermissaoParaVerPastaException $e) {
            return $this->json(['erro' => $e->getMessage()], Response::HTTP_FORBIDDEN);
        } catch (\DomainException $e) {
            return $this->json(['erro' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(['cor' => $final]);
    }

    /**
     * Menu "Colunas da tabela": guarda o ajuste do usuário logado neste escritório (corpo JSON
     * `{colunas: {id: bool}|null}`; `null` volta ao padrão). Token da Lista no cabeçalho `X-CSRF-Token`.
     */
    #[Route('/expediente/colunas', name: 'expediente_colunas_gravar', methods: ['POST'])]
    public function gravarColunas(Request $request): JsonResponse
    {
        /** @var User $user */
        $user   = $this->getUser();
        $tenant = $this->assertAccess($user);

        if (!$this->isCsrfTokenValid(self::CSRF_LISTA, (string) $request->headers->get('X-CSRF-Token', ''))) {
            return $this->json(['erro' => 'Token inválido.'], Response::HTTP_FORBIDDEN);
        }

        try {
            $this->gravarColunasUseCase->executar($tenant, $user, $this->colunasDoCorpo($request));
        } catch (ColunasDoExpedienteInvalidasException $e) {
            return $this->json(['erro' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json(['ok' => true]);
    }

    /** O campo `colunas` do corpo JSON; corpo que não é objeto JSON ou sem o campo é recusado. */
    private function colunasDoCorpo(Request $request): mixed
    {
        try {
            $corpo = $request->toArray();
        } catch (JsonException) {
            throw new ColunasDoExpedienteInvalidasException();
        }

        if (!array_key_exists('colunas', $corpo)) {
            throw new ColunasDoExpedienteInvalidasException();
        }

        return $corpo['colunas'];
    }

    /**
     * "Exportar colunas visíveis (CSV)" (E12): todas as pastas da consulta (não só a página), com os mesmos
     * filtros, a mesma ordem e só as colunas pedidas. `marcador` restringe ao painel de um marcador.
     */
    #[Route('/expediente/exportar.csv', name: 'expediente_exportar_csv', methods: ['GET'])]
    public function exportarCsv(Request $request): Response
    {
        /** @var User $user */
        $user   = $this->getUser();
        $tenant = $this->assertAccess($user);

        $filters             = $this->filtrosDaRequest($request);
        [$ordenar, $direcao] = $this->ordenacaoDaRequest($request);
        $colunas             = array_filter(explode(',', (string) $request->query->get('colunas', '')));

        $marcadorId = $request->query->getInt('marcador');
        if ($marcadorId > 0) {
            $marcador = $this->marcadorRepository->findPorTenant($marcadorId, $tenant);
            if ($marcador === null) {
                throw $this->createNotFoundException('Marcador não encontrado.');
            }
            $total  = $this->pastaRepository->countByFiltrosEMarcador($filters, $marcador, $tenant, $user);
            $pastas = $this->pastaRepository->findByFiltrosEMarcador($filters, $marcador, $tenant, 1, max(1, $total), $ordenar, $direcao, $user, $user);
        } else {
            $total  = $this->pastaRepository->countByFilters($filters, $tenant, $user);
            $pastas = $this->pastaRepository->findByFilters($filters, $tenant, 1, max(1, $total), $ordenar, $direcao, $user, $user);
        }

        $ids = array_map(static fn (Pasta $p): int => (int) $p->getId(), $pastas);
        $ocultas = array_map(static fn (): bool => true, array_filter(
            $this->acessoAPasta->niveisEmLote($user, $pastas),
            static fn (NivelDeAcesso $n): bool => !$n->podeVer(),
        ));
        $csv = $this->csvDaLista->gerar($pastas, $colunas, $this->pastaRepository->reusPorPasta($ids, $tenant), $ocultas, reuComoParte: true, nomes: $this->obterNomesDasColunas->executar($tenant, $user));

        return new Response($csv, Response::HTTP_OK, [
            'Content-Type'        => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="expediente-pastas.csv"',
            'Cache-Control'       => 'no-store',
        ]);
    }

    /**
     * Nova Pasta do desenho 1.1 (E12): o próximo número, só informativo (o servidor numera de novo ao
     * salvar, com trava), e os clientes parecidos com quantas pastas cada um já tem e se há um cadastro só
     * por trás do nome (é a ele que o pasta_new liga a nova pasta).
     */
    #[Route('/expediente/nova-pasta/sugestoes', name: 'expediente_nova_pasta_sugestoes', methods: ['GET'])]
    public function sugestoesDaNovaPasta(Request $request): JsonResponse
    {
        /** @var User $user */
        $user   = $this->getUser();
        $tenant = $this->assertAccess($user);

        $nomes     = $this->pastaRepository->nomesDeClienteParecidos((string) $request->query->get('q', ''), $tenant, quemBusca: $user);
        $cadastros = $this->pastaRepository->cadastroUnicoPorNomeDeCliente(array_map('strval', array_keys($nomes)), $tenant, $user);

        return $this->json([
            'proximoNumero' => (string) ($this->numeracaoDePasta->maiorNumero($tenant) + 1),
            'clientes'      => array_map(
                static fn (string $nome, int $total): array => [
                    'nome'     => $nome,
                    'total'    => $total,
                    // A segunda frase do aviso ("será vinculada ao mesmo cadastro") só aparece quando é verdade.
                    'cadastro' => isset($cadastros[mb_strtoupper(trim($nome))]),
                ],
                array_map('strval', array_keys($nomes)),
                array_values($nomes),
            ),
        ]);
    }

    /**
     * Lista de clientes da Nova Pasta (M1, desenho 03 VS 09.12.26): os cadastros parecidos com o que se digitou, com o
     * documento sem o final (`123.456.7**-**`), e à parte os nomes que só existem como texto nas pastas.
     */
    #[Route('/expediente/nova-pasta/clientes', name: 'expediente_nova_pasta_clientes', methods: ['GET'])]
    public function clientesDaNovaPasta(Request $request, BuscarClientesDaNovaPastaUseCase $buscar): JsonResponse
    {
        /** @var User $user */
        $user   = $this->getUser();
        $tenant = $this->assertAccessNovaPasta($user);
        $termo  = (string) $request->query->get('q', '');

        return $this->json([
            'clientes'    => array_map(
                static fn (ClienteDaNovaPastaOutput $c): array => $c->paraJson(),
                $buscar->executar($termo, $user, $tenant),
            ),
            'semCadastro' => $buscar->nomesSemCadastro($termo, $user, $tenant),
        ]);
    }

    /**
     * O painel do cliente escolhido na Nova Pasta (M1): documento sem o final, pastas e NUPs recentes, a qualificação do
     * cadastro (também sem o documento inteiro) e os campos que faltam. Cliente de outro escritório, fora do escopo de
     * quem é restrito ou que a pessoa não vê responde 404.
     */
    #[Route('/expediente/nova-pasta/clientes/{id}', name: 'expediente_nova_pasta_cliente', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function clienteDaNovaPasta(int $id, PainelDoClienteDaNovaPastaUseCase $painel): JsonResponse
    {
        /** @var User $user */
        $user   = $this->getUser();
        $tenant = $this->assertAccessNovaPasta($user);

        try {
            return $this->json($painel->executar($id, $user, $tenant)->paraJson());
        } catch (ClienteForaDoAlcanceException $e) {
            return $this->json(['erro' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        }
    }

    /**
     * Consulta o CPF/CNPJ digitado na Nova Pasta (`d`): o tipo, se os dígitos conferem e, quando conferem, se o escritório já tem
     * esse documento. Cadastro que a pessoa pode escolher vem com nome e pastas dela; sem a permissão de ver cliente, só como
     * `{oculto: true}`. O documento nunca volta na resposta. Vai por POST, no corpo, para não ficar no log de acesso nem no
     * histórico do navegador (auditoria de 11/12/2026); o token CSRF `ajax` vai no cabeçalho `X-CSRF-Token`.
     */
    #[Route('/expediente/nova-pasta/documento', name: 'expediente_nova_pasta_documento', methods: ['POST'])]
    public function documentoDaNovaPasta(Request $request, DocumentoDaNovaPasta $documento): JsonResponse
    {
        /** @var User $user */
        $user   = $this->getUser();
        $tenant = $this->assertAccessNovaPasta($user);

        if (!$this->isCsrfTokenValid('ajax', (string) $request->headers->get('X-CSRF-Token', ''))) {
            return $this->json(['erro' => 'Token inválido. Recarregue a página e tente de novo.'], Response::HTTP_FORBIDDEN);
        }

        return $this->json($documento->consultar((string) $request->request->get('d', ''), $user, $tenant));
    }

    /**
     * Confere os 3 últimos dígitos do documento do cliente escolhido na Nova Pasta (`digitos`). Quem confere é o servidor,
     * sem limite de tentativas (decisão do dono, 11/12/2026). O token CSRF `ajax` vai no cabeçalho `X-CSRF-Token`.
     */
    #[Route('/expediente/nova-pasta/clientes/{id}/conferir', name: 'expediente_nova_pasta_cliente_conferir', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function conferirClienteDaNovaPasta(int $id, Request $request, ClienteDaNovaPasta $clienteDaNovaPasta): JsonResponse
    {
        /** @var User $user */
        $user   = $this->getUser();
        $tenant = $this->assertAccessNovaPasta($user);

        if (!$this->isCsrfTokenValid('ajax', (string) $request->headers->get('X-CSRF-Token', ''))) {
            return $this->json(['erro' => 'Token inválido. Recarregue a página e tente de novo.'], Response::HTTP_FORBIDDEN);
        }

        try {
            $cliente = $clienteDaNovaPasta->doEscritorio($id, $user, $tenant);

            return $this->json(['confere' => $clienteDaNovaPasta->conferir($cliente, (string) $request->request->get('digitos', ''))]);
        } catch (ClienteForaDoAlcanceException $e) {
            return $this->json(['erro' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        }
    }

    #[Route('/expediente/painel/acervo-geral', name: 'expediente_acervo_geral')]
    public function acervoGeral(Request $request): Response
    {
        /** @var User $user */
        $user = $this->getUser();
        $tenant = $this->assertAccess($user);

        if (!$request->isXmlHttpRequest()) {
            return $this->redirectToRoute('expediente_index');
        }

        $filters             = $this->filtrosDaRequest($request);
        [$ordenar, $direcao] = $this->ordenacaoDaRequest($request);

        $page = max(1, $request->query->getInt('page', 1));

        $totalItems = $this->pastaRepository->countByFilters($filters, $tenant, $user);
        $porPagina  = $this->porPaginaDaRequest($request);
        $totalPages = max(1, (int) ceil($totalItems / $porPagina));
        $page       = min($page, $totalPages);
        $pastas     = $this->pastaRepository->findByFilters($filters, $tenant, $page, $porPagina, $ordenar, $direcao, $user, $user);

        return $this->render('expediente/_acervo_geral.html.twig', [
            'pastas'       => $pastas,
            'filters'      => $filters,
            'ordenar'      => $ordenar,
            'direcao'      => $direcao,
            'responsaveis' => $this->userRepository->findColaboradoresAtivosPorTenant($tenant),
            'fotosResponsaveis' => $this->userRepository->findFotoPorColaboradores($tenant),
            'formAction'   => $this->generateUrl('expediente_acervo_geral'),
            'pagination'   => [
                'current_page' => $page,
                'per_page'     => $porPagina,
                'total_items'  => $totalItems,
                'total_pages'  => $totalPages,
            ],
        ] + $this->extrasDaLista($pastas, $user, $tenant));
    }

    /**
     * Extrai os filtros da listagem de pastas a partir da query string.
     *
     * @return array<string, string>
     */
    private function filtrosDaRequest(Request $request): array
    {
        return [
            'busca'       => trim((string) $request->query->get('busca', '')),
            'status'      => $request->query->get('status', ''),
            'responsavel' => $request->query->get('responsavel', ''),
            'prioridade'  => $request->query->get('prioridade', ''),
            'data_de'     => $request->query->get('data_de', ''),
            'data_ate'    => $request->query->get('data_ate', ''),
            'criado_por'  => $request->query->get('criado_por', ''),
            // "Concluídas no período" (destino da coluna Pastas concluídas do Dashboard): só o valor 1 liga.
            'concluida'   => $request->query->get('concluida', '') === '1' ? '1' : '',
            'expediente'  => in_array($request->query->get('expediente', ''), PastaRepository::FILTROS_EXPEDIENTE, true)
                ? (string) $request->query->get('expediente')
                : '',
        ];
    }

    private function porPaginaDaRequest(Request $request): int
    {
        $n = $request->query->getInt('por_pagina', self::PER_PAGE);

        return in_array($n, self::POR_PAGINA, true) ? $n : self::PER_PAGE;
    }

    /**
     * O que a Lista do desenho 1.1 mostra além da pasta (E12): réus, selo "Nx", destaques do usuário, quem
     * é administrador (trancar) e o token das ações. Uma consulta por item, para a página inteira.
     *
     * @param Pasta[] $pastas
     * @return array<string, mixed>
     */
    private function extrasDaLista(array $pastas, User $user, Tenant $tenant): array
    {
        // Antes de qualquer leitura das linhas: clientes, marcadores, metas e o nome da pasta (identificador)
        // da página inteira em poucas consultas, em vez de três ou quatro por pasta.
        $this->pastaRepository->carregarColecoesDaLista($pastas, $tenant);
        $this->identificadorDaPasta->primeParaPastas($pastas);

        $ids      = array_map(static fn (Pasta $p): int => (int) $p->getId(), $pastas);
        $clientes = array_values(array_unique(array_filter(array_map(
            static fn (Pasta $p): ?int => $p->getClientePrincipal()?->getId(),
            $pastas,
        ))));

        return [
            'reusPorPasta'      => $this->pastaRepository->reusPorPasta($ids, $tenant),
            'pastasPorCliente'  => $this->pastaRepository->totalDePastasPorClientePrincipal($clientes, $tenant),
            'destaques'         => $this->destaqueRepository->coresDoUsuario($user, $tenant),
            'souAdministrador'  => $this->acessoAPasta->podeConfigurar($user, $tenant),
            'cadeados'          => $this->cadeadosDaPagina($pastas, $user, $tenant),
            'pastasEditaveis'   => $this->pastasEditaveis->para($pastas, $user, $tenant),
            'csrfLista'         => $this->csrfTokenManager->getToken(self::CSRF_LISTA)->getValue(),
            'colunasSalvas'     => $this->obterColunasUseCase->executar($tenant, $user),
        ] + $this->compartilhamentosDaPagina($pastas, $user, $tenant);
    }

    /**
     * Compartilhar pasta com a equipe na linha (spec acesso-restrito-e-compartilhar §3.2, L1 e L6): a contagem de
     * colaboradores por pasta (o ícone), se a pessoa pode compartilhar da Lista (o restrito não) e, para o
     * restrito, as pastas da página que foram compartilhadas com ele ("Deixar de colaborar"). Uma consulta cada.
     *
     * @param Pasta[] $pastas
     * @return array{compartilhamentos: array<int, int>, podeCompartilharNaLista: bool, compartilhadasComigo: list<int>}
     */
    private function compartilhamentosDaPagina(array $pastas, User $user, Tenant $tenant): array
    {
        $restrito = $this->escopoDePastas->ehRestritoNoEscritorio($user, $tenant);
        $ids      = array_map(static fn (Pasta $p): int => (int) $p->getId(), $pastas);
        $hoje     = $this->relogio->now();

        return [
            'compartilhamentos'       => $restrito ? [] : $this->compartilhamentos->contagemPorPasta($tenant, $ids, $hoje),
            'podeCompartilharNaLista' => !$restrito,
            'compartilhadasComigo'    => $restrito ? array_values(array_intersect($ids, $this->compartilhamentos->idsDasPastasCompartilhadasCom($user, $tenant, $hoje))) : [],
        ];
    }

    /**
     * O cadeado de cada pasta da página, para a linha (spec pasta-cadeado D1 e §6): `[pastaId => ['nivel' =>
     * 'oculto'|'visualizar'|'editar', 'por' => nome, 'em' => data]]`. Só entra pasta com cadeado; uma
     * consulta para a página inteira.
     *
     * @param Pasta[] $pastas
     * @return array<int, array{nivel: string, por: ?string, em: string}>
     */
    private function cadeadosDaPagina(array $pastas, User $user, Tenant $tenant): array
    {
        $niveis   = $this->acessoAPasta->niveisEmLote($user, $pastas);
        $cadeados = [];
        foreach ($pastas as $pasta) {
            $cadeado = $this->acessoAPasta->cadeadoDe($pasta);
            if ($cadeado !== null) {
                $cadeados[(int) $pasta->getId()] = [
                    'nivel' => ($niveis[(int) $pasta->getId()] ?? NivelDeAcesso::Oculto)->value,
                    'por'   => $cadeado->getCriadoPor()?->getFullName(),
                    'em'    => $cadeado->getCriadoEm()->format('d/m/Y'),
                ];
            }
        }

        return $cadeados;
    }

    /**
     * Coluna e direção de ordenação vindas do cabeçalho da tabela. A coluna passa por
     * uma allowlist (nomes que o repositório sabe ordenar); direção só asc/desc.
     *
     * @return array{0: string, 1: string}
     */
    private function ordenacaoDaRequest(Request $request): array
    {
        $colunas = ['nup', 'cliente', 'reu', 'acao', 'prioridade', 'responsavel', 'marcadores', 'situacao'];
        $ordenar = (string) $request->query->get('ordenar', '');
        $ordenar = in_array($ordenar, $colunas, true) ? $ordenar : '';
        $direcao = strtolower((string) $request->query->get('direcao', 'desc')) === 'asc' ? 'asc' : 'desc';

        return [$ordenar, $direcao];
    }

    /** Quem consulta as contagens do trilho (cadeado, D1: a pasta oculta não conta nos marcadores nem nos painéis). */
    private function quemConsulta(): ?User
    {
        $user = $this->getUser();

        return $user instanceof User ? $user : null;
    }

    /** A Nova Pasta também abre nas Minhas Demandas (módulo `pastas`): quem tem `expediente` ou `pastas` entra. */
    private function assertAccessNovaPasta(User $user): Tenant
    {
        $tenant = $this->tenantContext->getCurrentTenant();
        if ($tenant === null || !($this->permissionChecker->canAccessModule($user, $tenant, 'expediente') || $this->permissionChecker->canAccessModule($user, $tenant, 'pastas'))) {
            throw $this->createAccessDeniedException('Sem acesso à Nova Pasta.');
        }

        return $tenant;
    }

    private function assertAccess(User $user): Tenant
    {
        $tenant = $this->tenantContext->getCurrentTenant();
        if ($tenant === null || !$this->permissionChecker->canAccessModule($user, $tenant, 'expediente')) {
            throw $this->createAccessDeniedException('Sem acesso ao módulo Expediente.');
        }

        return $tenant;
    }
}
