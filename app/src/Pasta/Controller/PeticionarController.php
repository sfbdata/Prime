<?php

declare(strict_types=1);

namespace App\Pasta\Controller;

use App\Cliente\Entity\Cliente;
use App\Entity\Auth\User;
use App\Integracao\Service\PerguntasDeEnvioAoFinblue;
use App\Pasta\Entity\AbaDaPasta;
use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\PastaDocumento;
use App\Pasta\Entity\PastaSecao;
use App\Pasta\Exception\TituloDePecaLongoDemaisException;
use App\Pasta\DTO\ExploradorDeDocumentosOutput;
use App\Pasta\DTO\UploadImagemEditorInput;
use App\Pasta\Repository\PastaSecaoRepository;
use App\Pasta\Service\PastaPeloNumero;
use App\Pasta\Service\VisibilidadeDasAbasDaPasta;
use App\Pasta\Service\VisibilidadeDoArquivoDoDrive;
use App\Pasta\DTO\DocumentoDuplicadoOutput;
use App\Pasta\UseCase\DefinirDestinoDaPecaUseCase;
use App\Pasta\UseCase\EditarPecaTextoUseCase;
use App\Pasta\UseCase\GerarPreviaDeDocumentoOfficeUseCase;
use App\Pasta\UseCase\ExportarPecaTextoUseCase;
use App\Pasta\UseCase\ListarDuplicadosDoDocumentoUseCase;
use App\Pasta\UseCase\SalvarPecaTextoUseCase;
use App\Pasta\UseCase\UploadImagemEditorUseCase;
use App\Pasta\UseCase\UploadPecaUseCase;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use App\Shared\Armazenamento\Exception\ArquivoNaoEncontrado;
use App\Shared\Armazenamento\Exception\ChaveDeArquivoInvalida;
use App\Entity\Tenant\Tenant;
use App\Expediente\Controller\ImportarDoDriveController;
use App\Sync\Exception\DownloadDoDriveFalhouException;
use App\Sync\Exception\ImportacaoDoDriveRecusadaException;
use App\Sync\Exception\TenantSemDriveException;
use App\Sync\Exception\TokenDoDriveRecusadoException;
use App\Sync\Service\GoogleDriveClientFactoryInterface;
use App\Sync\Service\LoteDoDrive;
use App\Sync\Service\SincronizacaoPastaDispatcher;
use App\Sync\UseCase\LigarPastaImportadaDoDriveUseCase;
use App\Shared\Armazenamento\AreaTemporariaPrivada;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

#[Route('/pasta')]
final class PeticionarController extends AbstractController
{
    public function __construct(
        private readonly PermissionChecker $permissionChecker,
        private readonly TenantContext $tenantContext,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly UploadPecaUseCase $uploadPecaUseCase,
        private readonly SalvarPecaTextoUseCase $salvarPecaTextoUseCase,
        private readonly EditarPecaTextoUseCase $editarPecaTextoUseCase,
        private readonly GerarPreviaDeDocumentoOfficeUseCase $gerarPreviaOffice,
        private readonly DefinirDestinoDaPecaUseCase $definirDestinoDaPecaUseCase,
        private readonly ExportarPecaTextoUseCase $exportarPecaTextoUseCase,
        private readonly UploadImagemEditorUseCase $uploadImagemEditorUseCase,
        private readonly ListarDuplicadosDoDocumentoUseCase $listarDuplicadosDoDocumentoUseCase,
        private readonly PastaSecaoRepository $pastaSecaoRepository,
        private readonly SincronizacaoPastaDispatcher $syncDispatcher,
        private readonly LoggerInterface $logger,
        private readonly VisibilidadeDasAbasDaPasta $visibilidadeDasAbas,
        private readonly GoogleDriveClientFactoryInterface $drives,
        private readonly LoteDoDrive $loteDoDrive,
        private readonly VisibilidadeDoArquivoDoDrive $visibilidadeDoDrive,
        private readonly LigarPastaImportadaDoDriveUseCase $ligarAoDrive,
        private readonly PerguntasDeEnvioAoFinblue $perguntasDoFinblue,
    ) {}

