<?php

declare(strict_types=1);

namespace App\Master\Controller;

use App\Entity\Auth\User;
use App\Whatsapp\DTO\EscritorioNaLiberacaoDoWhatsappOutput;
use App\Whatsapp\Exception\EscritorioNaoEncontradoException;
use App\Whatsapp\UseCase\AlterarLiberacaoDoWhatsappParaTodosUseCase;
use App\Whatsapp\UseCase\AlterarLiberacaoDoWhatsappUseCase;
use App\Whatsapp\UseCase\ObterLiberacoesDoWhatsappUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Aba "WhatsApp" do Painel do Master (spec docs/specs/whatsapp-api-oficial-1812.md, A17): o Master libera o WhatsApp
 * por escritório. Segue o molde da aba "Voto": a rota e a guarda são do painel; as regras moram nos UseCases do
 * domínio Whatsapp, que conferem o Master de novo.
 *
 * JSON. O POST leva o token CSRF `master_whatsapp` no header `X-CSRF-Token` e responde o mesmo corpo do GET, já com o
 * estado novo; recusa em 422 com `{erro}` (403 no CSRF, 404 no escritório que não existe ou não está ativo).
 */
#[IsGranted('ROLE_SUPER_ADMIN')]
final class WhatsappDoMasterController extends AbstractController
{
    public const TOKEN = 'master_whatsapp';

    public function __construct(
        private readonly ObterLiberacoesDoWhatsappUseCase $liberacoes,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    #[Route('/master/whatsapp', name: 'master_whatsapp_dados', methods: ['GET'])]
    public function dados(): JsonResponse
    {
        return $this->json($this->estado());
    }

    /** Uma linha da grade. Corpo `{liberado: bool}`; outro tipo é 422. */
    #[Route('/master/whatsapp/escritorios/{tenantId}', name: 'master_whatsapp_escritorio', requirements: ['tenantId' => '\d+'], methods: ['POST'])]
    public function escritorio(int $tenantId, Request $request, AlterarLiberacaoDoWhatsappUseCase $alterar): JsonResponse
    {
        $liberado = $this->liberadoDoCorpo($request);
        if ($liberado instanceof JsonResponse) {
            return $liberado;
        }
        try {
            $alterar->executar($tenantId, $liberado, $this->master());
        } catch (EscritorioNaoEncontradoException) {
            return $this->recusa('master.whatsapp.recusa.escritorio_nao_encontrado', Response::HTTP_NOT_FOUND);
        }

        return $this->json($this->estado());
    }

    /** Todos os escritórios ativos de uma vez. Corpo `{liberado: bool}`; a resposta é a grade nova mais `alterados`. */
    #[Route('/master/whatsapp/todos', name: 'master_whatsapp_todos', methods: ['POST'])]
    public function todos(Request $request, AlterarLiberacaoDoWhatsappParaTodosUseCase $alterar): JsonResponse
    {
        $liberado = $this->liberadoDoCorpo($request);
        if ($liberado instanceof JsonResponse) {
            return $liberado;
        }
        $alterados = $alterar->executar($liberado, $this->master());

        return $this->json($this->estado() + ['alterados' => $alterados]);
    }

    /** O `liberado` do corpo, ou a recusa pronta (403 no CSRF, 422 se não for booleano). */
    private function liberadoDoCorpo(Request $request): bool|JsonResponse
    {
        if (!$this->isCsrfTokenValid(self::TOKEN, (string) $request->headers->get('X-CSRF-Token', ''))) {
            return $this->recusa('master.whatsapp.recusa.token_invalido', Response::HTTP_FORBIDDEN);
        }
        $liberado = self::corpo($request)['liberado'] ?? null;
        if (!is_bool($liberado)) {
            return $this->recusa('master.whatsapp.recusa.informe_liberado', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $liberado;
    }

    /** @return array{escritorios: list<array{tenantId: int, nome: string, liberado: bool}>} */
    private function estado(): array
    {
        return [
            'escritorios' => array_map(static fn (EscritorioNaLiberacaoDoWhatsappOutput $e): array => [
                'tenantId' => $e->tenantId,
                'nome' => $e->nome,
                'liberado' => $e->liberado,
            ], $this->liberacoes->executar($this->master())),
        ];
    }

    private function recusa(string $chave, int $status): JsonResponse
    {
        return $this->json(['erro' => $this->tradutor->trans($chave)], $status);
    }

    private function master(): User
    {
        $usuario = $this->getUser();
        if (!$usuario instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $usuario;
    }

    /** @return array<mixed> */
    private static function corpo(Request $request): array
    {
        try {
            $dados = json_decode($request->getContent(), true, 8, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($dados) ? $dados : [];
    }
}
