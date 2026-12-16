<?php

declare(strict_types=1);

namespace App\Expediente\Controller;

use App\Cliente\Exception\CadastroInvalidoException;
use App\Cliente\Exception\DocumentoJaCadastradoException;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Expediente\DTO\ClienteResolvidoDaNovaPasta;
use App\Expediente\Exception\DocumentoDaNovaPastaRecusadoException;
use App\Expediente\Service\ConferenciaDoLote;
use App\Expediente\Service\DocumentoDaNovaPasta;
use App\Expediente\Service\PastaDaTentativaAnterior;
use App\Inteligencia\Exception\AgrupamentoDoLoteFalhouException;
use App\Inteligencia\Exception\CaminhosDoLoteInvalidosException;
use App\Inteligencia\Enum\Disponibilidade;
use App\Inteligencia\Exception\InteligenciaIndisponivelException;
use App\Inteligencia\UseCase\SugerirAgrupamentoDoLoteUseCase;
use App\Pasta\DTO\CriarPastaDTO;
use App\Pasta\Entity\Pasta;
use App\Pasta\UseCase\CriarPastaUseCase;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use App\Shared\Service\DigitoVerificador;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use App\Sync\Exception\ImportacaoDoDriveRecusadaException;
use App\Sync\Exception\TenantSemDriveException;
use App\Sync\UseCase\LigarPastaImportadaDoDriveUseCase;
use App\Sync\Service\SincronizacaoPastaDispatcher;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * "Importar pastas em lote" do Expediente (desenho 03 de 30/10, spec importar-pastas-em-lote.md).
 *
 * O navegador orquestra o lote: para cada subpasta escolhida chama esta rota, que cria UMA pasta pelo
 * mesmo `CriarPastaUseCase` do modal Nova Pasta, e depois sobe os arquivos um a um pela rota de upload
 * da aba Documentos (`pasta_peticionar_upload`). Assim cada pedido cabe no limite de upload do PHP e
 * as travas do upload (tipo, tamanho, cota do plano) valem sem cópia (D1).
 *
 * Etapa 2: "Sugerir agrupamento com IA" manda só os caminhos dos arquivos e devolve a sugestão de casos. A IA nunca
 * grava: quem cria as pastas continua sendo o Importar, pela rota de sempre.
 */
final class ImportarLoteController extends AbstractController
{
    public const CSRF = 'expediente_importar_lote';

    public function __construct(
        private readonly CriarPastaUseCase $criarPastaUseCase,
        private readonly SincronizacaoPastaDispatcher $syncDispatcher,
        private readonly PermissionChecker $permissionChecker,
        private readonly TenantContext $tenantContext,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly SugerirAgrupamentoDoLoteUseCase $sugerirAgrupamento,
        private readonly LigarPastaImportadaDoDriveUseCase $ligarAoDrive,
        private readonly DocumentoDaNovaPasta $documentoDaNovaPasta,
        private readonly ConferenciaDoLote $conferenciaDoLote,
        private readonly PastaDaTentativaAnterior $tentativaAnterior,
    ) {
    }

    #[Route('/expediente/importar-lote/pasta', name: 'expediente_importar_lote_pasta', methods: ['POST'])]
    public function criarPasta(Request $request): JsonResponse
    {
        /** @var User $user */
        $user   = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();

        $nomeCliente = trim((string) $request->request->get('nome_cliente', ''));
        $recusa      = $this->recusa($request, $user, $tenant, $nomeCliente);
        // `$tenant === null` já vem recusado; o teste repetido só estreita o tipo para o UseCase.
        if ($recusa !== null || $tenant === null) {
            return $recusa ?? $this->erro('Você não tem permissão para acessar o módulo de pastas.', Response::HTTP_FORBIDDEN);
        }

        $driveFolderId = trim((string) $request->request->get('drive_folder_id', ''));
        $recusaDoDrive = $this->recusaDaPastaDoDrive($tenant, $driveFolderId);
        if ($recusaDoDrive !== null) {
            return $recusaDoDrive;
        }

        [$cliente, $aviso] = $this->clienteEAvisoDoLote($request, $nomeCliente, $user, $tenant);

        // Sem o aviso de pasta duplicada do modal Nova Pasta: o desenho do lote não tem a etapa e
        // cliente repetido é caso real (D3). O número é sempre o do servidor (D5).
        $dto        = $this->dtoDoLote($request, $cliente, $aviso === null);
        $recuperada = $this->pastaDaTentativaAnterior($request, $dto, $user, $tenant);
        $resultado  = $recuperada ?? $this->criarOuRecusar($dto, $user, $tenant);
        if ($resultado instanceof JsonResponse) {
            return $resultado;
        }

        // Ligada antes do despacho: o envio automático usa a pasta de origem em vez de criar outra.
        if ($driveFolderId !== '' && $resultado->getDriveFolderId() === null) {
            $this->ligarAoDrive->ligar($resultado, $driveFolderId);
        }
        $this->syncDispatcher->despachar($resultado, $user, $tenant);

        return $this->criada($resultado, $user, $tenant, $cliente, $aviso, $recuperada !== null);
    }

