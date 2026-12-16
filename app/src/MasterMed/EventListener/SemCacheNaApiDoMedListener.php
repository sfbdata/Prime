<?php

declare(strict_types=1);

namespace App\MasterMed\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Toda resposta sob `/api/med/` sai com `Cache-Control: no-store` (spec master-med 7), inclusive as que não passam
 * pelo controller: o 405 do roteador e o erro inesperado do kernel. Prioridade baixa para rodar depois dos ouvintes
 * do framework que mexem no cabeçalho de cache.
 */
#[AsEventListener(event: KernelEvents::RESPONSE, priority: -2048)]
final class SemCacheNaApiDoMedListener
{
    public const PREFIXO = '/api/med/';

    public function __invoke(ResponseEvent $evento): void
    {
        if (!str_starts_with(rawurldecode($evento->getRequest()->getPathInfo()), self::PREFIXO)) {
            return;
        }
        $evento->getResponse()->headers->set('Cache-Control', 'no-store');
    }
}
