<?php

declare(strict_types=1);

namespace App\Profile\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * As recusas comuns das rotas JSON do modal Configurações: CSRF 'ajax' no cabeçalho X-CSRF-Token (403) e escritório
 * na sessão (409). Quem usa tem `$tenantContext` (TenantContext) e `$tradutor` (TranslatorInterface) e estende o
 * AbstractController. Saiu do ConfiguracoesDoUsuarioController sem mudar nada, para a seção INTEGRAÇÕES
 * ({@see \App\Integracao\Controller\IntegracaoFinblueController}) recusar do mesmo jeito.
 */
trait RecusaDoModalDeConfiguracoes
{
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
