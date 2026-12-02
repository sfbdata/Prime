<?php

declare(strict_types=1);

namespace App\Profile\Exception;

/**
 * Os nomes das colunas que chegaram têm coluna desconhecida, valor que não é texto ou nome fora da regra. A mensagem é a
 * chave do catálogo de tradução: o controller traduz e responde 422; nada é gravado.
 */
final class NomesDasColunasInvalidosException extends \DomainException
{
    public const CHAVE = 'perfil.configuracoes_usuario.erro_colunas';

    public function __construct()
    {
        parent::__construct(self::CHAVE);
    }
}
