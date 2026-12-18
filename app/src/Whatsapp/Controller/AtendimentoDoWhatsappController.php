<?php

declare(strict_types=1);

namespace App\Whatsapp\Controller;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use App\Whatsapp\DTO\EtiquetaOutput;
use App\Whatsapp\DTO\MembroDaEquipeOutput;
use App\Whatsapp\DTO\RespostaRapidaOutput;
use App\Whatsapp\Enum\AcaoNaConversa;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\DadoInvalidoNoWhatsappException;
use App\Whatsapp\Exception\AtendimentoDeOutraPessoaException;
use App\Whatsapp\Exception\ConversaJaAssumida;
use App\Whatsapp\Exception\EtiquetaCriadaAoMesmoTempoException;
use App\Whatsapp\Exception\ItemNaoEncontradoNoWhatsapp;
use App\Whatsapp\Exception\SoOPrimarioEditaException;
use App\Whatsapp\Service\LiberacaoDoWhatsappNoEscritorio;
use App\Whatsapp\Service\MasterNaoLeConversas;
use App\Whatsapp\UseCase\AgirNaConversaUseCase;
use App\Whatsapp\UseCase\CriarEtiquetaUseCase;
use App\Whatsapp\UseCase\CriarRespostaRapidaUseCase;
use App\Whatsapp\UseCase\EditarRespostaRapidaUseCase;
use App\Whatsapp\UseCase\ExcluirRespostaRapidaUseCase;
use App\Whatsapp\UseCase\ListarEquipeDoWhatsappUseCase;
use App\Whatsapp\UseCase\ListarEtiquetasUseCase;
use App\Whatsapp\UseCase\ListarRespostasRapidasUseCase;
use App\Whatsapp\UseCase\MarcarEtiquetaNaConversaUseCase;
use App\Whatsapp\UseCase\MarcarTodasComoLidasUseCase;
use App\Whatsapp\UseCase\TransferirConversaUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Atendimento da central de WhatsApp, PR 2.3 (spec docs/specs/whatsapp-api-oficial-1812.md, §4.3, §5, B4, B5 e B9): as
 * ações do botão direito da conversa e da engrenagem, as etiquetas, as respostas rápidas e a equipe do "Transferir
 * atendimento". Só JSON, para a tela da central (que chega no PR 2.2).
 *
 * Travas, na ordem: a chave `whatsapp` do Master (guarda de rota), o módulo `whatsapp`, a liberação do escritório e a
 * guarda da B5 (o Master da plataforma sem vínculo de membro não entra em nada do atendimento); depois, nas mutações, o
 * CSRF `whatsapp_central` no cabeçalho `X-CSRF-Token`. A visibilidade da conversa (B4) e o "só o primário edita" (B9)
 * ficam nos casos de uso. Respostas: 200 com o estado novo; 403 (`{ok: false, erro}`) para CSRF e "só o primário"; 404
 * para conversa, etiqueta ou resposta que não existe ou que a pessoa não vê; 409 para a etiqueta criada por outra pessoa
 * no mesmo instante; 422 para dado inválido, com o texto do catálogo.
 */