    #[Route('/{id}/peticionar', name: 'pasta_peticionar', methods: ['GET'])]
    // Endereço pelo número da pasta (pedido M2): ver NumeroDaPastaNoEnderecoListener.
    #[Route('/numero/{numero}/peticionar', name: 'pasta_peticionar_por_numero', requirements: ['numero' => PastaPeloNumero::REQUISITO_DO_NUMERO], methods: ['GET'], priority: 10)]
    public function show(Pasta $pasta, PastaPeloNumero $pastaPeloNumero): Response
    {
        /** @var User $currentUser */
        $currentUser = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();

        if (!$this->permissionChecker->canAccessResource($currentUser, $tenant, 'pasta', (int) $pasta->getId(), 'view')) {
            throw $this->createAccessDeniedException();
        }

        // Contrato de honorários some com o Financeiro oculto (regra única do ocultar aba).
        $documentos = VisibilidadeDasAbasDaPasta::documentosVisiveis($pasta->getDocumentos()->toArray(), array_map(static fn (AbaDaPasta $a): string => $a->value, $this->visibilidadeDasAbas->abasOcultasPara($pasta, $currentUser)));
        usort(
            $documentos,
            static fn (PastaDocumento $a, PastaDocumento $b) => [$a->getOrdem(), $a->getId()] <=> [$b->getOrdem(), $b->getId()],
        );

        // Mesma fonte de verdade da aba Financeiro. Antes aqui era `getClientes()->first()`, a
        // ordem arbitrária do banco: duas telas respondiam diferente à pergunta "qual é o cliente
        // desta pasta". Agora as duas seguem a marcação do dono.
        $clientePrincipal = $pasta->getClientePrincipal();
        $nomeCliente      = ($clientePrincipal instanceof Cliente) ? $clientePrincipal->getNomeExibicao() : null;

        $secoes         = $tenant !== null ? $this->pastaSecaoRepository->findByPasta($pasta, $tenant) : [];
        $caminhosSecoes = $this->montarCaminhosLegiveis($secoes);
        $secoes         = $this->ordenarPorCaminho($secoes, $caminhosSecoes);

        return $this->render('pasta/peticionar.html.twig', [
            'pasta'           => $pasta,
            'numeroNoEndereco' => $tenant !== null ? $pastaPeloNumero->enderecoPeloNumero($pasta, $tenant) : null,
            'documentos'      => $documentos,
            'nomeCliente'     => $nomeCliente,
            'secoes'          => $secoes,
            'caminhosSecoes'  => $caminhosSecoes,
            'categoriaLabels' => [
                PastaDocumento::CATEGORIA_PECA                    => 'Peça',
                PastaDocumento::CATEGORIA_PROCURACAO              => 'Procuração',
                PastaDocumento::CATEGORIA_IDENTIFICACAO           => 'Identificação',
                PastaDocumento::CATEGORIA_COMPROVANTE_RESIDENCIA  => 'Comp. Residência',
                PastaDocumento::CATEGORIA_GRATUIDADE_JUSTICA      => 'Gratuidade',
                PastaDocumento::CATEGORIA_DEMAIS                  => 'Demais',
                PastaDocumento::CATEGORIA_CONTRATO                => 'Contrato',
            ],
        ]);
    }