    /**
     * Nova tentativa da linha (`tentou_ha`: há quantos segundos foi a primeira) que ficou sem resposta certa do servidor:
     * a pasta que aquela tentativa pode ter criado, ou nulo para criar. Sem `tentou_ha`, é a primeira tentativa.
     */
    private function pastaDaTentativaAnterior(Request $request, CriarPastaDTO $dto, User $user, Tenant $tenant): ?Pasta
    {
        $tentouHa = trim((string) $request->request->get('tentou_ha', ''));
        if (!ctype_digit($tentouHa)) {
            return null;
        }
        $confirmadas = array_map('intval', explode(',', (string) $request->request->get('confirmadas', '')));

        return $this->tentativaAnterior->procurar($dto, (string) $request->request->get('nome_tentado', ''), (int) $tentouHa, $confirmadas, $user, $tenant);
    }

    /**
     * O cliente da pasta e o aviso da linha. Documento de cliente que a pessoa não vê: a pasta nasce sem cliente (nem por
     * nome) e a linha avisa.
     *
     * @return array{0: ClienteResolvidoDaNovaPasta, 1: ?string}
     */
    private function clienteEAvisoDoLote(Request $request, string $nomeCliente, User $user, Tenant $tenant): array
    {
        try {
            return [$this->clienteDoLote($request, $nomeCliente, $user, $tenant), null];
        } catch (DocumentoDaNovaPastaRecusadoException $e) {
            return [new ClienteResolvidoDaNovaPasta(nomeCliente: $nomeCliente), $e->getMessage()];
        }
    }

    /**
     * O cliente da pasta: `documento` (lido do nome da pasta no navegador, nunca confiado) liga o cadastro que a pessoa vê,
     * cria o que não existe, e o inválido é ignorado. Sem documento: só o nome, como sempre.
     *
     * @throws DocumentoDaNovaPastaRecusadoException documento de cliente que a pessoa não vê
     */
    private function clienteDoLote(Request $request, string $nomeCliente, User $user, Tenant $tenant): ClienteResolvidoDaNovaPasta
    {
        $documento = trim((string) $request->request->get('documento', ''));
        if (DigitoVerificador::digitos($documento) === '') {
            return new ClienteResolvidoDaNovaPasta(nomeCliente: $nomeCliente);
        }

        return $this->documentoDaNovaPasta->resolverNoLote($documento, $nomeCliente, $user, $tenant);
    }

    private function dtoDoLote(Request $request, ClienteResolvidoDaNovaPasta $cliente, bool $ligarPeloNome): CriarPastaDTO
    {
        // O complemento do nome da pasta (ex.: "(trabalhista)") vira a ação da pasta. A coluna tem 255.
        $acao = mb_substr(trim((string) $request->request->get('complemento', '')), 0, 255);

        return new CriarPastaDTO(
            nomeCliente: $cliente->nomeCliente,
            nomeAcao: $acao === '' ? null : $acao,
            vincularAoCadastroDoMesmoNome: $ligarPeloNome && $cliente->clienteId === null && $cliente->documentoNovo === null,
            clienteId: $cliente->clienteId,
            documentoNovo: $cliente->documentoNovo,
            // Lidos do nome da pasta no navegador: o UseCase revalida o processo (CNJ) e o inválido não grava.
            codigoOrigem: trim((string) $request->request->get('codigo_origem', '')) ?: null,
            processoOrigem: trim((string) $request->request->get('processo', '')) ?: null,
        );
    }

