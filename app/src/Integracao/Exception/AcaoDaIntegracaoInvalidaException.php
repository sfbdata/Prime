<?php

declare(strict_types=1);

namespace App\Integracao\Exception;

/**
 * Ação que não cabe no estado atual da integração (cancelar sem código, desvincular sem vínculo...). Vira 409. A
 * mensagem é a chave de tradução.
 */
final class AcaoDaIntegracaoInvalidaException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('menu.usuario.configuracoes.finblue.erro_estado');
    }
}
