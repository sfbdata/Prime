<?php

declare(strict_types=1);

namespace App\Whatsapp\Controller;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use App\Shared\Http\EntregaDeArquivo;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\ConversaJaAssumida;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\EnvioRecusado;
use App\Whatsapp\Service\ApresentacaoDaCentral;
use App\Whatsapp\Service\LiberacaoDoWhatsappNoEscritorio;
use App\Whatsapp\Service\MasterNaoLeConversas;
use App\Whatsapp\Service\VerComoColaborador;
use App\Whatsapp\UseCase\AbrirConversaDaCentralUseCase;
use App\Whatsapp\UseCase\EnviarMensagemDeSegurancaUseCase;
use App\Whatsapp\UseCase\EscreverNotaInternaUseCase;
use App\Whatsapp\UseCase\ListarConversasDaCentralUseCase;
use App\Whatsapp\UseCase\MarcarConversaLidaUseCase;
use App\Whatsapp\UseCase\ObterAnexoDaCentralUseCase;
use App\Whatsapp\UseCase\ResponderConversaUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A central de atendimento do WhatsApp (PR 2.2, spec whatsapp-api-oficial-1812 §5): a lista ao vivo, a conversa
 * aberta, responder na janela, nota interna, marcar lida e o anexo. Tudo em JSON para `public/js/whatsapp/central.js`.
 *
 * Cada rota passa pelas três travas da tela (chave do Master, liberação do escritório e `modules.whatsapp.view`) e
 * pela guarda da B5 ({@see MasterNaoLeConversas}): o Master que não é membro do escritório recebe 403.
 *
 * A lista, a conversa e o anexo mostram o que vê o colaborador escolhido no "Ver como colaborador" do primário (F41,
 * {@see VerComoColaborador}); as travas acima valem sempre para quem está logado.
 */