    /**
     * Cria a pasta ou devolve a recusa da linha: 422 (nome do cliente novo inválido) e 409 (outra pessoa cadastrou o mesmo
     * documento no mesmo instante: o índice único recusa e nenhuma pasta nasce; o lote segue nas outras linhas).
     */
    private function criarOuRecusar(CriarPastaDTO $dto, User $user, Tenant $tenant): Pasta|JsonResponse
    {
        try {
            return $this->criarPastaUseCase->executar($dto, $user, $tenant);
        } catch (CadastroInvalidoException $e) {
            return $this->erro($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (DocumentoJaCadastradoException | UniqueConstraintViolationException $e) {
            if ($dto->documentoNovo === null || ($e instanceof UniqueConstraintViolationException && !str_contains($e->getMessage(), 'uniq_cliente_tenant_documento'))) {
                throw $e;
            }
            $mensagem = 'Este documento acabou de ser cadastrado por outra pessoa. Busque o cliente pelo nome.';

            return new JsonResponse(['status' => 'erro', 'erro' => $mensagem, 'mensagem' => $mensagem], Response::HTTP_CONFLICT);
        }
    }

    /**
     * Corpo JSON `{"_token": "...", "caminhos": ["Clientes/MARIA/rg.pdf", ...]}`. Ordem: módulo Pastas, CSRF, UseCase
     * (que confere a disponibilidade da IA, inclusive a cota, antes de ler os caminhos).
     */
    #[Route('/expediente/importar-lote/sugerir', name: 'expediente_importar_lote_sugerir', methods: ['POST'])]
    public function sugerir(Request $request): JsonResponse
    {
        /** @var User $user */
        $user   = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();

        if ($tenant === null || !$this->permissionChecker->canAccessModule($user, $tenant, 'pastas')) {
            return $this->erro('Você não tem permissão para acessar o módulo de pastas.', Response::HTTP_FORBIDDEN);
        }

        try {
            $corpo = $request->toArray();
        } catch (JsonException) {
            $corpo = [];
        }
        $token = $corpo['_token'] ?? '';
        if (!is_string($token) || !$this->isCsrfTokenValid(self::CSRF, $token)) {
            return $this->erro('Sessão expirada. Recarregue a página e tente de novo.', Response::HTTP_FORBIDDEN);
        }

        $caminhos = $corpo['caminhos'] ?? [];
        try {
            $sugestao = $this->sugerirAgrupamento->executar($user, $tenant, is_array($caminhos) ? array_values($caminhos) : []);
        } catch (InteligenciaIndisponivelException $e) {
            return $this->iaIndisponivel($e);
        } catch (CaminhosDoLoteInvalidosException $e) {
            return $this->erro($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (AgrupamentoDoLoteFalhouException) {
            return $this->erro(AgrupamentoDoLoteFalhouException::MENSAGEM, Response::HTTP_BAD_GATEWAY);
        }

        return new JsonResponse($sugestao->paraJson());
    }

    /**
     * Os avisos de cada linha antes de importar (docs/specs/importar-lote-avisos-cliente-e-origem.md): corpo JSON
     * `{"_token": "...", "linhas": [{"nome", "documento", "codigo_origem"}]}`, resposta `{"linhas": [{"cliente", "origem"}]}`
     * na mesma ordem. Só informa e só conta pasta que a pessoa vê. Mesma porta do lote: módulo Pastas e CSRF.
     */
    #[Route('/expediente/importar-lote/conferir', name: 'expediente_importar_lote_conferir', methods: ['POST'])]
    public function conferir(Request $request): JsonResponse
    {
        /** @var User $user */
        $user   = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();

        if ($tenant === null || !$this->permissionChecker->canAccessModule($user, $tenant, 'pastas')) {
            return $this->erro('Você não tem permissão para acessar o módulo de pastas.', Response::HTTP_FORBIDDEN);
        }
        try {
            $corpo = $request->toArray();
        } catch (JsonException) {
            $corpo = [];
        }
        $token = $corpo['_token'] ?? '';
        if (!is_string($token) || !$this->isCsrfTokenValid(self::CSRF, $token)) {
            return $this->erro('Sessão expirada. Recarregue a página e tente de novo.', Response::HTTP_FORBIDDEN);
        }
        $linhas = $this->linhasDaConferencia($corpo['linhas'] ?? []);
        if ($linhas === null) {
            return $this->erro(sprintf('Confira no máximo %d pastas de uma vez.', ConferenciaDoLote::LIMITE_DE_LINHAS), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse(['linhas' => $this->conferenciaDoLote->conferir($linhas, $user, $tenant)]);
    }

    /**
     * As linhas do corpo, só com texto (o que não é texto vira vazio, cortado ao tamanho das colunas). Null acima do limite.
     *
     * @return ?list<array{nome: string, documento: string, codigo: string}>
     */
    private function linhasDaConferencia(mixed $linhas): ?array
    {
        if (!is_array($linhas)) {
            return [];
        }
        if (\count($linhas) > ConferenciaDoLote::LIMITE_DE_LINHAS) {
            return null;
        }
        $texto = static fn (mixed $l, string $campo, int $max): string => is_array($l) && is_string($l[$campo] ?? null) ? mb_substr(trim($l[$campo]), 0, $max) : '';

        return array_values(array_map(static fn (mixed $l): array => [
            'nome' => $texto($l, 'nome', 255),
            'documento' => $texto($l, 'documento', 30),
            'codigo' => $texto($l, 'codigo_origem', 30),
        ], $linhas));
    }

    /**
     * "Importar do Google Drive": a pasta de origem precisa estar dentro da pasta do escritório. A conferência vem
     * antes de criar, para não sobrar pasta sem arquivo. Null quando pode seguir (ou não veio pasta do Drive).
     */
    private function recusaDaPastaDoDrive(Tenant $tenant, string $driveFolderId): ?JsonResponse
    {
        if ($driveFolderId === '') {
            return null;
        }
        try {
            $this->ligarAoDrive->conferir($tenant, $driveFolderId);
        } catch (ImportacaoDoDriveRecusadaException $e) {
            return $this->erro($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (TenantSemDriveException) {
            return $this->erro(ImportarDoDriveController::SEM_DRIVE, Response::HTTP_CONFLICT);
        }

        return null;
    }

    /** Por que o pedido não cria pasta, ou null quando pode criar. */
    private function recusa(Request $request, User $user, ?Tenant $tenant, string $nomeCliente): ?JsonResponse
    {
        // Mesma porta do `pasta_new`: o módulo Pastas (D2).
        if ($tenant === null || !$this->permissionChecker->canAccessModule($user, $tenant, 'pastas')) {
            return $this->erro('Você não tem permissão para acessar o módulo de pastas.', Response::HTTP_FORBIDDEN);
        }
        if (!$this->isCsrfTokenValid(self::CSRF, (string) $request->request->get('_token'))) {
            return $this->erro('Sessão expirada. Recarregue a página e tente de novo.', Response::HTTP_FORBIDDEN);
        }
        if ($nomeCliente === '') {
            return $this->erro('Todas as pastas marcadas precisam de um nome de cliente.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        // A coluna `nome_cliente` tem 255; nome de subpasta maior viraria erro de banco.
        if (mb_strlen($nomeCliente) > 255) {
            return $this->erro('O nome do cliente passa de 255 caracteres.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return null;
    }

    private function criada(Pasta $pasta, User $user, Tenant $tenant, ClienteResolvidoDaNovaPasta $cliente, ?string $aviso, bool $recuperada): JsonResponse
    {
        $id = (int) $pasta->getId();
        // O token de upload só vai para quem pode anexar na pasta criada (D2); sem ele a pasta
        // existe e a linha avisa que os arquivos não foram anexados.
        $podeAnexar = $this->permissionChecker->canAccessResource($user, $tenant, 'pasta', $id, 'edit');

        return new JsonResponse([
            'status'      => 'ok',
            'id'          => $id,
            'nup'         => $pasta->getNup(),
            'cliente'     => mb_strtoupper((string) $pasta->getNomeCliente()),
            'uploadUrl'   => $podeAnexar ? $this->generateUrl('pasta_peticionar_upload', ['id' => $id]) : null,
            'uploadToken' => $podeAnexar ? $this->csrfTokenManager->getToken('peticionar_upload_' . $id)->getValue() : null,
            // "Importar do Google Drive": o mesmo upload, com o arquivo baixado do Drive pelo servidor (mesmo token).
            'uploadDriveUrl' => $podeAnexar ? $this->generateUrl('pasta_peticionar_upload_drive', ['id' => $id]) : null,
            // As pastas do computador viram subpastas dos Documentos pela mesma rota do explorador
            // (`PastaSecaoController::criar`, que reconfere escritório, permissão e o teto de 10 níveis).
            'secaoUrl'    => $podeAnexar ? $this->generateUrl('pasta_secao_criar', ['id' => $id]) : null,
            'secaoToken'  => $podeAnexar ? $this->csrfTokenManager->getToken('pasta_secao_criar_' . $id)->getValue() : null,
            // Cadastro que já existia e foi ligado pelo documento / cadastro criado agora pelo documento / aviso da linha.
            // A recuperada não conta como ligada: o cadastro pode ter nascido com ela, na tentativa anterior.
            'ligada'      => $cliente->vinculado && !$recuperada,
            'clienteNovo' => $cliente->documentoNovo !== null,
            'aviso'       => $aviso,
            'recuperada'  => $recuperada,
        ]);
    }

    private function iaIndisponivel(InteligenciaIndisponivelException $e): JsonResponse
    {
        if ($e->motivo === Disponibilidade::SaldoDaPessoaEsgotado) {
            // O motivo faz a tela abrir a janela "Sua I.A. gratuita acabou" (spec ia-liberada-por-indicacao, seção 6).
            return new JsonResponse(
                ['status' => 'erro', 'mensagem' => $e->motivo->mensagem(), 'motivo' => $e->motivo->codigoDaRecusa()],
                Response::HTTP_CONFLICT,
            );
        }

        return $this->erro($e->motivo->mensagem(), Response::HTTP_CONFLICT);
    }

    private function erro(string $mensagem, int $status): JsonResponse
    {
        return new JsonResponse(['status' => 'erro', 'mensagem' => $mensagem], $status);
    }
}
