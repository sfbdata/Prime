<?php

declare(strict_types=1);

namespace App\Metricas\Controller;

use App\Metricas\UseCase\RegistrarMetricaUseCase;
use App\Shared\Http\RedeDoCliente;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Recebe uma contagem do public/js/metricas.js (spec docs/specs/metricas-e-consentimento-login-v137.md §3).
 *
 * Pública de propósito (o login e as páginas de vagas também contam), sem CSRF (o `sendBeacon` não leva cabeçalho) e
 * sem sessão. A liberação de verdade é a entrada `PUBLIC_ACCESS` no security.yaml. O corpo é JSON `{tipo, chave}` e
 * aceita `text/plain` (é como o `sendBeacon` manda). Resposta 204 sempre, mesmo ao descartar lixo; 429 acima do limite
 * por IP, sem gravar nada.
 */
final class RegistrarMetricaController extends AbstractController
{
    public function __construct(
        private readonly RateLimiterFactoryInterface $metricasPublicasLimiter,
    ) {
    }

    #[Route('/metricas', name: 'metricas_registrar', methods: ['POST'])]
    public function __invoke(Request $request, RegistrarMetricaUseCase $useCase): Response
    {
        if (!$this->metricasPublicasLimiter->create(RedeDoCliente::chaveDoPedido($request))->consume()->isAccepted()) {
            return new Response('', Response::HTTP_TOO_MANY_REQUESTS);
        }
        // O corpo legítimo tem poucas dezenas de bytes; acima de 2 KB nem é lido.
        $conteudo = $request->getContent();
        $corpo = \strlen($conteudo) <= 2048 ? json_decode($conteudo, true) : null;
        if (\is_array($corpo)) {
            $tipo = $corpo['tipo'] ?? null;
            $chave = $corpo['chave'] ?? null;
            $useCase->executar(\is_string($tipo) ? $tipo : null, \is_string($chave) ? $chave : null);
        }

        return new Response('', Response::HTTP_NO_CONTENT);
    }
}
