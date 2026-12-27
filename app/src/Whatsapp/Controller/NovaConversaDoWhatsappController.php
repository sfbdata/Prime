<?php

declare(strict_types=1);

namespace App\Whatsapp\Controller;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use App\Whatsapp\Exception\ConversaCriadaSemEnvio;
use App\Whatsapp\Exception\ConversaJaExisteNoWhatsapp;
use App\Whatsapp\Exception\EnvioRecusado;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Service\LiberacaoDoWhatsappNoEscritorio;
use App\Whatsapp\Service\MasterNaoLeConversas;
use App\Whatsapp\UseCase\IniciarConversaDoWhatsappUseCase;
use App\Whatsapp\UseCase\ProcurarConversaPorTelefoneUseCase;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Nova conversa" da central do WhatsApp (desenho 22, spec whatsapp-api-oficial-1812 §5): procurar a conversa pelo
 * telefone e começar o atendimento com um modelo aprovado. JSON para `public/js/whatsapp/nova-conversa.js`.
 *
 * Mesmo acesso e mesmo token CSRF do {@see CentralDoWhatsappController}: as três travas da tela (chave do Master,
 * liberação do escritório e `modules.whatsapp.view`) e a guarda da B5 (o Master que não é membro recebe 403).
 */
#[Route('/whatsapp/central/nova-conversa')]
final class NovaConversaDoWhatsappController extends AbstractController
{
    private const MODULO = 'whatsapp';

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly PermissionChecker $permissionChecker,
        private readonly LiberacaoDoWhatsappNoEscritorio $liberacao,
        private readonly MasterNaoLeConversas $masterNaoLe,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    #[Route('/procurar', name: 'whatsapp_central_nova_conversa_procurar', methods: ['GET'])]
    public function procurar(Request $request, ProcurarConversaPorTelefoneUseCase $procurar): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();

        try {
            $achou = $procurar->executar($usuario, $tenant, mb_substr($request->query->getString('telefone'), 0, 40));
        } catch (PedidoRecusadoNoWhatsapp $e) {
            return self::erro($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse(['ok' => true] + $achou);
    }

    #[Route('', name: 'whatsapp_central_nova_conversa', methods: ['POST'])]
    public function iniciar(Request $request, IniciarConversaDoWhatsappUseCase $iniciar): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();
        $corpo = $this->corpo($request);
        if (null === $corpo) {
            return self::erro($this->tradutor->trans('whatsapp.recusa.sessao_expirada'), Response::HTTP_FORBIDDEN);
        }

        try {
            $criada = $iniciar->executar($usuario, $tenant, self::texto($corpo, 'nome'), self::texto($corpo, 'telefone'), self::inteiro($corpo, 'modeloId'), self::valores($corpo));
        } catch (ConversaJaExisteNoWhatsapp $e) {
            return new JsonResponse(['ok' => false, 'erro' => $e->getMessage(), 'conversaId' => $e->conversaId], Response::HTTP_CONFLICT);
        } catch (ConversaCriadaSemEnvio $e) {
            return new JsonResponse(['ok' => false, 'erro' => $e->getMessage(), 'conversaId' => $e->conversaId], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (PedidoRecusadoNoWhatsapp|EnvioRecusado $e) {
            return self::erro($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse(['ok' => true, 'conversaId' => $criada['conversaId']]);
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

        return \is_string($token) && $this->isCsrfTokenValid(CentralDoWhatsappController::CSRF, $token) ? $corpo : null;
    }

    /**
     * Outro tipo (lista, número) vale como vazio, e o UseCase recusa com 422.
     *
     * @param array<mixed> $corpo
     */
    private static function texto(array $corpo, string $campo): string
    {
        $valor = $corpo[$campo] ?? null;

        return \is_string($valor) ? $valor : '';
    }

    /** @param array<mixed> $corpo */
    private static function inteiro(array $corpo, string $campo): int
    {
        $valor = $corpo[$campo] ?? null;

        return \is_int($valor) ? $valor : 0;
    }

    /**
     * @param array<mixed> $corpo
     *
     * @return list<string>
     */
    private static function valores(array $corpo): array
    {
        $valores = $corpo['valores'] ?? null;
        if (!\is_array($valores)) {
            return [];
        }

        return array_values(array_map(static fn (mixed $v): string => \is_string($v) ? $v : '', $valores));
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
