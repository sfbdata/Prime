<?php

declare(strict_types=1);

namespace App\Profile\Exception;

/**
 * Os atalhos do topo que chegaram não são uma lista válida do catálogo. A mensagem é a chave do catálogo de
 * tradução: o controller traduz e responde 422; nada é gravado.
 */
final class AtalhosDoTopoInvalidosException extends \DomainException
{
    public const CHAVE = 'perfil.configuracoes_usuario.erro_atalhos';

    public function __construct()
    {
        parent::__construct(self::CHAVE);
    }
}