#[Route('/whatsapp/central')]
final class CentralDoWhatsappController extends AbstractController
{
    private const MODULO = 'whatsapp';
    public const CSRF = 'whatsapp_central';

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly PermissionChecker $permissionChecker,
        private readonly LiberacaoDoWhatsappNoEscritorio $liberacao,
        private readonly MasterNaoLeConversas $masterNaoLe,
        private readonly TranslatorInterface $tradutor,
        private readonly RateLimiterFactoryInterface $whatsappResponderLimiter,
    ) {
    }

    #[Route('/conversas', name: 'whatsapp_central_conversas', methods: ['GET'])]
    public function conversas(Request $request, ListarConversasDaCentralUseCase $listar, VerComoColaborador $verComo): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();
        $usuario = $verComo->quemVe($usuario, $tenant);

        return new JsonResponse($listar->executar($usuario, $tenant, mb_substr($request->query->getString('busca'), 0, ListarConversasDaCentralUseCase::TAMANHO_DA_BUSCA), $request->query->getBoolean('arquivadas')));
    }

    #[Route('/conversas/{id}', name: 'whatsapp_central_conversa', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function conversa(int $id, AbrirConversaDaCentralUseCase $abrir, VerComoColaborador $verComo): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();
        $usuario = $verComo->quemVe($usuario, $tenant);

        try {
            return new JsonResponse($abrir->executar($usuario, $tenant, $id));
        } catch (ConversaNaoEncontrada $e) {
            return self::erro($e->getMessage(), Response::HTTP_NOT_FOUND);
        }
    }

    #[Route('/conversas/{id}/lida', name: 'whatsapp_central_lida', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function lida(int $id, Request $request, MarcarConversaLidaUseCase $marcar): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();
        $corpo = $this->corpo($request);
        if (null === $corpo) {
            return $this->sessaoExpirada();
        }

        try {
            $marcar->executar($usuario, $tenant, $id);
        } catch (ConversaNaoEncontrada $e) {
            return self::erro($e->getMessage(), Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse(['ok' => true]);
    }

    #[Route('/conversas/{id}/responder', name: 'whatsapp_central_responder', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function responder(int $id, Request $request, ResponderConversaUseCase $responder, ApresentacaoDaCentral $apresentacao): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();
        $corpo = $this->corpo($request);
        if (null === $corpo) {
            return $this->sessaoExpirada();
        }
        // Por pessoa e conversa (config/packages/whatsapp_central.yaml): o limite vem depois do token, para o pedido
        // forjado não gastar a cota de quem é atacado.
        if ($this->passouDoLimite($usuario, $id)) {
            return self::erro('Muitas respostas seguidas nesta conversa. Aguarde um instante e tente de novo.', Response::HTTP_TOO_MANY_REQUESTS);
        }

        return $this->escrever(static fn () => $responder->executar($usuario, $tenant, $id, self::texto($corpo)), $apresentacao);
    }

    /**
     * "Enviar nesta conversa" e "Enviar aviso ao cliente" do modal do código do dia (F120): `tipo` é `orientacao` (com o
     * `resultado` da conferência) ou `aviso`. O texto sai do servidor; o limite é o mesmo da resposta comum.
     */
    #[Route('/conversas/{id}/seguranca', name: 'whatsapp_central_seguranca', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function seguranca(int $id, Request $request, EnviarMensagemDeSegurancaUseCase $enviar, ApresentacaoDaCentral $apresentacao): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();
        $corpo = $this->corpo($request);
        if (null === $corpo) {
            return $this->sessaoExpirada();
        }
        if ($this->passouDoLimite($usuario, $id)) {
            return self::erro('Muitas respostas seguidas nesta conversa. Aguarde um instante e tente de novo.', Response::HTTP_TOO_MANY_REQUESTS);
        }

        return $this->escrever(static fn () => $enviar->executar($usuario, $tenant, $id, self::texto($corpo, 'tipo'), self::texto($corpo, 'resultado')), $apresentacao);
    }

    #[Route('/conversas/{id}/nota', name: 'whatsapp_central_nota', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function nota(int $id, Request $request, EscreverNotaInternaUseCase $escrever, ApresentacaoDaCentral $apresentacao): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();
        $corpo = $this->corpo($request);
        if (null === $corpo) {
            return $this->sessaoExpirada();
        }

        return $this->escrever(static fn () => $escrever->executar($usuario, $tenant, $id, self::texto($corpo)), $apresentacao);
    }

    #[Route('/anexos/{id}', name: 'whatsapp_central_anexo', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function anexo(int $id, ObterAnexoDaCentralUseCase $obter, EntregaDeArquivo $entrega, VerComoColaborador $verComo): Response
    {
        [$usuario, $tenant] = $this->assertAcesso();
        $usuario = $verComo->quemVe($usuario, $tenant);

        try {
            $anexo = $obter->executar($usuario, $tenant, $id);
        } catch (ConversaNaoEncontrada) {
            throw $this->createNotFoundException();
        }

        return $entrega->resposta(ChavesDeWhatsapp::anexo($anexo), $anexo->getNomeOriginal() ?? 'arquivo', inline: true);
    }

    /** @param callable(): MensagemDoWhatsapp $escrita */
    private function escrever(callable $escrita, ApresentacaoDaCentral $apresentacao): JsonResponse
    {
        try {
            $mensagem = $escrita();
        } catch (ConversaNaoEncontrada $e) {
            return self::erro($e->getMessage(), Response::HTTP_NOT_FOUND);
        } catch (ConversaDeOutroResponsavel $e) {
            return self::erro($e->getMessage(), Response::HTTP_FORBIDDEN);
        } catch (EnvioRecusado|\InvalidArgumentException $e) {
            return self::erro($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (ConversaJaAssumida $e) {
            return self::erro($e->getMessage(), Response::HTTP_CONFLICT);
        }

        return new JsonResponse(['ok' => true, 'mensagem' => $apresentacao->mensagem($mensagem, null, null, true)]);
    }

    /**
     * O corpo JSON do POST, com o token CSRF conferido; `null` quando o token não vale.
     *
     * @return array<string, mixed>|null
     */
    private function corpo(Request $request): ?array
    {
        try {
            $corpo = $request->toArray();
        } catch (\Throwable) {
            $corpo = $request->request->all();
        }

        $token = $corpo['_token'] ?? null;

        return \is_string($token) && $this->isCsrfTokenValid(self::CSRF, $token) ? $corpo : null;
    }

    /**
     * Um campo de texto do corpo JSON (por padrão, `texto`). Outro tipo (lista, número) vale como vazio, e o UseCase
     * recusa com 422.
     *
     * @param array<mixed> $corpo
     */
    private static function texto(array $corpo, string $campo = 'texto'): string
    {
        $texto = $corpo[$campo] ?? null;

        return \is_string($texto) ? $texto : '';
    }

    private function passouDoLimite(User $usuario, int $conversaId): bool
    {
        return !$this->whatsappResponderLimiter->create($usuario->getId() . '-' . $conversaId)->consume()->isAccepted();
    }

    private function sessaoExpirada(): JsonResponse
    {
        return self::erro($this->tradutor->trans('whatsapp.recusa.sessao_expirada'), Response::HTTP_FORBIDDEN);
    }

    private static function erro(string $mensagem, int $status): JsonResponse
    {
        return new JsonResponse(['ok' => false, 'erro' => $mensagem], $status);
    }

    /** @return array{User, Tenant} */
    private function assertAcesso(): array
    {
        $usuario = $this->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();
        if (!$usuario instanceof User || null === $tenant || !$this->permissionChecker->canAccessModule($usuario, $tenant, self::MODULO)) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->liberacao->liberadoParaOUsuarioAtual()) {
            throw $this->createAccessDeniedException($this->tradutor->trans('whatsapp.recusa.nao_liberado'));
        }
        $this->masterNaoLe->exigirQueNaoSejaSoMaster($usuario, $tenant);

        return [$usuario, $tenant];
    }
}