#[Route('/whatsapp')]
final class AtendimentoDoWhatsappController extends AbstractController
{
    public const CSRF = 'whatsapp_central';
    private const MODULO = 'whatsapp';

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly PermissionChecker $permissionChecker,
        private readonly LiberacaoDoWhatsappNoEscritorio $liberacao,
        private readonly MasterNaoLeConversas $masterNaoLeConversas,
        private readonly TranslatorInterface $tradutor,
        private readonly AgirNaConversaUseCase $agir,
        private readonly TransferirConversaUseCase $transferir,
        private readonly MarcarEtiquetaNaConversaUseCase $marcarEtiqueta,
        private readonly MarcarTodasComoLidasUseCase $marcarTodasComoLidas,
        private readonly ListarEtiquetasUseCase $listarEtiquetas,
        private readonly CriarEtiquetaUseCase $criarEtiqueta,
        private readonly ListarRespostasRapidasUseCase $listarRespostas,
        private readonly CriarRespostaRapidaUseCase $criarResposta,
        private readonly EditarRespostaRapidaUseCase $editarResposta,
        private readonly ExcluirRespostaRapidaUseCase $excluirResposta,
        private readonly ListarEquipeDoWhatsappUseCase $listarEquipe,
    ) {
    }

    /** O botão direito da conversa: fixar, lida, não lida, assumir, deixar sem responsável, finalizar, reabrir, arquivar. */
    #[Route('/conversas/{id}/{acao}', name: 'whatsapp_conversa_acao', requirements: ['id' => '\d+', 'acao' => AcaoNaConversa::ROTA], methods: ['POST'])]
    public function acao(Request $request, int $id, string $acao): JsonResponse
    {
        return $this->mutacao($request, fn (User $u, Tenant $t): array => [
            'conversa' => $this->agir->executar($u, $t, $id, AcaoNaConversa::from($acao))->paraJson(),
        ]);
    }

    /** "Transferir atendimento": `usuarioId` de quem recebe (a lista vem de GET /whatsapp/equipe). */
    #[Route('/conversas/{id}/transferir', name: 'whatsapp_conversa_transferir', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function transferir(Request $request, int $id): JsonResponse
    {
        $dados = self::dados($request);

        return $this->mutacao($request, fn (User $u, Tenant $t): array => [
            'conversa' => $this->transferir->executar($u, $t, $id, self::inteiro($dados, 'usuarioId'))->paraJson(),
        ]);
    }

    /** "Etiquetas da conversa": `etiquetaId` e `marcar` (verdadeiro marca, falso desmarca). */
    #[Route('/conversas/{id}/etiquetas', name: 'whatsapp_conversa_etiquetas', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function etiquetarConversa(Request $request, int $id): JsonResponse
    {
        $dados = self::dados($request);
        $marca = filter_var($dados['marcar'] ?? false, \FILTER_VALIDATE_BOOL);

        return $this->mutacao($request, fn (User $u, Tenant $t): array => [
            'conversa' => $this->marcarEtiqueta->executar($u, $t, $id, self::inteiro($dados, 'etiquetaId'), $marca)->paraJson(),
        ]);
    }

    /** "Marcar todas como lidas" (engrenagem): só as conversas que a pessoa vê. */
    #[Route('/conversas/lidas', name: 'whatsapp_conversas_lidas', methods: ['POST'])]
    public function marcarTodasComoLidas(Request $request): JsonResponse
    {
        return $this->mutacao($request, fn (User $u, Tenant $t): array => ['marcadas' => $this->marcarTodasComoLidas->executar($u, $t)]);
    }

    #[Route('/etiquetas', name: 'whatsapp_etiquetas', methods: ['GET'])]
    public function etiquetas(): JsonResponse
    {
        [, $tenant] = $this->assertAcesso();

        return new JsonResponse(['ok' => true, 'etiquetas' => array_map(static fn (EtiquetaOutput $e): array => $e->paraJson(), $this->listarEtiquetas->executar($tenant))]);
    }

    /** "+ Criar etiqueta": `nome`. Nome que já existe devolve a etiqueta que já existe. */
    #[Route('/etiquetas', name: 'whatsapp_etiqueta_criar', methods: ['POST'])]
    public function criarEtiqueta(Request $request): JsonResponse
    {
        $nome = self::texto(self::dados($request), 'nome');

        return $this->mutacao($request, fn (User $u, Tenant $t): array => ['etiqueta' => $this->criarEtiqueta->executar($u, $t, $nome)->paraJson()]);
    }

    #[Route('/respostas-rapidas', name: 'whatsapp_respostas_rapidas', methods: ['GET'])]
    public function respostasRapidas(): JsonResponse
    {
        [, $tenant] = $this->assertAcesso();

        return new JsonResponse(['ok' => true, 'respostas' => array_map(static fn (RespostaRapidaOutput $r): array => $r->paraJson(), $this->listarRespostas->executar($tenant))]);
    }

    /** Criar resposta rápida (só o primário): `atalho`, `titulo` e `texto`. */
    #[Route('/respostas-rapidas', name: 'whatsapp_resposta_rapida_criar', methods: ['POST'])]
    public function criarRespostaRapida(Request $request): JsonResponse
    {
        $d = self::dados($request);

        return $this->mutacao($request, fn (User $u, Tenant $t): array => [
            'resposta' => $this->criarResposta->executar($u, $t, self::texto($d, 'atalho'), self::texto($d, 'titulo'), self::texto($d, 'texto'))->paraJson(),
        ]);
    }

    /** Editar resposta rápida (só o primário): `atalho`, `titulo` e `texto`. */
    #[Route('/respostas-rapidas/{id}', name: 'whatsapp_resposta_rapida_editar', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function editarRespostaRapida(Request $request, int $id): JsonResponse
    {
        $d = self::dados($request);

        return $this->mutacao($request, fn (User $u, Tenant $t): array => [
            'resposta' => $this->editarResposta->executar($u, $t, $id, self::texto($d, 'atalho'), self::texto($d, 'titulo'), self::texto($d, 'texto'))->paraJson(),
        ]);
    }

    /** Excluir resposta rápida (só o primário). */
    #[Route('/respostas-rapidas/{id}/excluir', name: 'whatsapp_resposta_rapida_excluir', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function excluirRespostaRapida(Request $request, int $id): JsonResponse
    {
        return $this->mutacao($request, function (User $u, Tenant $t) use ($id): array {
            $this->excluirResposta->executar($u, $t, $id);

            return [];
        });
    }

    /** Quem pode receber a conversa no modal "Transferir atendimento": id e nome. */
    #[Route('/equipe', name: 'whatsapp_equipe', methods: ['GET'])]
    public function equipe(): JsonResponse
    {
        [, $tenant] = $this->assertAcesso();

        return new JsonResponse(['ok' => true, 'equipe' => array_map(static fn (MembroDaEquipeOutput $m): array => $m->paraJson(), $this->listarEquipe->executar($tenant))]);
    }

    /**
     * As travas, o CSRF e a tradução das recusas, iguais para toda mutação. A ação devolve o que vai no JSON além do
     * `ok`.
     *
     * @param callable(User, Tenant): array<string, mixed> $acao
     */
    private function mutacao(Request $request, callable $acao): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();
        if (!$this->isCsrfTokenValid(self::CSRF, (string) $request->headers->get('X-CSRF-Token'))) {
            return $this->recusa('whatsapp.recusa.sessao_expirada', Response::HTTP_FORBIDDEN);
        }
        try {
            return new JsonResponse(['ok' => true] + $acao($usuario, $tenant));
        } catch (ConversaNaoEncontrada|ItemNaoEncontradoNoWhatsapp) {
            return $this->recusa('whatsapp.recusa.nao_encontrado', Response::HTTP_NOT_FOUND);
        } catch (SoOPrimarioEditaException|AtendimentoDeOutraPessoaException $e) {
            return $this->recusa($e->getMessage(), Response::HTTP_FORBIDDEN);
        } catch (EtiquetaCriadaAoMesmoTempoException $e) {
            return $this->recusa($e->getMessage(), Response::HTTP_CONFLICT);
        } catch (ConversaJaAssumida) {
            return $this->recusa('whatsapp.recusa.ja_assumida', Response::HTTP_CONFLICT);
        } catch (DadoInvalidoNoWhatsappException $e) {
            return $this->recusa($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    private function recusa(string $chave, int $status): JsonResponse
    {
        return new JsonResponse(['ok' => false, 'erro' => $this->tradutor->trans($chave)], $status);
    }

    /**
     * O corpo do pedido: JSON (o `fetch` da central) ou formulário.
     *
     * @return array<string, mixed>
     */
    private static function dados(Request $request): array
    {
        if ('json' === $request->getContentTypeFormat()) {
            $json = json_decode($request->getContent(), true);

            return \is_array($json) ? $json : [];
        }

        return $request->request->all();
    }

    /** @param array<string, mixed> $dados */
    private static function texto(array $dados, string $campo): string
    {
        return \is_scalar($dados[$campo] ?? null) ? (string) $dados[$campo] : '';
    }

    /** @param array<string, mixed> $dados */
    private static function inteiro(array $dados, string $campo): int
    {
        return \is_numeric($dados[$campo] ?? null) ? (int) $dados[$campo] : 0;
    }

    /**
     * As travas do WhatsappController (módulo e liberação) e a da B5: o Master da plataforma sem vínculo de membro do
     * escritório recebe 403 em tudo do atendimento.
     *
     * @return array{User, Tenant}
     */
    private function assertAcesso(): array
    {
        $usuario = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();
        if (!$usuario instanceof User || $tenant === null || !$this->permissionChecker->canAccessModule($usuario, $tenant, self::MODULO)) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->liberacao->liberadoParaOUsuarioAtual()) {
            throw $this->createAccessDeniedException($this->tradutor->trans('whatsapp.recusa.nao_liberado'));
        }
        $this->masterNaoLeConversas->exigirQueNaoSejaSoMaster($usuario, $tenant);

        return [$usuario, $tenant];
    }
}
