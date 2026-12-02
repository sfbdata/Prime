<?php

declare(strict_types=1);

namespace App\Produto\Exception;

/**
 * Só o usuário primário do escritório e o Master alteram os Módulos do escritório. A mensagem é a chave do catálogo
 * de tradução: o controller traduz e responde 403; nada é gravado.
 */
final class SemPermissaoParaAlterarModulosException extends \DomainException
{
    public const CHAVE = 'perfil.configuracoes_usuario.erro_modulo_permissao';

    public function __construct()
    {
        parent::__construct(self::CHAVE);
    }
}
