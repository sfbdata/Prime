<?php

declare(strict_types=1);

namespace App\Profile\Controller;

use App\Entity\Auth\User;
use App\Produto\Exception\ModuloDoEscritorioInvalidoException;
use App\Produto\Exception\SemPermissaoParaAlterarModulosException;
use App\Produto\UseCase\AlterarModulosDoEscritorioUseCase;
use App\Profile\Exception\AtalhosDoTopoInvalidosException;
use App\Profile\Exception\CoresEContrasteInvalidasException;
use App\Profile\Exception\EstadoDoGuiaInvalidoException;
use App\Profile\Exception\NomesDasColunasInvalidosException;
use App\Profile\UseCase\GravarAtalhosDoTopoUseCase;
use App\Profile\UseCase\GravarCoresEContrasteUseCase;
use App\Profile\UseCase\GravarEstadoDoGuiaUseCase;
use App\Profile\UseCase\GravarNomesDasColunasUseCase;
use App\Profile\UseCase\ObterAtalhosDoTopoUseCase;
use App\Service\Tenant\TenantContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Modal Configurações (menu superior, nomes das colunas, módulos do escritório, cores e contraste) e acesso guiado (spec menu-config-guia-m11-m12). Respostas JSON; o CSRF vem no
 * cabeçalho X-CSRF-Token (token 'ajax' do base). Vale só para a pessoa logada, no escritório da sessão.
 */
