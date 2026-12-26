<?php

declare(strict_types=1);

namespace App\Whatsapp\Controller;

use App\Entity\Auth\User;
use App\Inteligencia\Exception\AceiteDesatualizadoException;
use App\Inteligencia\Exception\InteligenciaIndisponivelException;
use App\Inteligencia\Exception\MuitasSolicitacoesException;
use App\Inteligencia\Exception\PerguntaEmAndamentoException;
use App\Inteligencia\Exception\PerguntaInvalidaException;
use App\Inteligencia\Exception\PerguntaSobreConversaFalhouException;
use App\Service\Tenant\TenantContext;
use App\Whatsapp\Exception\ConversaComSegredoDeJustica;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\WhatsappForaDoAlcance;
use App\Whatsapp\UseCase\PerguntarAIaSobreAConversaUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Perguntar ao Claude" na conversa aberta da central (PR 2.7, spec whatsapp-api-oficial-1812, B12). JSON, com o token
 * CSRF da central. O botão entra com a tela (desenho 22); a rota já responde.
 *
 * As travas do WhatsApp (chave, liberação, módulo e a B5, sem passe de Master) e a visibilidade da conversa (B4) ficam no
 * UseCase, que as confere com o escritório explícito; aqui só a sessão, o CSRF e a tradução das recusas em status.
 *
 * `pergunta` e `_token` que não são texto (um JSON com lista ou objeto no lugar) respondem 422 antes de tudo (auditoria
 * de 18/12/2026, B13): a conversão para texto daria "Array to string conversion" e 500.
 *
 * A tela que vier a mostrar a `resposta` e os `pontos` desta rota (o botão ainda não existe) tem de pô-los com
 * `textContent`, nunca com `innerHTML`: são texto do modelo de I.A., que leu mensagens escritas pelo cliente (B14).
 */
#[Route('/whatsapp/central')]
final class PerguntaAIaDoWhatsappController extends AbstractController
{
    /** O motivo da recusa de `pergunta` ou `_token` que não são texto (B13). */
    public const ENTRADA_INVALIDA = 'entrada_invalida';

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly RateLimiterFactoryInterface $inteligenciaSolicitarLimiter,
    ) {
    }

    #[Route('/conversas/{id}/ia', name: 'whatsapp_central_ia_perguntar', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function perguntar(int $id, Request $request, PerguntarAIaSobreAConversaUseCase $perguntar): JsonResponse
    {
        $usuario = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();
        if (!$usuario instanceof User || null === $tenant) {
            throw $this->createAccessDeniedException();
        }
        $corpo = self::corpo($request);
        if (null === $corpo) {
            return self::recusa(self::ENTRADA_INVALIDA, 'Pedido inválido. Recarregue a página e tente de novo.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if (!$this->isCsrfTokenValid(CentralDoWhatsappController::CSRF, $corpo['_token'] ?? '')) {
            return self::recusa('sessao_expirada', 'Sua sessão expirou. Recarregue a página.', Response::HTTP_FORBIDDEN);
        }

        try {
            $resposta = $perguntar->executar($usuario, $tenant, $id, $corpo['pergunta'] ?? '', $this->limitadorDe($usuario));
        } catch (\Throwable $e) {
            return self::recusaDe($e);
        }

        return new JsonResponse(['ok' => true] + $resposta->jsonSerialize());
    }

    /** O limitador dos pedidos à IA, por pessoa (o mesmo do Push, dos comandos e da aba "Perguntar"). */
    private function limitadorDe(User $usuario): callable
    {
        $limitador = $this->inteligenciaSolicitarLimiter->create((string) $usuario->getId());

        return static function () use ($limitador): void {
            if (!$limitador->consume()->isAccepted()) {
                throw new MuitasSolicitacoesException();
            }
        };
    }

    private static function recusaDe(\Throwable $e): JsonResponse
    {
        return match (true) {
            $e instanceof WhatsappForaDoAlcance => self::recusa('whatsapp_fora_do_alcance', $e->getMessage(), Response::HTTP_FORBIDDEN),
            $e instanceof ConversaNaoEncontrada => self::recusa('conversa_nao_encontrada', $e->getMessage(), Response::HTTP_NOT_FOUND),
            $e instanceof ConversaComSegredoDeJustica => self::recusa(ConversaComSegredoDeJustica::MOTIVO, $e->getMessage(), Response::HTTP_CONFLICT),
            $e instanceof PerguntaInvalidaException => self::recusa($e->motivo(), $e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY),
            $e instanceof InteligenciaIndisponivelException => self::recusa(
                $e->motivo->codigoDaRecusa(),
                $e->motivo->mensagem(),
                $e->motivo->ehLimiteDeCota() ? Response::HTTP_TOO_MANY_REQUESTS : Response::HTTP_CONFLICT,
            ),
            $e instanceof AceiteDesatualizadoException,
            $e instanceof PerguntaEmAndamentoException => self::recusa($e->motivo(), $e->getMessage(), Response::HTTP_CONFLICT),
            $e instanceof MuitasSolicitacoesException => self::recusa('muitas_solicitacoes', 'Muitos pedidos em sequência. Aguarde um instante.', Response::HTTP_TOO_MANY_REQUESTS),
            $e instanceof PerguntaSobreConversaFalhouException => self::recusa('ia_sem_resposta', $e->getMessage(), Response::HTTP_BAD_GATEWAY),
            default => throw $e,
        };
    }

    private static function recusa(string $motivo, string $mensagem, int $status): JsonResponse
    {
        return new JsonResponse(['ok' => false, 'motivo' => $motivo, 'erro' => $mensagem], $status);
    }

    /**
     * O token e a pergunta do corpo do POST (JSON ou formulário); `null` quando um dos dois veio sem ser texto (B13).
     *
     * @return array{_token?: string, pergunta?: string}|null
     */
    private static function corpo(Request $request): ?array
    {
        try {
            $corpo = $request->toArray();
        } catch (\Throwable) {
            $corpo = $request->request->all();
        }
        $lido = [];
        foreach (['_token', 'pergunta'] as $campo) {
            if (!\array_key_exists($campo, $corpo)) {
                continue;
            }
            if (!\is_string($corpo[$campo])) {
                return null;
            }
            $lido[$campo] = $corpo[$campo];
        }

        return $lido;
    }
}
