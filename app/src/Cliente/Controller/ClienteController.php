<?php

namespace App\Cliente\Controller;

use App\Controller\Trait\ResourceAccessTrait;
use App\Cliente\Armazenamento\ChavesDeCliente;
use App\Cliente\Entity\Cliente;
use App\Cliente\Entity\ClienteDocumento;
use App\Cliente\Entity\ClientePF;
use App\Cliente\Entity\ClientePJ;
use App\Cliente\Exception\ClienteComVinculosException;
use App\Cliente\Exception\ClienteNaoEncontradoException;
use App\Cliente\Exception\DocumentoDoClienteNaoEncontradoException;
use App\Cliente\Form\ClientePFType;
use App\Cliente\Form\ClientePJType;
use App\Cliente\Repository\ClienteRepository;
use App\Cliente\Service\CamposDoCadastro;
use App\Cliente\Service\DocumentosVisiveisDoCadastro;
use App\Cliente\Service\HistoricoDoCliente;
use App\Cliente\UseCase\ExcluirClienteUseCase;
use App\Cliente\UseCase\ExcluirDocumentoDoClienteUseCase;
use App\Repository\ClienteDocumentoRepository;
use App\Pasta\Repository\PastaRepository;
use App\Pasta\Service\AcessoAPasta;
use App\Pasta\Service\EscopoDePastas;
use App\Entity\Permission\AccessRequest;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Shared\Armazenamento\RemocaoAposTransacao;
use App\Shared\Http\EntregaDeArquivo;
use App\Shared\Http\FonteDeUploadHttp;
use App\Shared\Http\NomeSeguroDeArquivo;
use App\Shared\Service\CompressaoDeArquivoArmazenado;
use App\Shared\Service\ConferenteDeTipoDeArquivo;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\Entity\Pasta;

/**
 * ClienteController - Gerencia a ficha do cliente (PF e PJ).
 *
 * O cadastro de cliente novo acontece dentro da Pasta (PastaController::novoCliente).
 * Este controller só atende a ficha (visualizar/editar/excluir) e os documentos anexados,
 * abertas a partir de links em Pasta e Cobrança.
 *
 * Estrutura de rotas REST:
 * - GET  /clientes/{id}                               → Exibe detalhes do cliente
 * - GET  /clientes/{id}/editar                        → Formulário de edição
 * - POST /clientes/{id}/editar                        → Atualiza cliente
 * - POST /clientes/{id}/deletar                       → Remove cliente
 * - POST /clientes/{id}/documento/upload              → Faz upload de documento
 * - GET  /clientes/documento/{id}/visualizar          → Visualiza documento inline
 * - GET  /clientes/documento/{id}/download            → Faz download de documento
 * - POST /clientes/documento/{id}/editar              → Edita metadados do documento
 * - POST /clientes/documento/{id}/deletar             → Remove documento
 */
#[Route('/clientes')]
class ClienteController extends AbstractController
{
    use ResourceAccessTrait;

    /** @var array<string, string> */
    private const DOCUMENT_TYPES = [
        ClienteDocumento::CATEGORIA_IDENTIFICACAO          => 'Identificação',
        ClienteDocumento::CATEGORIA_PROCURACAO             => 'Procuração',
        ClienteDocumento::CATEGORIA_COMPROVANTE_RESIDENCIA => 'Comprovante de residência',
        ClienteDocumento::CATEGORIA_CONTRATO               => 'Contrato',
        ClienteDocumento::CATEGORIA_DEMAIS                 => 'Demais documentos',
    ];

