<?php

declare(strict_types=1);

namespace App\Pasta\Controller;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\Attribute\PastaPelaFilha;
use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\PastaDocumento;
use App\Pasta\Entity\PastaSecao;
use App\Pasta\Repository\PastaDocumentoRepository;
use App\Pasta\Repository\PastaSecaoRepository;
use App\Pasta\Service\VisibilidadeDasAbasDaPasta;
use App\Pasta\UseCase\CriarPastaSecaoUseCase;
use App\Pasta\UseCase\ExcluirPastaSecaoUseCase;
use App\Pasta\UseCase\MoverDocumentoParaSecaoUseCase;
use App\Pasta\UseCase\MoverPastaSecaoUseCase;
use App\Pasta\UseCase\ReordenarDocumentosUseCase;
use App\Pasta\UseCase\ReordenarSecoesUseCase;
use App\Pasta\UseCase\RenomearPastaSecaoUseCase;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

#[Route('/pasta')]
final class PastaSecaoController extends AbstractController
{
    public function __construct(
        private readonly PermissionChecker $permissionChecker,
        private readonly TenantContext $tenantContext,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly CriarPastaSecaoUseCase $criarUseCase,
        private readonly RenomearPastaSecaoUseCase $renomearUseCase,
        private readonly ExcluirPastaSecaoUseCase $excluirUseCase,
        private readonly MoverDocumentoParaSecaoUseCase $moverUseCase,
        private readonly ReordenarDocumentosUseCase $reordenarDocumentosUseCase,
        private readonly ReordenarSecoesUseCase $reordenarSecoesUseCase,
        private readonly MoverPastaSecaoUseCase $moverPastaUseCase,
        private readonly PastaSecaoRepository $secaoRepository,
        private readonly PastaDocumentoRepository $documentoRepository,
        private readonly VisibilidadeDasAbasDaPasta $visibilidadeDasAbas,
    ) {
    }

    #[Route('/{id}/secao', name: 'pasta_secao_criar', methods: ['POST'])]
    public function criar(Pasta $pasta, Request $request): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();
        $pastaId = (int) $pasta->getId();

