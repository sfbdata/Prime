<?php

declare(strict_types=1);

namespace App\Indicacao\Controller;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Indicacao\Exception\IndicacaoRecusada;
use App\Indicacao\UseCase\CancelarConviteDeAmigoUseCase;
use App\Indicacao\UseCase\LimparConvitesDeAmigosUseCase;
use App\Indicacao\UseCase\ObterConvitesDeAmigosUseCase;
use App\Indicacao\UseCase\ObterMinhasIndicacoesUseCase;
use App\Indicacao\UseCase\ReenviarConviteDeAmigoUseCase;
use App\Master\Service\RecursosDoSistema;
use App\Service\Tenant\TenantContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Tela "Convidar Amigos" (desenho 19 VS 30.11.26, pedido M7.2): indicar o BlueJus por e-mail ou pelo link e cuidar
 * dos convites enviados (reenviar, cancelar, limpar da lista). É a página da mesma indicação da janela "Indicar o
 * BlueJus" (dado da pessoa, sem tenant): o envio e a cópia do link vão às rotas JSON do {@see IndicacaoController}.
 * As ações da lista também são JSON, com o mesmo token CSRF no header `X-CSRF-Token`; recusa volta 422 com `mensagem`.
 *
 * Com o recurso "indique" desligado pelo Master, a tela e as ações somem (404) para quem não é Master, como o item do menu.
 */
final class ConvidarAmigosController extends AbstractController
{
    public function __construct(
        private readonly RecursosDoSistema $recursos,
        private readonly TenantContext $tenantContext,
    ) {
    }

    #[Route('/indicacao/amigos', name: 'indicacao_convidar_amigos', methods: ['GET'])]
    public function index(ObterMinhasIndicacoesUseCase $minhas, ObterConvitesDeAmigosUseCase $convites): Response
    {
        $user = $this->usuario();

        return $this->render('indicacao/convidar_amigos.html.twig', [
            'indicacao' => $minhas->executar($user),
            'lista' => $convites->executar($user),
        ]);
    }

    #[Route('/indicacao/amigos/{id}/reenviar', name: 'indicacao_amigos_reenviar', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function reenviar(int $id, Request $request, ReenviarConviteDeAmigoUseCase $reenviar): JsonResponse
    {
        return $this->responder($request, fn (User $user): string => $reenviar->executar($id, $user, $this->escritorioAtual()));
    }

    #[Route('/indicacao/amigos/{id}/cancelar', name: 'indicacao_amigos_cancelar', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function cancelar(int $id, Request $request, CancelarConviteDeAmigoUseCase $cancelar): JsonResponse
    {
        return $this->responder($request, fn (User $user): string => $cancelar->executar($id, $user));
    }

    #[Route('/indicacao/amigos/limpar', name: 'indicacao_amigos_limpar', methods: ['POST'])]
    public function limpar(Request $request, LimparConvitesDeAmigosUseCase $limpar): JsonResponse
    {
        $corpo = json_decode($request->getContent(), true);
        $ids = is_array($corpo) && is_array($corpo['ids'] ?? null) ? $corpo['ids'] : [];
        $ids = array_values(array_map('intval', array_filter($ids, static fn (mixed $v): bool => is_int($v) || (is_string($v) && ctype_digit($v)))));

        return $this->responder($request, fn (User $user): string => $limpar->executar($ids, $user));
    }

    /** @param \Closure(User): string $acao */
    private function responder(Request $request, \Closure $acao): JsonResponse
    {
        $user = $this->usuario();
        if (!$this->isCsrfTokenValid(IndicacaoController::TOKEN, (string) $request->headers->get('X-CSRF-Token', ''))) {
            return $this->json(['mensagem' => 'Token CSRF inválido. Recarregue a página.'], Response::HTTP_FORBIDDEN);
        }
        try {
            return $this->json(['ok' => true, 'mensagem' => $acao($user)]);
        } catch (IndicacaoRecusada $e) {
            return $this->json(['ok' => false, 'mensagem' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /** O escritório da sessão, só com vínculo ativo (como no {@see IndicacaoController}). */
    private function escritorioAtual(): ?Tenant
    {
        $vinculo = $this->tenantContext->getCurrentUserTenant();
        if ($vinculo === null || !$vinculo->isActive() || $vinculo->getTenant()->isActive() !== true) {
            return null;
        }

        return $vinculo->getTenant();
    }

    /** Quem está logado, com o recurso "indique" visível. */
    private function usuario(): User
    {
        if (!$this->recursos->visivel('indique')) {
            throw $this->createNotFoundException();
        }
        $user = $this->getUser();

        return $user instanceof User ? $user : throw $this->createAccessDeniedException();
    }
}