    private const MIME_LIMITS = [
        'image/png'                          => 3 * 1024 * 1024,
        'image/jpeg'                         => 3 * 1024 * 1024,
        'application/pdf'                    => 10 * 1024 * 1024,
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 10 * 1024 * 1024, // .docx
        'application/msword'                 => 10 * 1024 * 1024, // .doc
        'application/vnd.google-earth.kml+xml' => 5 * 1024 * 1024,
        'application/xml'                    => 5 * 1024 * 1024,
        'text/xml'                           => 5 * 1024 * 1024,
        'application/vnd.ms-excel'                                          => 10 * 1024 * 1024,
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 10 * 1024 * 1024,
        'audio/x-opus+ogg'                   => 10 * 1024 * 1024,
        'audio/vorbis'                        => 10 * 1024 * 1024,
        'audio/opus'                          => 10 * 1024 * 1024,
        'audio/mpeg'                          => 10 * 1024 * 1024,
        'audio/ogg'                           => 10 * 1024 * 1024,
        'audio/mp3'                           => 10 * 1024 * 1024,
        'audio/wav'                           => 50 * 1024 * 1024,
        'audio/x-wav'                         => 50 * 1024 * 1024,
        'audio/mp4'                           => 10 * 1024 * 1024,
        'video/x-ms-wmv'                      => 50 * 1024 * 1024,
        'video/mpeg'                          => 50 * 1024 * 1024,
        'video/ogg'                           => 50 * 1024 * 1024,
        'video/quicktime'                     => 50 * 1024 * 1024,
        'video/mp4'                           => 50 * 1024 * 1024,
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ClienteRepository $clienteRepository,
        private readonly ClienteDocumentoRepository $clienteDocumentoRepository,
        private readonly PastaRepository $pastaRepository,
        private readonly PermissionChecker $permissionChecker,
        private readonly TenantContext $tenantContext,
        private readonly ArmazenamentoDeArquivos $armazenamento,
        private readonly RemocaoAposTransacao $remocao,
        private readonly EntregaDeArquivo $entrega,
        private readonly CompressaoDeArquivoArmazenado $compressao,
        private readonly HistoricoDoCliente $historico,
        private readonly CamposDoCadastro $campos,
        private readonly DocumentosVisiveisDoCadastro $documentosVisiveis,
        private readonly ExcluirClienteUseCase $excluirCliente,
        private readonly ExcluirDocumentoDoClienteUseCase $excluirDocumento,
    ) {}

    #[Route('/{id}', name: 'cliente_show', methods: ['GET'])]
    public function show(int $id, AcessoAPasta $acessoAPasta, EscopoDePastas $escopo): Response
    {
        $cliente = $this->clienteRepository->find($id);

        if (!$cliente) {
            throw $this->createNotFoundException('Cliente não encontrado');
        }

        /** @var \App\Entity\Auth\User $currentUser */
        $currentUser = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();

        if ($redirect = $this->denyResourceAccessUnlessGranted($this->permissionChecker, $tenant, AccessRequest::RESOURCE_CLIENTE, $id, AccessRequest::ACTION_VIEW, 'homepage', self::rotuloDoPedido($id))) {
            return $redirect;
        }

        return $this->render('cliente/show.html.twig', [
            'cliente' => $cliente,
            'pastas' => $this->pastasQueAPessoaVe($cliente, $currentUser, $tenant, $escopo),
            // Cadeado (spec pasta-cadeado D1): da pasta oculta, só o número (sem a situação).
            'pastasOcultas' => $tenant !== null ? array_flip($acessoAPasta->idsOcultosPara($currentUser, (int) $tenant->getId())) : [],
            'documentTypeOptions' => self::DOCUMENT_TYPES,
            'documentosPorTipo' => $this->groupDocumentsByType($this->documentosVisiveis->de($cliente, $currentUser, $tenant)),
        ]);
    }

    /**
     * Quem não pode ver o cliente não recebe o nome dele na URL do pedido de acesso (auditoria 3.15): o rótulo é só o
     * número do cadastro. Quem decide o pedido vê o nome na tela dele.
     */
    private static function rotuloDoPedido(int $id): string
    {
        return 'Cliente #' . $id;
    }

    /**
     * As pastas do cliente que a pessoa pode ver, a mesma regra da janela do cliente (auditoria 1.06): a permissão de
     * ver a pasta, SEM o teto do cadeado. A pasta trancada continua na lista só com o número (D1, `pastasOcultas`).
     * No acesso restrito, a pasta fora do escopo nem aparece (spec acesso-restrito-e-compartilhar §4.3).
     *
     * @return list<Pasta>
     */
    private function pastasQueAPessoaVe(Cliente $cliente, User $usuario, ?Tenant $tenant, EscopoDePastas $escopo): array
    {
        return array_values(array_filter(
            $this->pastaRepository->findByCliente($cliente, $tenant),
            fn (Pasta $pasta): bool => !$escopo->pastaForaDoEscopo($usuario, $pasta)
                && $this->permissionChecker->canAccessResourceIgnoringPastaLock($usuario, $tenant, AccessRequest::RESOURCE_PASTA, (int) $pasta->getId(), AccessRequest::ACTION_VIEW),
        ));
    }

