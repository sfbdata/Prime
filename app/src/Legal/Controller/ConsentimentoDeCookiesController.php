<?php

declare(strict_types=1);

namespace App\Legal\Controller;

use App\Entity\Auth\User;
use App\Legal\DTO\RegistrarConsentimentoInput;
use App\Legal\UseCase\RegistrarConsentimentoDeCookiesUseCase;
use App\Shared\Http\RedeDoCliente;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Recebe a escolha de cookies do public/js/cookies.js (spec docs/specs/metricas-e-consentimento-login-v137.md §3).
 * Pública de propósito (o aviso aparece no login e nas vagas, antes de qualquer conta); com sessão, grava o usuário.
 * Sem CSRF: só acrescenta um registro de auditoria da própria escolha, e não há o que forjar de útil. Responde 204 mesmo
 * ao descartar lixo; 429 acima do limite por IP.
 */
final class ConsentimentoDeCookiesController extends AbstractController
{
    public function __construct(
        private readonly RateLimiterFactoryInterface $consentimentoCookiesLimiter,
    ) {
    }

    #[Route('/cookies/consentimento', name: 'legal_cookies_consentimento', methods: ['POST'])]
    public function __invoke(Request $request, RegistrarConsentimentoDeCookiesUseCase $useCase): Response
    {
        if (!$this->consentimentoCookiesLimiter->create(RedeDoCliente::chaveDoPedido($request))->consume()->isAccepted()) {
            return new Response('', Response::HTTP_TOO_MANY_REQUESTS);
        }
        // O corpo legítimo tem poucas dezenas de bytes; acima de 2 KB nem é lido.
        $conteudo = $request->getContent();
        $corpo = \strlen($conteudo) <= 2048 ? json_decode($conteudo, true) : null;
        if (\is_array($corpo)) {
            $usuario = $this->getUser();
            $useCase->executar(RegistrarConsentimentoInput::doCorpo($corpo), $usuario instanceof User ? $usuario : null);
        }

        return new Response('', Response::HTTP_NO_CONTENT);
    }
}
