<?php

declare(strict_types=1);

namespace App\Produto\Exception;

/**
 * O módulo pedido não existe no catálogo, o escritório não o tem, ou o valor de "ligado" não é verdadeiro/falso.
 * A mensagem é a chave do catálogo de tradução: o controller traduz e responde 422; nada é gravado.
 */
final class ModuloDoEscritorioInvalidoException extends \DomainException
{
    public const CHAVE = 'perfil.configuracoes_usuario.erro_modulo';

    public function __construct()
    {
        parent::__construct(self::CHAVE);
    }
}