    #[Route('/{id}/editar', name: 'cliente_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, int $id): Response
    {
        $cliente = $this->clienteRepository->find($id);

        if (!$cliente) {
            throw $this->createNotFoundException('Cliente não encontrado');
        }

        /** @var \App\Entity\Auth\User $currentUser */
        $currentUser = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();

        if ($redirect = $this->denyResourceAccessUnlessGranted($this->permissionChecker, $tenant, AccessRequest::RESOURCE_CLIENTE, $id, AccessRequest::ACTION_EDIT, 'homepage', self::rotuloDoPedido($id))) {
            return $redirect;
        }

        if ($cliente instanceof ClientePF) {
            $form = $this->createForm(ClientePFType::class, $cliente);
        } else {
            $form = $this->createForm(ClientePJType::class, $cliente);
        }

        $antes = $this->campos->fotografar($cliente);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->historico->camposAlterados($cliente, $currentUser, $cliente->getTenant() ?? throw $this->createNotFoundException('Cliente não encontrado'), CamposDoCadastro::rotulosAlterados($antes, $this->campos->fotografar($cliente)));
            $this->em->flush();
            return $this->redirectToRoute('cliente_show', ['id' => $cliente->getId()]);
        }

        if ($cliente instanceof ClientePF) {
            return $this->render('cliente/editPF.html.twig', [
                'form' => $form,
                'cliente' => $cliente,
            ]);
        }

