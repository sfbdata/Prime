<?php

declare(strict_types=1);

namespace App\Termo\EventListener;

use App\EventListener\TermoAceiteListener;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * A marca "já aceitou os Termos" é da pessoa, mas mora na sessão. O login usa a estratégia "migrate", que preserva os
 * atributos: quem entrava por cima de outra conta (a tela de entrada aberta em outra aba, por exemplo) herdava a marca
 * da anterior e passava pelo `TermoAceiteListener` sem ter aceitado.
 *
 * Toda entrada apaga a marca, e não só a troca de conta: a sessão pode ter perdido o login sem perder os atributos
 * (senha trocada em outro aparelho), e aí não há conta anterior com que comparar. Quem já aceitou não percebe: o
 * `TermoAceiteListener` confere o aceite gravado no pedido seguinte e refaz a marca.
 */
#[AsEventListener(event: LoginSuccessEvent::class, dispatcher: 'security.event_dispatcher.main')]
final class EsquecerAceiteNoLoginListener
{
    public function __invoke(LoginSuccessEvent $event): void
    {
        $request = $event->getRequest();
        if ($request->hasSession()) {
            $request->getSession()->remove(TermoAceiteListener::SESSION_KEY);
        }
    }
}
