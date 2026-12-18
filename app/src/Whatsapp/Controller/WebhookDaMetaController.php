<?php

declare(strict_types=1);

namespace App\Whatsapp\Controller;

use App\Shared\Http\RedeDoCliente;
use App\Whatsapp\Message\ProcessarAvisoDaMeta;
use App\Whatsapp\Webhook\AssinaturaDaMeta;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * O endereço que a Meta chama com as mensagens e os carimbos do WhatsApp de todos os escritórios (spec
 * whatsapp-api-oficial-1812.md, seção 3.1). Público e sem sessão: quem prova que o aviso é da Meta é a assinatura.
 *
 * GET: a verificação do cadastro do webhook (`hub.verify_token` contra `WHATSAPP_VERIFY_TOKEN`, devolve o
 * `hub.challenge`). POST: confere `X-Hub-Signature-256` sobre o corpo BRUTO antes de ler o JSON; assinatura errada é
 * 401 sem corpo. Assinatura certa: o corpo vai para a fila `whatsapp` e a resposta é 200 na hora (a Meta reenvia o que
 * demora). Quem separa por escritório, confere o número e grava é o worker.
 */
final class WebhookDaMetaController extends AbstractController
{
    /** O maior corpo aceito: os avisos da Meta têm poucos KB (a mídia vem por id, não no corpo). */
    private const LIMITE_DO_CORPO = 1024 * 1024;

    public function __construct(
        private readonly AssinaturaDaMeta $assinatura,
        private readonly MessageBusInterface $bus,
        private readonly RateLimiterFactoryInterface $webhookWhatsappLimiter,
        private readonly RateLimiterFactoryInterface $webhookWhatsappVerificacaoLimiter,
    ) {
    }

    #[Route('/api/webhooks/whatsapp-meta', name: 'whatsapp_webhook_verificar', methods: ['GET'])]
    public function verificar(Request $request): Response
    {
        // Acima do limite por IP: 429 antes de comparar o token. A Meta só chama este GET ao cadastrar o webhook; o
        // limite trava o chute do token de verificação.
        if (!$this->webhookWhatsappVerificacaoLimiter->create(RedeDoCliente::chaveDoPedido($request))->consume()->isAccepted()) {
            return new Response('', Response::HTTP_TOO_MANY_REQUESTS);
        }
        $token = (string) $request->query->get('hub_verify_token', '');
        if ('subscribe' !== $request->query->get('hub_mode') || !$this->assinatura->tokenDeVerificacaoConfere($token)) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }

        return new Response(mb_substr((string) $request->query->get('hub_challenge', ''), 0, 200), Response::HTTP_OK, [
            'Content-Type' => 'text/plain; charset=UTF-8',
        ]);
    }

    #[Route('/api/webhooks/whatsapp-meta', name: 'whatsapp_webhook_receber', methods: ['POST'])]
    public function receber(Request $request): Response
    {
        // Acima do limite por IP: 429 sem ler nem enfileirar. A Meta reenvia o que não recebeu 200 (por até 7 dias),
        // então o aviso legítimo não se perde; um laço contra a rota não chega nem à conta da assinatura.
        if (!$this->webhookWhatsappLimiter->create(RedeDoCliente::chaveDoPedido($request))->consume()->isAccepted()) {
            return new Response('', Response::HTTP_TOO_MANY_REQUESTS);
        }
        $corpo = $request->getContent();
        if (\strlen($corpo) > self::LIMITE_DO_CORPO
            || !$this->assinatura->confere($corpo, $request->headers->get('X-Hub-Signature-256'))) {
            return new Response('', Response::HTTP_UNAUTHORIZED);
        }

        $this->bus->dispatch(new ProcessarAvisoDaMeta($corpo));

        return new Response('', Response::HTTP_OK);
    }
}
