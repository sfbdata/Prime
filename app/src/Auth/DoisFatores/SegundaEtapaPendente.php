<?php

declare(strict_types=1);

namespace App\Auth\DoisFatores;

use Symfony\Component\Security\Core\Exception\AuthenticationException;

/**
 * A senha (ou o Google, ou o Facebook) estava certa, mas a conta tem a verificação em duas etapas ativa: a entrada
 * para aqui, sem token, e a pendência fica na sessão até o código (spec duas-etapas, "Entrada"). Quem responde é o
 * {@see \App\Auth\EventListener\SegundaEtapaNaEntradaListener}, que leva de volta ao /login sem contar como falha.
 */
final class SegundaEtapaPendente extends AuthenticationException
{
    public function getMessageKey(): string
    {
        return 'Two-step verification required.';
    }
}
