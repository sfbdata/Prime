<?php

declare(strict_types=1);

namespace App\Integracao\Exception;

/** Só o usuário primário do escritório vê e altera a integração com o FinBlue (desenho bj-config.js). Vira 403. */
final class SemPermissaoNaIntegracaoException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('menu.usuario.configuracoes.finblue.erro_sem_permissao');
    }
}