    /**
     * Caminho legível de cada seção, com os ancestrais ("Financeiro › 2026 › Notas") — sem isto os
     * selects de "Peticionar" listam a árvore achatada, e duas pastas de mesmo nome em galhos
     * diferentes ficam indistinguíveis. Só lê `getNome()`/`getPai()`, já carregados em memória por
     * findByPasta() (todas as seções da pasta numa query só) — não dispara SQL extra.
     *
     * @param PastaSecao[] $secoes
     * @return array<int, string>
     */
    private function montarCaminhosLegiveis(array $secoes): array
    {
        $caminhos = [];

        foreach ($secoes as $secao) {
            $partes = [];
            $atual  = $secao;
            $voltas = 0;
            while ($atual !== null && $voltas < PastaSecao::LIMITE_SEGURANCA) {
                array_unshift($partes, $atual->getNome());
                $atual = $atual->getPai();
                ++$voltas;
            }

            $caminhos[$secao->getId()] = implode(' › ', $partes);
        }

        return $caminhos;
    }

    /**
     * findByPasta() ordena por `ordem ASC`, mas essa coluna virou RELATIVA às irmãs nesta frente
     * (ver PastaSecaoRepository::proximaOrdem) — comparável só DENTRO do mesmo grupo, não entre
     * níveis. O gerenciador de arquivos não sofre porque filtra por nível antes de exibir; aqui a
     * lista é achatada num único <select>, então a mãe pode sair espremida entre as próprias
     * filhas. Reordenando pelo caminho legível ("Financeiro" antes de "Financeiro › 2026"), toda
     * mãe fica antes das filhas e as irmãs ficam juntas — sem tocar findByPasta(), que o
     * gerenciador, o sync e o comando de acervo continuam usando como está.
     *
     * @param PastaSecao[] $secoes
     * @param array<int, string> $caminhos
     * @return PastaSecao[]
     */
    private function ordenarPorCaminho(array $secoes, array $caminhos): array
    {
        // Mesmo padrão do MontarAtividadeEquipeUseCase: o container roda com LC_COLLATE=C, onde
        // acento e caixa saem fora da ordem esperada em português.
        $collator = new \Collator('pt_BR');

        usort(
            $secoes,
            static fn (PastaSecao $a, PastaSecao $b): int => (int) $collator->compare(
                $caminhos[$a->getId()] ?? '',
                $caminhos[$b->getId()] ?? '',
            ),
        );

        return $secoes;
    }

    #[Route('/{id}/peticionar/upload', name: 'pasta_peticionar_upload', methods: ['POST'])]
    public function upload(Pasta $pasta, Request $request): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();

        $recusa = $this->recusaDoUpload($pasta, $request, $currentUser, $tenant);
        if ($recusa !== null) {
            return $recusa;
        }

        $arquivo = $request->files->get('arquivo');
        if ($arquivo === null) {
            return new JsonResponse(['success' => false, 'error' => 'Nenhum arquivo enviado.'], Response::HTTP_BAD_REQUEST);
        }

