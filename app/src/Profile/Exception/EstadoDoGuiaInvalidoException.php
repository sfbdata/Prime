<?php

declare(strict_types=1);

namespace App\Profile\Exception;

/**
 * O ajuste do acesso guiado que chegou tem chave desconhecida ou valor de tipo errado. A mensagem é a chave do
 * catálogo de tradução: o controller traduz e responde 422; nada é gravado.
 */
final class EstadoDoGuiaInvalidoException extends \DomainException
{
    public const CHAVE = 'perfil.configuracoes_usuario.erro_guia';

    public function __construct()
    {
        parent::__construct(self::CHAVE);
    }
}
