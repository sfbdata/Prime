<?php

declare(strict_types=1);

namespace App\Whatsapp\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Desliga o `TenantFilter` nas rotas públicas do WhatsApp (`publico_whatsapp_*`: a validação do registro exportado e o
 * download do pacote). Quem abre está sem login, ou logado em outro escritório (o filtro ficaria ligado no escritório DA
 * SESSÃO pelo `TenantFilterListener`, prioridade 5, e o registro ou o link não seriam achados). Aqui, depois dele e do
 * `TenantUrlScopeListener` (4), o filtro sai; quem escopa é o código: o registro e o link são achados pelo código ou
 * pelo token, únicos no banco inteiro, e o escritório sai deles (molde: `PushCompartilhadoSemTenantFilterListener`).
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 3)]
final class PublicoDoWhatsappListener
{
    public const PREFIXO_DAS_ROTAS = 'publico_whatsapp_';

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !str_starts_with((string) $event->getRequest()->attributes->get('_route', ''), self::PREFIXO_DAS_ROTAS)) {
            return;
        }
        $filtros = $this->em->getFilters();
        if ($filtros->isEnabled('tenant')) {
            $filtros->disable('tenant');
        }
    }
}