#[Route('/perfil/configuracoes', name: 'perfil_configuracoes')]
final class ConfiguracoesDoUsuarioController extends AbstractController
{
    public function __construct(
        private readonly GravarAtalhosDoTopoUseCase $gravarAtalhos,
        private readonly ObterAtalhosDoTopoUseCase $obterAtalhos,
        private readonly GravarEstadoDoGuiaUseCase $gravarGuia,
        private readonly GravarCoresEContrasteUseCase $gravarCores,
        private readonly GravarNomesDasColunasUseCase $gravarColunas,
        private readonly AlterarModulosDoEscritorioUseCase $alterarModulos,
        private readonly TenantContext $tenantContext,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    /** Corpo `{"atalhos": [{"k","on"}...] | null}`; `null` restaura o padrão. */
    #[Route('/atalhos', name: '_atalhos', methods: ['POST'])]
    public function atalhos(Request $request): JsonResponse
    {
        $recusa = $this->recusar($request);
        if ($recusa !== null) {
            return $recusa;
        }
        $tenant = $this->tenantContext->getCurrentTenant();
        \assert($tenant !== null);

        $dados = json_decode($request->getContent(), true);
        if (!is_array($dados) || !array_key_exists('atalhos', $dados)) {
            return $this->erro('perfil.configuracoes_usuario.erro_pedido', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        /** @var User $user */
        $user = $this->getUser();
        try {
            $this->gravarAtalhos->executar($tenant, $user, $dados['atalhos']);
        } catch (AtalhosDoTopoInvalidosException $e) {
            return $this->erro($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse(['ok' => true, 'atalhos' => $this->obterAtalhos->executar($tenant, $user)]);
    }

    /** Corpo: patch parcial `{nao?, fim?, fonte?}`. */
    #[Route('/guia', name: '_guia', methods: ['POST'])]
    public function guia(Request $request): JsonResponse
    {
        $recusa = $this->recusar($request);
        if ($recusa !== null) {
            return $recusa;
        }
        $tenant = $this->tenantContext->getCurrentTenant();
        \assert($tenant !== null);

        /** @var User $user */
        $user = $this->getUser();
        try {
            $estado = $this->gravarGuia->executar($tenant, $user, json_decode($request->getContent(), true));
        } catch (EstadoDoGuiaInvalidoException $e) {
            return $this->erro($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse(['ok' => true, 'guia' => $estado]);
    }

    /** Corpo: patch parcial `{cor?, dalt?}`; `null` volta ao padrão. */
    #[Route('/cores', name: '_cores', methods: ['POST'])]
    public function cores(Request $request): JsonResponse
    {
        $recusa = $this->recusar($request);
        if ($recusa !== null) {
            return $recusa;
        }
        $tenant = $this->tenantContext->getCurrentTenant();
        \assert($tenant !== null);

        $dados = json_decode($request->getContent(), true);
        if (!is_array($dados) || !array_key_exists('cores', $dados)) {
            return $this->erro('perfil.configuracoes_usuario.erro_pedido', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        /** @var User $user */
        $user = $this->getUser();
        try {
            $estado = $this->gravarCores->executar($tenant, $user, $dados['cores']);
        } catch (CoresEContrasteInvalidasException $e) {
            return $this->erro($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse(['ok' => true, 'cores' => $estado]);
    }

    /** Corpo `{"colunas": {coluna: nome} | null}`: o mapa inteiro; nome em branco ou `null` volta ao nome padrão. */
    #[Route('/colunas', name: '_colunas', methods: ['POST'])]
    public function colunas(Request $request): JsonResponse
    {
        $recusa = $this->recusar($request);
        if ($recusa !== null) {
            return $recusa;
        }
        $tenant = $this->tenantContext->getCurrentTenant();
        \assert($tenant !== null);

        $dados = json_decode($request->getContent(), true);
        if (!is_array($dados) || !array_key_exists('colunas', $dados)) {
            return $this->erro('perfil.configuracoes_usuario.erro_pedido', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        /** @var User $user */
        $user = $this->getUser();
        try {
            $nomes = $this->gravarColunas->executar($tenant, $user, $dados['colunas']);
        } catch (NomesDasColunasInvalidosException $e) {
            return $this->erro($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Objeto JSON mesmo vazio (`{}`), para o JS ler sempre do mesmo jeito.
        return new JsonResponse(['ok' => true, 'colunas' => (object) $nomes]);
    }

    /**
     * Módulos do escritório (vale para o escritório inteiro, não só para a pessoa). Corpo `{"modulo": "voto",
     * "ligado": false}` liga ou desliga um; `{"modulos": null}` religa todos (Restaurar padrão do primário).
     * Só o primário e o Master: outra pessoa recebe 403.
     */
    #[Route('/modulos', name: '_modulos', methods: ['POST'])]
    public function modulos(Request $request): JsonResponse
    {
        $recusa = $this->recusar($request);
        if ($recusa !== null) {
            return $recusa;
        }
        $tenant = $this->tenantContext->getCurrentTenant();
        \assert($tenant !== null);

        $dados = json_decode($request->getContent(), true);
        if (!is_array($dados) || (!array_key_exists('modulo', $dados) && !array_key_exists('modulos', $dados))) {
            return $this->erro('perfil.configuracoes_usuario.erro_pedido', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        /** @var User $user */
        $user = $this->getUser();
        try {
            $desligados = array_key_exists('modulo', $dados)
                ? $this->alterarModulos->alternar($tenant, $user, $dados['modulo'], $dados['ligado'] ?? null)
                : ($dados['modulos'] === null ? $this->alterarModulos->religarTodos($tenant, $user) : throw new ModuloDoEscritorioInvalidoException());
        } catch (SemPermissaoParaAlterarModulosException $e) {
            return $this->erro($e->getMessage(), Response::HTTP_FORBIDDEN);
        } catch (ModuloDoEscritorioInvalidoException $e) {
            return $this->erro($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse(['ok' => true, 'desligados' => $desligados]);
    }

    /** CSRF (403) e escritório na sessão (409): a resposta de recusa, ou null se pode seguir. */
    private function recusar(Request $request): ?JsonResponse
    {
        if (!$this->isCsrfTokenValid('ajax', (string) $request->headers->get('X-CSRF-Token'))) {
            return $this->erro('perfil.configuracoes_usuario.erro_token', Response::HTTP_FORBIDDEN);
        }
        if ($this->tenantContext->getCurrentTenant() === null) {
            return $this->erro('perfil.configuracoes_usuario.erro_sem_escritorio', Response::HTTP_CONFLICT);
        }

        return null;
    }

    private function erro(string $chave, int $status): JsonResponse
    {
        return new JsonResponse(['erro' => $this->tradutor->trans($chave)], $status);
    }
}
