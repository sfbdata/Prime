<?php

declare(strict_types=1);

namespace App\Whatsapp\EventListener;

use App\Entity\Auth\User;
use App\Service\Tenant\TenantContext;
use App\Whatsapp\Service\VerComoColaborador;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * "Ver como colaborador" é só leitura (F41): enquanto a sessão tem uma visão em curso, toda escrita nas rotas do
 * WhatsApp (`whatsapp_*`, menos as da própria visão) recebe 403, inclusive as que outros PRs ainda vão criar. A leitura
 * passa; a central mostra o que o colaborador vê pela {@see VerComoColaborador}.
 *
 * Vale só para a visão VÁLIDA do escritório da requisição ({@see VerComoColaborador::colaboradorVisto()}): a visão de
 * outro escritório da mesma sessão não trava este, e a que deixou de valer é encerrada aqui mesmo. Depois do firewall
 * (8), do roteador (32) e da conferência do escritório da sessão (6). As rotas públicas (`publico_whatsapp_*`) e o
 * webhook da Meta (sem sessão) ficam de fora.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 5)]
final readonly class SoLeituraNoVerComoListener
{
    private const PREFIXO = 'whatsapp_';
    private const ROTAS_DA_VISAO = 'whatsapp_central_ver_como';

    public function __construct(
        private Security $security,
        private TenantContext $tenantContext,
        private VerComoColaborador $verComo,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $rota = (string) $request->attributes->get('_route', '');
        if (!$event->isMainRequest() || $request->isMethodSafe() || !str_starts_with($rota, self::PREFIXO)
            || str_starts_with($rota, self::ROTAS_DA_VISAO) || !$request->hasPreviousSession()
            || !VerComoColaborador::haVisaoNaSessao($request->getSession())) {
            return;
        }
        $usuario = $this->security->getUser();
        $tenant = $this->tenantContext->getCurrentTenant();
        if (!$usuario instanceof User || null === $tenant || null === $this->verComo->colaboradorVisto($usuario, $tenant)) {
            return;
        }

        $erro = 'Você está vendo a central como um colaborador, só para leitura. Saia do "Ver como colaborador" para agir.';
        $event->setResponse(new JsonResponse(['ok' => false, 'erro' => $erro], Response::HTTP_FORBIDDEN));
    }
}
