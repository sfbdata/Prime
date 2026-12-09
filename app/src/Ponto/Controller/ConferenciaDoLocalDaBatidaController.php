<?php

declare(strict_types=1);

namespace App\Ponto\Controller;

use App\Entity\Auth\User;
use App\Ponto\DTO\ConferirLocalDaBatidaInput;
use App\Ponto\Exception\ConferenciaDeLocalRecusadaException;
use App\Ponto\UseCase\ConferirLocalDaBatidaUseCase;
use App\Service\PermissionChecker;
use App\Service\Tenant\TenantContext;
use App\Shared\Trait\ValidaCsrfAjaxTrait;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A conferência do local da batida aceita pela rede do escritório (spec `ponto-sem-gps-rede-do-escritorio.md` §5.2).
 * POST JSON `{latitude, longitude, precisaoGps}`, com o token `ajax` no `X-CSRF-Token` (o interceptador do
 * base.html.twig põe). Responde `{success: true, data: {resultado}}` (V9) ou a recusa traduzida com o status dela (404,
 * 409 ou 422).
 *
 * A mesma proteção da `POST /ponto/batida`: login (401), módulo do ponto no escritório da sessão e escritório na
 * sessão (403), e o CSRF depois deles (a falha de autorização tem prioridade e fica testável). A rota cai com a tela
 * `ponto` desligada (prefixo `ponto_` no catálogo do Master).
 */
final class ConferenciaDoLocalDaBatidaController extends AbstractController
{
    use ValidaCsrfAjaxTrait;

    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly PermissionChecker $permissoes,
        private readonly ConferirLocalDaBatidaUseCase $conferir,
        private readonly TranslatorInterface $tradutor,
    ) {
    }

    #[Route('/ponto/batida/{id}/conferencia', name: 'ponto_batida_conferencia', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function conferir(Request $request, int $id): JsonResponse
    {
        $eu = $this->getUser();
        if (!$eu instanceof User) {
            return $this->recusa('ponto_servidor.comum.nao_autenticado', Response::HTTP_UNAUTHORIZED);
        }
        $escritorio = $this->tenantContext->getCurrentTenant();
        if (!$this->permissoes->canAccessModule($eu, $escritorio, 'ponto')) {
            return $this->recusa('ponto_servidor.comum.sem_permissao_registrar', Response::HTTP_FORBIDDEN);
        }
        if ($escritorio === null) {
            return $this->recusa('ponto_servidor.ponto.sem_tenant', Response::HTTP_FORBIDDEN);
        }
        $this->validarCsrfAjax($request);

        $corpo = json_decode($request->getContent(), true);
        try {
            $saida = $this->conferir->executar(ConferirLocalDaBatidaInput::doCorpo($eu, $escritorio, $id, \is_array($corpo) ? $corpo : []));
        } catch (ConferenciaDeLocalRecusadaException $recusa) {
            return $this->json(['success' => false, 'message' => $this->tradutor->trans($recusa->chave(), $recusa->parametros())], $recusa->status);
        }

        return $this->json(['success' => true, 'data' => $saida->paraJson()]);
    }

    private function recusa(string $chave, int $status): JsonResponse
    {
        return $this->json(['success' => false, 'message' => $this->tradutor->trans($chave)], $status);
    }
}