        if (!$this->pastaDoEscritorio($pasta, $tenant)) {
            return $this->json(['erro' => 'Pasta não encontrada.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->permissionChecker->canAccessResource($currentUser, $tenant, 'pasta', $pastaId, 'edit')) {
            return $this->json(['erro' => 'Sem permissão para editar esta pasta.'], Response::HTTP_FORBIDDEN);
        }

        if (!$this->isCsrfTokenValid('pasta_secao_criar_' . $pastaId, (string) $request->request->get('_token'))) {
            return $this->json(['erro' => 'Token de segurança inválido.'], Response::HTTP_BAD_REQUEST);
        }

        $nome  = trim((string) $request->request->get('nome', ''));
        $paiId = (int) $request->request->get('paiId', 0);

        $pai = null;
        if ($paiId > 0) {
            $pai = $this->secaoRepository->findByIdAndPastaAndTenant($paiId, $pasta, $tenant);
            if ($pai === null) {
                return $this->json(['erro' => 'Pasta de destino não encontrada.'], Response::HTTP_NOT_FOUND);
            }
        }

        try {
            $secao = $this->criarUseCase->executar($pasta, $currentUser, $nome, $tenant, $pai);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['erro' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (AccessDeniedException $e) {
            return $this->json(['erro' => 'Sem permissão.'], Response::HTTP_FORBIDDEN);
        }

        return $this->json([
            'id'          => $secao->getId(),
            'nome'        => $secao->getNome(),
            'ordem'       => $secao->getOrdem(),
            'paiId'       => $pai?->getId(),
            'csrfUpload'  => $this->csrfTokenManager->getToken('upload_documento_pasta_' . $pastaId)->getValue(),
            'csrfRenomear' => $this->csrfTokenManager->getToken('pasta_secao_renomear_' . $secao->getId())->getValue(),
            'csrfExcluir'  => $this->csrfTokenManager->getToken('pasta_secao_excluir_' . $secao->getId())->getValue(),
            'csrfMover'    => $this->csrfTokenManager->getToken('pasta_secao_mover_' . $secao->getId())->getValue(),
        ], Response::HTTP_CREATED);
    }

    #[Route('/secao/{secaoId}/renomear', name: 'pasta_secao_renomear', methods: ['POST'])]
    #[PastaPelaFilha(entidade: PastaSecao::class, argumento: 'secaoId')]
    public function renomear(int $secaoId, Request $request): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();

        // Busca escopada ao escritório (guard IDOR): seção de outro escritório responde o mesmo 404
        // de id inexistente, sem depender do TenantFilter.
        $secao = $tenant !== null ? $this->secaoRepository->findByIdAndTenant($secaoId, $tenant) : null;
        if ($secao === null) {
            return $this->json(['erro' => 'Seção não encontrada.'], Response::HTTP_NOT_FOUND);
        }

        $pastaId = (int) $secao->getPasta()?->getId();
        if (!$this->permissionChecker->canAccessResource($currentUser, $tenant, 'pasta', $pastaId, 'edit')) {
            return $this->json(['erro' => 'Sem permissão para editar esta pasta.'], Response::HTTP_FORBIDDEN);
        }

        if (!$this->isCsrfTokenValid('pasta_secao_renomear_' . $secaoId, (string) $request->request->get('_token'))) {
            return $this->json(['erro' => 'Token de segurança inválido.'], Response::HTTP_BAD_REQUEST);
        }

        $novoNome = trim((string) $request->request->get('nome', ''));

        try {
            $this->renomearUseCase->executar($secao, $currentUser, $novoNome, $tenant);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['erro' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (AccessDeniedException $e) {
            return $this->json(['erro' => 'Sem permissão.'], Response::HTTP_FORBIDDEN);
        }

        return $this->json(['ok' => true, 'nome' => $secao->getNome()]);
    }

    #[Route('/secao/{secaoId}/excluir', name: 'pasta_secao_excluir', methods: ['POST'])]
    #[PastaPelaFilha(entidade: PastaSecao::class, argumento: 'secaoId')]
    public function excluir(int $secaoId, Request $request): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();

        // Busca escopada ao escritório: seção de outro escritório, ou com contrato de honorários oculto para quem pede, responde 404.
        $secao = $tenant !== null ? $this->secaoRepository->findByIdAndTenant($secaoId, $tenant) : null;
        if ($secao === null || $this->guardaContratoOculto($secao, $currentUser)) {
            return $this->json(['erro' => 'Seção não encontrada.'], Response::HTTP_NOT_FOUND);
        }

        $pastaId = (int) $secao->getPasta()?->getId();
        if (!$this->permissionChecker->canAccessResource($currentUser, $tenant, 'pasta', $pastaId, 'edit')) {
            return $this->json(['erro' => 'Sem permissão para editar esta pasta.'], Response::HTTP_FORBIDDEN);
        }

        if (!$this->isCsrfTokenValid('pasta_secao_excluir_' . $secaoId, (string) $request->request->get('_token'))) {
            return $this->json(['erro' => 'Token de segurança inválido.'], Response::HTTP_BAD_REQUEST);
        }

        // Desde o L7 "excluir" é lixeira: a subárvore inteira recebe a lápide (mesmo carimbo), a
        // linha e o arquivo físico ficam até a purga, e nada sai do disco aqui. As contagens vêm
        // da própria marcação — o que foi marcado é o que a tela some.
        try {
            $resultado = $this->excluirUseCase->executar($secao, $currentUser, $tenant);
        } catch (AccessDeniedException $e) {
            return $this->json(['erro' => 'Sem permissão.'], Response::HTTP_FORBIDDEN);
        }

        // `subpastasRemovidas` sempre foi só a DESCENDÊNCIA (a própria seção não se conta — é o
        // "contém N subpastas" do aviso); o lote conta a seção selecionada, daí o -1.
        return $this->json([
            'ok'                 => true,
            'lixeira'            => true,
            'subpastasRemovidas' => $resultado->subpastasRemovidas - 1,
            'arquivosRemovidos'  => $resultado->arquivosRemovidos,
        ]);
    }

    #[Route('/secao/{secaoId}/mover', name: 'pasta_secao_mover', methods: ['POST'])]
    #[PastaPelaFilha(entidade: PastaSecao::class, argumento: 'secaoId')]
    public function mover(int $secaoId, Request $request): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $this->getUser();
        $tenant      = $this->tenantContext->getCurrentTenant();

        $secao = $tenant !== null ? $this->secaoRepository->findByIdAndTenant($secaoId, $tenant) : null;
        if ($secao === null) {
            return $this->json(['erro' => 'Pasta não encontrada.'], Response::HTTP_NOT_FOUND);
        }

        $pasta   = $secao->getPasta();
        $pastaId = (int) $pasta?->getId();
        if (!$this->permissionChecker->canAccessResource($currentUser, $tenant, 'pasta', $pastaId, 'edit')) {
            return $this->json(['erro' => 'Sem permissão para editar esta pasta.'], Response::HTTP_FORBIDDEN);
        }

        if (!$this->isCsrfTokenValid('pasta_secao_mover_' . $secaoId, (string) $request->request->get('_token'))) {
            return $this->json(['erro' => 'Token de segurança inválido.'], Response::HTTP_BAD_REQUEST);
        }
        if ($this->guardaContratoOculto($secao, $currentUser)) {
            return $this->json(['erro' => 'Pasta não encontrada.'], Response::HTTP_NOT_FOUND);
        }

        $destinoId = (int) $request->request->get('destinoId', 0);
        $destino   = null;
        if ($destinoId > 0) {
            // Busca escopada por pasta+tenant: é o guard IDOR. Um em->find() por id cru aceitaria
            // o id de uma seção de outro escritório e só o UseCase pegaria.
            $destino = $this->secaoRepository->findByIdAndPastaAndTenant($destinoId, $pasta, $tenant);
            if ($destino === null) {
                // 404, não 403 — mesmo padrão do criar(): não confirma a existência de uma pasta de
                // outro escritório. Um 403 diria "existe, mas você não pode", que é informação a mais.
                return $this->json(['erro' => 'Pasta de destino não encontrada.'], Response::HTTP_NOT_FOUND);
            }
        }

        try {
            $this->moverPastaUseCase->executar($secao, $destino, $currentUser, $tenant);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['erro' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (AccessDeniedException $e) {
            return $this->json(['erro' => 'Sem permissão.'], Response::HTTP_FORBIDDEN);
        }

        return $this->json(['ok' => true, 'paiId' => $destino?->getId()]);
    }

    #[Route('/documento/{docId}/mover-secao', name: 'pasta_documento_mover_secao', methods: ['POST'])]
    #[PastaPelaFilha(entidade: PastaDocumento::class, argumento: 'docId')]
    public function moverDocumento(int $docId, Request $request): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();

        $documento = $tenant !== null ? $this->documentoRepository->findByIdAndTenant($docId, $tenant) : null;
        $pastaDoDocumento = $documento?->getPasta();
        if ($documento === null || $pastaDoDocumento === null) {
            return $this->json(['erro' => 'Documento não encontrado.'], Response::HTTP_NOT_FOUND);
        }

        $pastaId = (int) $pastaDoDocumento->getId();
        if (!$this->permissionChecker->canAccessResource($currentUser, $tenant, 'pasta', $pastaId, 'edit')) {
            return $this->json(['erro' => 'Sem permissão para editar esta pasta.'], Response::HTTP_FORBIDDEN);
        }

        if (!$this->isCsrfTokenValid('pasta_doc_mover_' . $docId, (string) $request->request->get('_token'))) {
            return $this->json(['erro' => 'Token de segurança inválido.'], Response::HTTP_BAD_REQUEST);
        }

        if ($this->visibilidadeDasAbas->temContratoOculto([$documento], $pastaDoDocumento, $currentUser)) {
            return $this->json(['erro' => 'Documento não encontrado.'], Response::HTTP_NOT_FOUND);
        }

        $secaoIdRaw = $request->request->get('secao_id');
        $secaoDestino = null;

        if ($secaoIdRaw !== null && $secaoIdRaw !== '') {
            // Escopada à pasta do documento E ao escritório, como o destino do mover(): seção de
            // outro escritório (ou de outra pasta) responde 404, sem confirmar que existe.
            $secaoDestino = $this->secaoRepository->findByIdAndPastaAndTenant((int) $secaoIdRaw, $pastaDoDocumento, $tenant);
            if ($secaoDestino === null) {
                return $this->json(['erro' => 'Seção de destino não encontrada.'], Response::HTTP_NOT_FOUND);
            }
        }

        try {
            $this->moverUseCase->executar($documento, $secaoDestino, $currentUser, $tenant);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['erro' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (AccessDeniedException $e) {
            return $this->json(['erro' => 'Sem permissão.'], Response::HTTP_FORBIDDEN);
        }

        return $this->json(['ok' => true]);
    }

    #[Route('/{id}/documentos/reordenar', name: 'pasta_documentos_reordenar', methods: ['POST'])]
    public function reordenarDocumentos(Pasta $pasta, Request $request): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();
        $pastaId = (int) $pasta->getId();

        if (!$this->pastaDoEscritorio($pasta, $tenant)) {
            return $this->json(['erro' => 'Pasta não encontrada.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->permissionChecker->canAccessResource($currentUser, $tenant, 'pasta', $pastaId, 'edit')) {
            return $this->json(['erro' => 'Sem permissão.'], Response::HTTP_FORBIDDEN);
        }

        $data  = json_decode((string) $request->getContent(), true);
        $token = is_array($data) ? (string) ($data['_token'] ?? '') : '';
        $ids   = is_array($data['ids'] ?? null) ? $data['ids'] : [];

        if (!$this->isCsrfTokenValid('reordenar_docs_pasta_' . $pastaId, $token)) {
            return $this->json(['erro' => 'Token de segurança inválido.'], Response::HTTP_BAD_REQUEST);
        }

        $this->reordenarDocumentosUseCase->executar($pasta, $tenant, $ids);

        return $this->json(['ok' => true]);
    }

    #[Route('/{id}/secoes/reordenar', name: 'pasta_secoes_reordenar', methods: ['POST'])]
    public function reordenarSecoes(Pasta $pasta, Request $request): JsonResponse
    {
        /** @var User $currentUser */
        $currentUser = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();
        $pastaId = (int) $pasta->getId();

        if (!$this->pastaDoEscritorio($pasta, $tenant)) {
            return $this->json(['erro' => 'Pasta não encontrada.'], Response::HTTP_NOT_FOUND);
        }

        if (!$this->permissionChecker->canAccessResource($currentUser, $tenant, 'pasta', $pastaId, 'edit')) {
            return $this->json(['erro' => 'Sem permissão.'], Response::HTTP_FORBIDDEN);
        }

        $data  = json_decode((string) $request->getContent(), true);
        $token = is_array($data) ? (string) ($data['_token'] ?? '') : '';
        $ids   = is_array($data['ids'] ?? null) ? $data['ids'] : [];

        if (!$this->isCsrfTokenValid('reordenar_secoes_pasta_' . $pastaId, $token)) {
            return $this->json(['erro' => 'Token de segurança inválido.'], Response::HTTP_BAD_REQUEST);
        }

        $this->reordenarSecoesUseCase->executar($pasta, $tenant, $ids);

        return $this->json(['ok' => true]);
    }

    /**
     * A pasta resolvida pela rota é deste escritório? O resolver busca por PK; a posse é provada
     * aqui, explicitamente, para não depender só do TenantFilter. Sem escritório na sessão → não.
     */
    private function pastaDoEscritorio(Pasta $pasta, ?Tenant $tenant): bool
    {
        if ($tenant === null || $tenant->getId() === null) {
            return false;
        }

        return $pasta->getTenant()?->getId() === $tenant->getId();
    }

    /**
     * Contrato de honorários com o Financeiro oculto para quem pede, em qualquer nível da seção: mover ou excluir a seção
     * o levaria junto, então responde como item que não existe (sem confirmar que ele está lá).
     */
    private function guardaContratoOculto(PastaSecao $secao, User $usuario): bool
    {
        $pasta = $secao->getPasta();

        return $pasta !== null && $this->visibilidadeDasAbas->temContratoOcultoNasSecoes([$secao], $pasta, $usuario);
    }
}
