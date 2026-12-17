<?php

declare(strict_types=1);

namespace App\Pasta\EventListener;

use App\Entity\Auth\User;
use App\Pasta\Service\PastaPeloNumero;
use App\Service\Tenant\TenantContext;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Traduz `/pasta/numero/{numero}` para a MESMA requisição que `/pasta/{id}` (pedido M2, 17/12/2026).
 *
 * As rotas `*_por_numero` (a tela da pasta, o Peticionar e a folha de impressão do resumo) existem só para o endereço.
 * Em vez de copiar a ação, este listener acha a pasta do escritório da sessão pelo número e devolve à requisição o
 * que a rota por id teria: `id` e o `_route` canônico (`pasta_show`, `pasta_peticionar`, ...). Assim a ação, as
 * barreiras (cadeado, acesso restrito, lápide, aba oculta) e todo código que decide pelo NOME da rota ou pelo `id`
 * veem exatamente o que veem em `/pasta/{id}`; a rota nova não tem como ser um atalho que fura proteção.
 *
 * Prioridade 4: depois do firewall e do escritório da sessão, antes das barreiras de prioridade 3 e 2 que leem a rota.
 * Sem escritório ou sem pasta única com esse número: 404 (o mesmo de pasta de outro escritório).
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 4)]
final class NumeroDaPastaNoEnderecoListener
{
    private const SUFIXO = '_por_numero';

    public function __construct(
        private readonly Security $security,
        private readonly TenantContext $tenantContext,
        private readonly PastaPeloNumero $pastaPeloNumero,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $rota    = (string) $request->attributes->get('_route', '');
        if (!str_ends_with($rota, self::SUFIXO) || !$request->attributes->has('numero')) {
            return;
        }

        $tenant = $this->security->getUser() instanceof User ? $this->tenantContext->getCurrentTenant() : null;
        $pasta  = $tenant !== null ? $this->pastaPeloNumero->resolver((string) $request->attributes->get('numero'), $tenant) : null;
        if ($pasta === null) {
            throw new NotFoundHttpException('Pasta não encontrada.');
        }

        $this->reescrever($request, substr($rota, 0, -strlen(self::SUFIXO)), (int) $pasta->getId());
    }

    private function reescrever(Request $request, string $rotaPorId, int $id): void
    {
        $parametros = (array) $request->attributes->get('_route_params', []);
        unset($parametros['numero']);
        $parametros['id'] = $id;

        $request->attributes->remove('numero');
        $request->attributes->set('id', $id);
        $request->attributes->set('_route', $rotaPorId);
        $request->attributes->set('_route_params', $parametros);
    }
}