        return $this->anexar($pasta, $request, $arquivo, $currentUser, $tenant);
    }

    /**
     * "Importar do Google Drive" (spec importar-do-drive.md): o mesmo upload, com o arquivo vindo do Drive do
     * escritório (`drive_file_id`) em vez do navegador. Permissão, CSRF, seção, limites, duplicado e cota são os
     * do upload comum; a porta a mais é o módulo Pastas, a mesma do lote que cria as pastas.
     */
    #[Route('/{id}/peticionar/upload-drive', name: 'pasta_peticionar_upload_drive', methods: ['POST'])]
    public function uploadDoDrive(Pasta $pasta, Request $request): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();

        $recusa = $this->recusaDoUpload($pasta, $request, $currentUser, $tenant);
        if ($recusa !== null) {
            return $recusa;
        }
        if ($tenant === null || !$this->permissionChecker->canAccessModule($currentUser, $tenant, 'pastas')) {
            return new JsonResponse(['success' => false, 'error' => 'Sem permissão.'], Response::HTTP_FORBIDDEN);
        }

        $driveFileId = trim((string) $request->request->get('drive_file_id', ''));
        if ($driveFileId === '') {
            return new JsonResponse(['success' => false, 'error' => 'Nenhum arquivo enviado.'], Response::HTTP_BAD_REQUEST);
        }

        $area = AreaTemporariaPrivada::criar('importardodrive');
        try {
            $temporario = $area->gravar('');
            try {
                $nome = $this->loteDoDrive->baixar($this->drives->paraTenant($tenant), $driveFileId, $temporario, $this->visibilidadeDoDrive->paraPessoa($tenant, $currentUser));
            } catch (ImportacaoDoDriveRecusadaException $e) {
                return new JsonResponse(['success' => false, 'error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
            } catch (TenantSemDriveException) {
                return new JsonResponse(['success' => false, 'error' => ImportarDoDriveController::SEM_DRIVE], Response::HTTP_CONFLICT);
            } catch (TokenDoDriveRecusadoException|DownloadDoDriveFalhouException|\Google\Service\Exception) {
                return new JsonResponse(['success' => false, 'error' => ImportarDoDriveController::FALHA_NO_DRIVE], Response::HTTP_BAD_GATEWAY);
            }

            return $this->anexar($pasta, $request, new UploadedFile($temporario, $nome, null, null, true), $currentUser, $tenant, $driveFileId);
        } finally {
            $area->liberar();
        }
    }

    /** Por que o pedido de upload não segue, ou null. Comum ao upload do navegador e ao do Drive. */
    private function recusaDoUpload(Pasta $pasta, Request $request, User $currentUser, ?Tenant $tenant): ?JsonResponse
    {
        if (!$this->permissionChecker->canAccessResource($currentUser, $tenant, 'pasta', (int) $pasta->getId(), 'edit')) {
            return new JsonResponse(['success' => false, 'error' => 'Sem permissão.'], Response::HTTP_FORBIDDEN);
        }

        if (!$this->isCsrfTokenValid('peticionar_upload_' . $pasta->getId(), (string) $request->request->get('_token'))) {
            return new JsonResponse(['success' => false, 'error' => 'Token inválido.'], Response::HTTP_FORBIDDEN);
        }

        return null;
    }

    /** Grava o arquivo na pasta e monta a resposta. Comum ao upload do navegador e ao do Drive. */
    private function anexar(Pasta $pasta, Request $request, UploadedFile $arquivo, User $currentUser, ?Tenant $tenant, ?string $driveFileId = null): JsonResponse
    {
        $categoriaRaw     = strtoupper(trim((string) $request->request->get('categoria', 'PECA')));
        $categoriasValidas = [
            PastaDocumento::CATEGORIA_PECA,
            PastaDocumento::CATEGORIA_PROCURACAO,
            PastaDocumento::CATEGORIA_IDENTIFICACAO,
            PastaDocumento::CATEGORIA_COMPROVANTE_RESIDENCIA,
            PastaDocumento::CATEGORIA_GRATUIDADE_JUSTICA,
            PastaDocumento::CATEGORIA_DEMAIS,
            PastaDocumento::CATEGORIA_CONTRATO,
        ];
        $categoria = in_array($categoriaRaw, $categoriasValidas, true) ? $categoriaRaw : PastaDocumento::CATEGORIA_PECA;

        $descricao = trim((string) $request->request->get('descricao', '')) ?: null;
        $numero    = trim((string) $request->request->get('numero', '')) ?: null;
        $reduzirTamanho = $request->request->getBoolean('reduzir_tamanho');

        $secao     = null;
        $secaoIdRaw = $request->request->get('secao_id');
        if ($secaoIdRaw !== null && $secaoIdRaw !== '') {
            if ($tenant === null) {
                return new JsonResponse(
                    ['success' => false, 'error' => 'Sem permissão.'],
                    Response::HTTP_FORBIDDEN
                );
            }
            $secao = $this->pastaSecaoRepository->findByIdAndPastaAndTenant((int) $secaoIdRaw, $pasta, $tenant);
            if ($secao === null) {
                return new JsonResponse(['success' => false, 'error' => 'Seção não encontrada.'], Response::HTTP_NOT_FOUND);
            }
        }

        try {
            $resultado = $this->uploadPecaUseCase->executar($pasta, $secao, $arquivo, $categoria, $descricao, $numero, $tenant, $reduzirTamanho, $currentUser, avisarQuemAcompanha: true);
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['success' => false, 'error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        $doc        = $resultado->documento;
        $compressao = $resultado->compressao;
        if ($driveFileId !== null) {
            $this->ligarAoDrive->ligarDocumento($doc, $driveFileId);
        }

        // Aviso, não bloqueio: o documento já está gravado. Só pastas do MESMO escritório que o
        // usuário pode ver entram na lista, sem o que as abas ocultas escondem dele (ListarDuplicadosDoDocumentoUseCase).
        $duplicados = $tenant !== null
            ? $this->listarDuplicadosDoDocumentoUseCase->executar($doc, $currentUser, $tenant, $this->visibilidadeDasAbas->abasOcultasPorPasta($currentUser, $tenant))
            : [];

        if ($tenant !== null) {
            $this->syncDispatcher->despachar($pasta, $currentUser, $tenant);
        }

        // O bloco `documento` carrega os campos de sempre (quem já lia `titulo`/`uploadedAt`/
        // `mimeType` continua lendo) MAIS a forma que o explorador da aba Documentos consome —
        // nome, tamanho, seção, ordem, URLs e tokens —, para a linha nova entrar sem recarregar.
        $arquivo = ExploradorDeDocumentosOutput::arquivo(
            $doc,
            ExploradorDeDocumentosOutput::CATEGORIAS,
            fn (string $rota, array $params): string => $this->generateUrl($rota, $params),
            fn (string $idDoToken): string => $this->csrfTokenManager->getToken($idDoToken)->getValue(),
            finblue: $tenant !== null ? $this->perguntasDoFinblue->nosDocumentos([$doc], $tenant)[(int) $doc->getId()] ?? null : null,
        );

        return new JsonResponse([
            'success'   => true,
            'documento' => $arquivo + [
                'titulo'     => $doc->getTitulo(),
                'uploadedAt' => $doc->getCarregadoEm()->format('d/m/Y H:i'),
                'mimeType'   => $doc->getMimeType(),
            ],
            // Só enviamos o bloco quando a redução foi solicitada — assim o front
            // distingue "não pediu" de "pediu mas não reduziu".
            'compressao' => $reduzirTamanho ? [
                'comprimido'      => $compressao->comprimido,
                'tamanhoOriginal' => $compressao->tamanhoOriginal,
                'tamanhoFinal'    => $compressao->tamanhoFinal,
                'eraAssinado'     => $compressao->eraAssinado,
            ] : null,
            // Sempre presente (lista vazia = sem duplicado): o JS não precisa distinguir
            // "chave ausente" de "nenhum".
            'duplicadoDe' => array_map(
                static fn (DocumentoDuplicadoOutput $d): array => $d->paraJson(),
                $duplicados,
            ),
        ]);
    }

    #[Route('/{id}/peticionar/texto', name: 'pasta_peticionar_texto', methods: ['POST'])]
    public function criarTexto(Pasta $pasta, Request $request): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();

        if (!$this->permissionChecker->canAccessResource($currentUser, $tenant, 'pasta', (int) $pasta->getId(), 'edit')) {
            return new JsonResponse(['success' => false, 'error' => 'Sem permissão.'], Response::HTTP_FORBIDDEN);
        }

        if (!$this->isCsrfTokenValid('peticionar_texto_' . $pasta->getId(), (string) $request->request->get('_token'))) {
            return new JsonResponse(['success' => false, 'error' => 'Token inválido.'], Response::HTTP_FORBIDDEN);
        }

        $conteudoHtml = (string) $request->request->get('conteudo', '');
        $titulo       = trim((string) $request->request->get('titulo', ''));

        $categoriaRaw     = strtoupper(trim((string) $request->request->get('categoria', 'PECA')));
        $categoriasValidas = [
            PastaDocumento::CATEGORIA_PECA,
            PastaDocumento::CATEGORIA_PROCURACAO,
            PastaDocumento::CATEGORIA_IDENTIFICACAO,
            PastaDocumento::CATEGORIA_COMPROVANTE_RESIDENCIA,
            PastaDocumento::CATEGORIA_GRATUIDADE_JUSTICA,
            PastaDocumento::CATEGORIA_DEMAIS,
            PastaDocumento::CATEGORIA_CONTRATO,
        ];
        $categoria = in_array($categoriaRaw, $categoriasValidas, true) ? $categoriaRaw : PastaDocumento::CATEGORIA_PECA;

        $secao     = null;
        $secaoIdRaw = $request->request->get('secao_id');
        if ($secaoIdRaw !== null && $secaoIdRaw !== '') {
            if ($tenant === null) {
                return new JsonResponse(
                    ['success' => false, 'error' => 'Sem permissão.'],
                    Response::HTTP_FORBIDDEN
                );
            }
            $secao = $this->pastaSecaoRepository->findByIdAndPastaAndTenant((int) $secaoIdRaw, $pasta, $tenant);
            if ($secao === null) {
                return new JsonResponse(['success' => false, 'error' => 'Seção não encontrada.'], Response::HTTP_NOT_FOUND);
            }
        }

        try {
            $doc = $this->salvarPecaTextoUseCase->executar($pasta, $secao, $conteudoHtml, $titulo, $categoria, $tenant, $currentUser);
        } catch (ChaveDeArquivoInvalida $e) {
            // Estende InvalidArgumentException, mas não é pedido inválido: é o escritório sem id
            // para montar a chave. Erro do sistema, não 400 com mensagem interna.
            throw $e;
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['success' => false, 'error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        if ($tenant !== null) {
            $this->syncDispatcher->despachar($pasta, $currentUser, $tenant);
        }

        return new JsonResponse([
            'success'   => true,
            'documento' => [
                'id'          => $doc->getId(),
                'titulo'      => $doc->getTitulo(),
                'categoria'   => $doc->getCategoria(),
                'uploadedAt'  => $doc->getCarregadoEm()->format('d/m/Y H:i'),
                'viewUrl'     => $this->generateUrl('pasta_documento_view', ['id' => $doc->getId()]),
                'downloadUrl' => $this->generateUrl('pasta_documento_download', ['id' => $doc->getId()]),
                'mimeType'    => $doc->getMimeType(),
            ],
        ]);
    }

    #[Route('/{id}/peticionar/imagem', name: 'pasta_peticionar_upload_imagem', methods: ['POST'])]
    public function uploadImagemEditor(Pasta $pasta, Request $request): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();

        if ($tenant === null || !$this->permissionChecker->canAccessResource($currentUser, $tenant, 'pasta', (int) $pasta->getId(), 'edit')) {
            return new JsonResponse(['erro' => 'Sem permissão.'], Response::HTTP_FORBIDDEN);
        }

        if (!$this->isCsrfTokenValid('upload_imagem_editor_' . $pasta->getId(), (string) $request->request->get('_token'))) {
            return new JsonResponse(['erro' => 'Token inválido.'], Response::HTTP_FORBIDDEN);
        }

        $arquivo = $request->files->get('imagem');
        if ($arquivo === null) {
            return new JsonResponse(['erro' => 'Nenhuma imagem enviada.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            // Isolamento por tenant (M5): a imagem é do escritório da sessão, e o storage a grava na
            // subpasta dele. A URL retornada é só o nome (sem o tenant); o PecaImagemController
            // monta a chave com o tenant da sessão ao servir — o HTML salvo da peça continua
            // `/uploads/pastas/<hex>` (DT-3).
            $output = $this->uploadImagemEditorUseCase->executar(
                new UploadImagemEditorInput($arquivo, $tenant),
            );
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['erro' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse(['url' => '/uploads/pastas/' . $output->nomeArquivo]);
    }

    #[Route('/documento/{id}/texto', name: 'pasta_documento_editar_texto', methods: ['PUT'])]
    public function editarTexto(PastaDocumento $doc, Request $request): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();

        $pasta = $doc->getPasta();
        if ($pasta === null || !$this->permissionChecker->canAccessResource($currentUser, $tenant, 'pasta', (int) $pasta->getId(), 'edit')) {
            return new JsonResponse(['success' => false, 'error' => 'Sem permissão.'], Response::HTTP_FORBIDDEN);
        }

        if ($doc->getMimeType() !== 'text/html') {
            return new JsonResponse(['success' => false, 'error' => 'Documento não é texto editável.'], Response::HTTP_BAD_REQUEST);
        }

        $requestData  = json_decode($request->getContent(), true) ?? [];
        $csrfToken    = (string) ($requestData['_token'] ?? '');
        $conteudoHtml = (string) ($requestData['conteudo'] ?? '');
        $titulo       = isset($requestData['titulo']) ? (string) $requestData['titulo'] : null;

        if (!$this->isCsrfTokenValid('peticionar_editar_' . $doc->getId(), $csrfToken)) {
            return new JsonResponse(['success' => false, 'error' => 'Token inválido.'], Response::HTTP_FORBIDDEN);
        }

        // D14: peça cujo arquivo sumiu não é recriada. A ausência vira 404 com mensagem fixa (a da
        // exceção expõe escritório e chave); pane do storage não é capturada e sai como erro (D12).
        try {
            $this->editarPecaTextoUseCase->executar($doc, $conteudoHtml, $titulo);
        } catch (ArquivoNaoEncontrado $e) {
            $this->registrarPecaSemArquivo($doc, 'edição', $e);

            return new JsonResponse(
                ['success' => false, 'error' => 'O arquivo desta peça não foi encontrado. Nada foi salvo.'],
                Response::HTTP_NOT_FOUND,
            );
        } catch (TituloDePecaLongoDemaisException $e) {
            // Só esta: um catch de InvalidArgumentException pegaria também erro do Doctrine no flush.
            return new JsonResponse(['success' => false, 'error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse(['success' => true]);
    }

    /**
     * Prévia só de leitura de DOCX e XLSX (F9). O HTML sai sob CSP sem script nem rede, para o iframe
     * do visualizador. Sem prévia possível (tipo, tamanho ou arquivo ruim), a página diz isso.
     */
    #[Route('/documento/{id}/previa', name: 'pasta_documento_previa', methods: ['GET'])]
    public function previa(PastaDocumento $doc): Response
    {
        /** @var User $currentUser */
        $currentUser = $this->getUser();
        $pasta       = $doc->getPasta();

        if ($pasta === null || !$this->permissionChecker->canAccessResource($currentUser, $this->tenantContext->getCurrentTenant(), 'pasta', (int) $pasta->getId(), 'view')) {
            throw $this->createAccessDeniedException('Você não tem permissão para acessar documentos desta pasta.');
        }

        try {
            $html = $this->gerarPreviaOffice->executar($doc);
        } catch (ArquivoNaoEncontrado) {
            throw $this->createNotFoundException('Arquivo não encontrado no servidor.');
        }

        $html ??= '<!doctype html><meta charset="utf-8"><body style="font:14px sans-serif;color:#34505f;padding:24px">'
            . 'Não foi possível mostrar este arquivo aqui. Use Baixar para abri-lo.</body>';

        $resposta = new Response($html);
        $resposta->headers->set('Content-Type', 'text/html; charset=UTF-8');
        $resposta->headers->set('Content-Security-Policy', "sandbox; default-src 'none'; style-src 'unsafe-inline'; img-src data:");
        $resposta->headers->set('X-Content-Type-Options', 'nosniff');

        return $resposta;
    }

    /** Processo de destino da peça (seletor do cabeçalho). `vinculo` vazio volta ao principal. */
    #[Route('/documento/{id}/destino', name: 'pasta_documento_destino', methods: ['POST'])]
    public function definirDestino(PastaDocumento $doc, Request $request): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $this->getUser();
        $pasta       = $doc->getPasta();

        if ($pasta === null || $pasta->estaExcluida() || !$this->permissionChecker->canAccessResource($currentUser, $this->tenantContext->getCurrentTenant(), 'pasta', (int) $pasta->getId(), 'edit')) {
            return new JsonResponse(['success' => false, 'error' => 'Sem permissão.'], Response::HTTP_FORBIDDEN);
        }

        if (!$this->isCsrfTokenValid('peticionar_destino_' . $pasta->getId(), (string) $request->request->get('_token'))) {
            return new JsonResponse(['success' => false, 'error' => 'Token inválido.'], Response::HTTP_FORBIDDEN);
        }

        $bruto = trim((string) $request->request->get('vinculo', ''));
        if ($bruto !== '' && preg_match('/^\d{1,10}$/', $bruto) !== 1) {
            return new JsonResponse(['success' => false, 'error' => 'Processo inválido.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $this->definirDestinoDaPecaUseCase->executar($doc, $bruto === '' ? null : (int) $bruto);
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['success' => false, 'error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse(['success' => true]);
    }

    #[Route('/documento/{id}/exportar/{formato}', name: 'pasta_documento_exportar_texto', methods: ['GET'])]
    public function exportarTexto(PastaDocumento $doc, string $formato): Response
    {
        /** @var User $currentUser */
        $currentUser = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();

        $pasta = $doc->getPasta();
        if ($pasta === null || !$this->permissionChecker->canAccessResource($currentUser, $tenant, 'pasta', (int) $pasta->getId(), 'view')) {
            throw $this->createAccessDeniedException();
        }

        if ($doc->getMimeType() !== 'text/html') {
            return new Response('Documento não é um texto editável.', Response::HTTP_BAD_REQUEST);
        }

        $formatosValidos = ['docx', 'pdf', 'odt', 'txt'];
        if (!in_array($formato, $formatosValidos, true)) {
            return new Response('Formato inválido.', Response::HTTP_BAD_REQUEST);
        }

        // D13: autorização feita e chave válida — arquivo ausente é 404; pane do storage não é
        // capturada aqui e sai como erro. A ordem dos catch importa: a chave recusada vinda do
        // banco estende InvalidArgumentException e cairia no 400 (regra da E2.3: é 500).
        try {
            $output = $this->exportarPecaTextoUseCase->executar($doc, $formato);
        } catch (ArquivoNaoEncontrado $e) {
            $this->registrarPecaSemArquivo($doc, 'exportação', $e);

            throw $this->createNotFoundException('Arquivo da peça não encontrado.', $e);
        } catch (ChaveDeArquivoInvalida $e) {
            throw $e;
        } catch (\InvalidArgumentException $e) {
            return new Response($e->getMessage(), Response::HTTP_BAD_REQUEST);
        }

        $response = new Response($output->conteudo);
        $response->headers->set('Content-Type', $output->mimeType);
        $response->headers->set(
            'Content-Disposition',
            'attachment; filename="' . rawurlencode($output->nomeArquivo) . '"',
        );

        return $response;
    }

    /**
     * Linha no banco sem arquivo no armazenamento não é caso normal: é perda ou inconsistência do
     * acervo (D14). Fica no log para quem opera, com o id do documento — a resposta ao usuário
     * não carrega a chave.
     */
    private function registrarPecaSemArquivo(PastaDocumento $doc, string $operacao, ArquivoNaoEncontrado $e): void
    {
        $this->logger->error('Peça sem arquivo no armazenamento na {operacao}.', [
            'operacao'     => $operacao,
            'documento_id' => $doc->getId(),
            'exception'    => $e,
        ]);
    }
}