        return $this->render('cliente/editPJ.html.twig', [
            'form' => $form,
            'cliente' => $cliente,
        ]);
    }

    #[Route('/{id}/deletar', name: 'cliente_delete', methods: ['POST'])]
    public function delete(Request $request, int $id): Response
    {
        /** @var \App\Entity\Auth\User $currentUser */
        $currentUser = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();

        $cliente = $this->clienteRepository->find($id);

        if (!$cliente) {
            throw $this->createNotFoundException('Cliente não encontrado');
        }

        if ($redirect = $this->denyResourceAccessUnlessGranted($this->permissionChecker, $tenant, AccessRequest::RESOURCE_CLIENTE, $id, AccessRequest::ACTION_DELETE, 'homepage', self::rotuloDoPedido($id))) {
            return $redirect;
        }

        if ($this->isCsrfTokenValid('delete' . $id, $request->request->get('_token'))) {
            try {
                // As chaves saem do UseCase; os arquivos, só depois de o banco aceitar a exclusão (E2.5).
                // Antes, os arquivos eram apagados aqui e o flush vinha depois: quando uma FK recusava
                // (cobranca_carteira → cliente é NO ACTION), o cliente ficava — sem os documentos.
                $chaves = $this->excluirCliente->executar($id, $tenant ?? throw $this->createNotFoundException('Cliente não encontrado'));
            } catch (ClienteNaoEncontradoException) {
                throw $this->createNotFoundException('Cliente não encontrado');
            } catch (ClienteComVinculosException) {
                $this->addFlash('error', 'Não é possível excluir este cliente porque ele está vinculado a outros registros (ex.: pré-cadastro).');

                return $this->redirectToRoute('homepage');
            }

            $this->remocao->remover($chaves, 'ClienteController::delete');
            $this->addFlash('success', 'Cliente excluído com sucesso.');
        }

        return $this->redirectToRoute('homepage');
    }

    // -------------------------------------------------------------------------
    // Documentos
    // -------------------------------------------------------------------------

    #[Route('/{id}/documento/upload', name: 'cliente_documento_upload', methods: ['POST'])]
    public function uploadDocumento(Cliente $cliente, Request $request): Response
    {
        /** @var \App\Entity\Auth\User $currentUser */
        $currentUser = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();
        if (!$this->permissionChecker->canAccessResource($currentUser, $tenant, 'cliente', (int) $cliente->getId(), 'edit')) {
            throw $this->createAccessDeniedException('Você não tem permissão para enviar documentos neste cliente.');
        }

        if (!$this->isCsrfTokenValid('upload_documento_cliente_' . $cliente->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF inválido.');
        }

        /** @var \Symfony\Component\HttpFoundation\File\UploadedFile[] $arquivos */
        $arquivos = $request->files->get('arquivos', []);

        if (empty($arquivos)) {
            $this->addFlash('error', 'Nenhum arquivo enviado.');
            return $this->redirectToRoute('cliente_show', ['id' => $cliente->getId()]);
        }

        $categorias = $request->request->all('categorias');
        $descricoes = $request->request->all('descricoes');
        $numeros    = $request->request->all('numeros');
        $reduzirTamanho = $request->request->getBoolean('reduzir_tamanho');

        $erros                = [];
        $salvos               = 0;
        $bytesEconomizados    = 0;
        $assinadosComprimidos = 0;

        foreach ($arquivos as $i => $file) {
            if ($file === null) {
                continue;
            }

            $mimeType = ConferenteDeTipoDeArquivo::tipoDoArquivo($file->getPathname(), $file->getMimeType() ?? '', $file->getClientOriginalName());

            if (!array_key_exists($mimeType, self::MIME_LIMITS)) {
                $erros[] = sprintf('"%s": tipo não permitido (%s).', $file->getClientOriginalName(), $mimeType);
                continue;
            }

            $tamanho = $file->getSize();
            $limite  = self::MIME_LIMITS[$mimeType];

            if ($tamanho > $limite) {
                $erros[] = sprintf(
                    '"%s": excede o limite de %d MB.',
                    $file->getClientOriginalName(),
                    intdiv($limite, 1024 * 1024)
                );
                continue;
            }

            $categoriaRaw = isset($categorias[$i]) ? strtoupper(trim((string) $categorias[$i])) : ClienteDocumento::CATEGORIA_DEMAIS;
            $categoria    = array_key_exists($categoriaRaw, self::DOCUMENT_TYPES) ? $categoriaRaw : ClienteDocumento::CATEGORIA_DEMAIS;
            $descricao    = isset($descricoes[$i]) ? trim((string) $descricoes[$i]) : '';
            $numero       = isset($numeros[$i]) ? trim((string) $numeros[$i]) : '';

            // O escopo sai do cliente dono (R1). A compressão é pela CHAVE (E2.6B): ela
            // materializa uma cópia gravável fora do volume, comprime lá e regrava.
            $upload     = FonteDeUploadHttp::de($file);
            $armazenado = $upload->gravarEm($this->armazenamento, ChavesDeCliente::novoDocumento($cliente, $upload->extensao));
            $nomeUnico  = $armazenado->chave->nome;

            // D30: quem responde o tamanho é o storage, não o arquivo de upload. Com o backend
            // de disco os dois dão o mesmo `stat()`; a diferença aparece quando `getSize()` falha
            // (devolve false) e num backend remoto, onde só o storage sabe o que ficou lá.
            $tamanhoFinal = $armazenado->tamanhoBytes;
            if ($reduzirTamanho) {
                $compressao   = $this->compressao->comprimir($armazenado->chave, $mimeType);
                $tamanhoFinal = $compressao->tamanhoFinal;
                $bytesEconomizados += $compressao->tamanhoOriginal - $compressao->tamanhoFinal;
                if ($compressao->comprimido && $compressao->eraAssinado) {
                    ++$assinadosComprimidos;
                }
            }

            $doc = new ClienteDocumento();
            $doc->setCliente($cliente);
            $doc->setTenant($cliente->getTenant());
            $doc->setTitulo($file->getClientOriginalName());
            $doc->setCategoria($categoria);
            $doc->setDescricao($descricao !== '' ? $descricao : null);
            $doc->setNumero($numero !== '' ? $numero : null);
            $doc->setCaminhoArquivo($nomeUnico);
            $doc->setNomeOriginal($file->getClientOriginalName());
            $doc->setMimeType($mimeType);
            $doc->setTamanhoBytes($tamanhoFinal);

            $this->em->persist($doc);
            $this->historico->documentoAnexado($doc, $currentUser);
            ++$salvos;
        }

        $this->em->flush();

        foreach ($erros as $erro) {
            $this->addFlash('error', $erro);
        }

        if ($salvos > 0) {
            $mensagem = sprintf(
                '%d documento%s enviado%s com sucesso.',
                $salvos,
                $salvos > 1 ? 's' : '',
                $salvos > 1 ? 's' : ''
            );

            if ($reduzirTamanho && $bytesEconomizados > 0) {
                $mensagem .= sprintf(' Economia de %s.', $this->formatarBytes($bytesEconomizados));
            }

            $this->addFlash('success', $mensagem);

            if ($reduzirTamanho && $bytesEconomizados <= 0) {
                $this->addFlash('info', 'Não foi possível reduzir os arquivos; mantidos no tamanho original.');
            }
        }

        if ($assinadosComprimidos > 0) {
            $this->addFlash('warning', sprintf(
                '%d PDF assinado%s foi comprimido. A assinatura pode ter sido invalidada.',
                $assinadosComprimidos,
                $assinadosComprimidos > 1 ? 's' : ''
            ));
        }

        return $this->redirectToRoute('cliente_show', ['id' => $cliente->getId()]);
    }

    private function formatarBytes(int $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }

        $unidades = ['B', 'KB', 'MB', 'GB'];
        $i        = (int) floor(log($bytes) / log(1024));
        $i        = min($i, count($unidades) - 1);

        return sprintf('%.1f %s', $bytes / (1024 ** $i), $unidades[$i]);
    }

    #[Route('/documento/{id}/visualizar', name: 'cliente_documento_view', methods: ['GET'])]
    public function viewDocumento(ClienteDocumento $doc): Response
    {
        /** @var \App\Entity\Auth\User $currentUser */
        $currentUser = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();
        $clienteId = (int) $doc->getCliente()?->getId();
        if (!$this->permissionChecker->canAccessResource($currentUser, $tenant, 'cliente', $clienteId, 'view')) {
            throw $this->createAccessDeniedException('Você não tem permissão para acessar documentos deste cliente.');
        }
        if ($doc->isVinculado()) {
            // Vinculado do menu Documentos: o arquivo é o da pasta, que confere de novo a permissão da pasta.
            return $this->redirectToRoute('pasta_documento_view', ['id' => $doc->getPastaDocumento()?->getId()]);
        }

        $chave = ChavesDeCliente::documento($doc);

        if (!$this->armazenamento->existe($chave)) {
            throw $this->createNotFoundException('Arquivo não encontrado no servidor.');
        }

        return $this->entrega->resposta($chave, $doc->getNomeOriginal(), inline: true);
    }

    #[Route('/documento/{id}/download', name: 'cliente_documento_download', methods: ['GET'])]
    public function downloadDocumento(ClienteDocumento $doc): Response
    {
        /** @var \App\Entity\Auth\User $currentUser */
        $currentUser = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();
        $clienteId = (int) $doc->getCliente()?->getId();
        if (!$this->permissionChecker->canAccessResource($currentUser, $tenant, 'cliente', $clienteId, 'view')) {
            throw $this->createAccessDeniedException('Você não tem permissão para acessar documentos deste cliente.');
        }
        if ($doc->isVinculado()) {
            return $this->redirectToRoute('pasta_documento_download', ['id' => $doc->getPastaDocumento()?->getId()]);
        }

        $chave = ChavesDeCliente::documento($doc);

        if (!$this->armazenamento->existe($chave)) {
            $this->addFlash('error', 'Arquivo não encontrado no servidor.');
            return $this->redirectToRoute('cliente_show', ['id' => $doc->getCliente()?->getId()]);
        }

        return $this->entrega->resposta($chave, $doc->getNomeOriginal(), inline: false);
    }

    #[Route('/documento/{id}/editar', name: 'cliente_documento_edit', methods: ['POST'])]
    public function editDocumento(ClienteDocumento $doc, Request $request): Response
    {
        /** @var \App\Entity\Auth\User $currentUser */
        $currentUser = $this->getUser();
        $this->exigirEdicaoDoDocumento($doc, $currentUser, $request);

        $categoriaRaw = strtoupper(trim((string) $request->request->get('categoria', '')));
        $categoria    = array_key_exists($categoriaRaw, self::DOCUMENT_TYPES) ? $categoriaRaw : $doc->getCategoria();

        $descricao = trim((string) $request->request->get('descricao', ''));
        $numero    = trim((string) $request->request->get('numero', ''));
        // Como o renomear da pasta: barra, contrabarra e controle saem (NomeSeguroDeArquivo).
        $nomeBase  = NomeSeguroDeArquivo::sanear((string) $request->request->get('nomeBase', ''));

        $antes = [$doc->getCategoria(), $doc->getDescricao(), $doc->getNumero(), $doc->getNomeOriginal()];
        $doc->setCategoria($categoria);
        $doc->setDescricao($descricao !== '' ? $descricao : null);
        $doc->setNumero($numero !== '' ? $numero : null);
        $this->renomearDocumento($doc, $nomeBase);
        if ($antes !== [$doc->getCategoria(), $doc->getDescricao(), $doc->getNumero(), $doc->getNomeOriginal()]) {
            $this->historico->documentoAlterado($doc, $currentUser, $antes[0]);
        }

        $this->em->flush();

        $this->addFlash('success', 'Documento atualizado com sucesso.');

        return $this->redirectToRoute('cliente_show', ['id' => $doc->getCliente()?->getId()]);
    }

    /** Permissão de editar o cliente, CSRF e, desde a Inteligência cadastral, o vinculado do menu Documentos fora (só desvincular). */
    private function exigirEdicaoDoDocumento(ClienteDocumento $doc, \App\Entity\Auth\User $currentUser, Request $request): void
    {
        $tenant = $this->tenantContext->getCurrentTenant();
        $clienteForCheck = $doc->getCliente();
        if ($clienteForCheck !== null && !$this->permissionChecker->canAccessResource($currentUser, $tenant, 'cliente', (int) $clienteForCheck->getId(), 'edit')) {
            throw $this->createAccessDeniedException('Você não tem permissão para editar documentos deste cliente.');
        }

        if (!$this->isCsrfTokenValid('edit_doc_cliente_' . $doc->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF inválido.');
        }
        if ($doc->isVinculado()) { // os dados são os do documento da pasta
            throw $this->createAccessDeniedException('Documento vinculado do menu Documentos não é editado aqui.');
        }
    }

    /** Troca o nome mantendo a extensão do arquivo; nome vazio não muda nada. */
    private function renomearDocumento(ClienteDocumento $doc, string $nomeBase): void
    {
        if ($nomeBase === '') {
            return;
        }

        $extensao = pathinfo($doc->getNomeOriginal(), PATHINFO_EXTENSION);
        $doc->setNomeOriginal($nomeBase . ($extensao !== '' ? '.' . $extensao : ''));
    }

    #[Route('/documento/{id}/deletar', name: 'cliente_documento_delete', methods: ['POST'])]
    public function deleteDocumento(ClienteDocumento $doc, Request $request): Response
    {
        /** @var \App\Entity\Auth\User $currentUser */
        $currentUser = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();
        $clienteForCheck = $doc->getCliente();
        if ($clienteForCheck !== null && !$this->permissionChecker->canAccessResource($currentUser, $tenant, 'cliente', (int) $clienteForCheck->getId(), 'edit')) {
            throw $this->createAccessDeniedException('Você não tem permissão para remover documentos deste cliente.');
        }

        $clienteId = $doc->getCliente()?->getId();

        if (!$this->isCsrfTokenValid('delete_doc_cliente_' . $doc->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Token CSRF inválido.');
        }

        // Vinculado do menu Documentos: sai só o vínculo; o arquivo é da pasta e fica (o UseCase não devolve chave).
        try {
            $chaves = $this->excluirDocumento->executar($doc, $currentUser, $tenant ?? throw $this->createNotFoundException());
        } catch (DocumentoDoClienteNaoEncontradoException) {
            throw $this->createNotFoundException();
        }

        // Só depois do COMMIT (E2.5, INV-6); falha física vira registro, não 500.
        $this->remocao->remover($chaves, 'ClienteController::deleteDocumento');

        $this->addFlash('success', 'Documento removido com sucesso.');

        return $this->redirectToRoute('cliente_show', ['id' => $clienteId]);
    }

    /**
     * @param list<ClienteDocumento> $documentos os que o usuário vê ({@see DocumentosVisiveisDoCadastro})
     *
     * @return array<string, ClienteDocumento[]>
     */
    private function groupDocumentsByType(array $documentos): array
    {
        $grouped = [];
        foreach (array_keys(self::DOCUMENT_TYPES) as $tipo) {
            $grouped[$tipo] = [];
        }
        foreach ($documentos as $doc) {
            $cat = $doc->getCategoria();
            if (array_key_exists($cat, $grouped)) {
                $grouped[$cat][] = $doc;
            }
        }
        return $grouped;
    }
}
