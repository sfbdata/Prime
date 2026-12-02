<?php

declare(strict_types=1);

namespace App\Profile\Exception;

/**
 * O ajuste de cores e contraste que chegou tem chave desconhecida ou valor fora da lista. A mensagem é a chave do
 * catálogo de tradução: o controller traduz e responde 422; nada é gravado.
 */
final class CoresEContrasteInvalidasException extends \DomainException
{
    public const CHAVE = 'perfil.configuracoes_usuario.erro_cores';

    public function __construct()
    {
        parent::__construct(self::CHAVE);
    }
}
