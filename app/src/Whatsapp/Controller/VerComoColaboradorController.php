<?php

declare(strict_types=1);

namespace App\Whatsapp\Controller;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use App\Whatsapp\Service\LiberacaoDoWhatsappNoEscritorio;
use App\Whatsapp\Service\MasterNaoLeConversas;
use App\Whatsapp\Service\VerComoColaborador;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Ver como colaborador" da engrenagem (F41, desenho L1308), só do primário: a lista de quem pode ser escolhido, entrar
 * na visão de um colaborador e sair dela. Quem confere o primário e o colaborador é o {@see VerComoColaborador}. As
 * rotas começam com `whatsapp_central_ver_como`: são as únicas escritas que a guarda de só leitura deixa passar.
 */
#[Route('/whatsapp/central/ver-como')]
final class VerComoColaboradorController extends AbstractController
{
    private const MODULO = 'whatsapp';

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly PermissionChecker $permissionChecker,
        private readonly LiberacaoDoWhatsappNoEscritorio $liberacao,
        private readonly MasterNaoLeConversas $masterNaoLe,
        private readonly TranslatorInterface $tradutor,
        private readonly VerComoColaborador $verComo,
    ) {
    }

    #[Route('/colaboradores', name: 'whatsapp_central_ver_como_colaboradores', methods: ['GET'])]
    public function colaboradores(): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();

        try {
            return new JsonResponse(['ok' => true, 'colaboradores' => $this->verComo->colaboradores($usuario, $tenant)]);
        } catch (AccessDeniedException $e) {
            return self::erro($e->getMessage(), Response::HTTP_FORBIDDEN);
        }
    }

    #[Route('', name: 'whatsapp_central_ver_como', methods: ['POST'])]
    public function entrar(Request $request): JsonResponse
    {
        [$usuario, $tenant] = $this->assertAcesso();
        $corpo = $this->corpo($request);
        if (null === $corpo) {
            return self::erro($this->tradutor->trans('whatsapp.recusa.sessao_expirada'), Response::HTTP_FORBIDDEN);
        }
        $colaborador = $corpo['usuario'] ?? null;

        try {
            $visto = $this->verComo->entrar($usuario, $tenant, \is_int($colaborador) || (\is_string($colaborador) && ctype_digit($colaborador)) ? (int) $colaborador : 0);
        } catch (AccessDeniedException $e) {
            return self::erro($e->getMessage(), Response::HTTP_FORBIDDEN);
        } catch (\InvalidArgumentException $e) {
            return self::erro($e->getMessage(), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse(['ok' => true, 'colaborador' => ['id' => $visto->getId(), 'nome' => (string) $visto->getFullName()]]);
    }

    /** Sair da visão: o botão da faixa (formulário, volta para a tela) ou a engrenagem (JSON). */
    #[Route('/sair', name: 'whatsapp_central_ver_como_sair', methods: ['POST'])]
    public function sair(Request $request): Response
    {
        [, $tenant] = $this->assertAcesso();
        $json = \in_array('application/json', $request->getAcceptableContentTypes(), true);
        if (null === $this->corpo($request)) {
            return $json
                ? self::erro($this->tradutor->trans('whatsapp.recusa.sessao_expirada'), Response::HTTP_FORBIDDEN)
                : $this->redirectToRoute('whatsapp_index');
        }
        $this->verComo->sair($tenant);

        return $json ? new JsonResponse(['ok' => true]) : $this->redirectToRoute('whatsapp_index');
    }

    /**
     * O corpo do POST (JSON ou formulário), com o token CSRF da central conferido; `null` quando o token não vale.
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
