<?php

declare(strict_types=1);

namespace App\Auth\DoisFatores;

use App\Entity\Auth\User;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Trava a linha do usuário (SELECT ... FOR UPDATE) e relê o que está no banco, dentro da transação de quem chama.
 * Dois pedidos com o mesmo código (ou o mesmo código de recuperação) passam um de cada vez.
 *
 * Primeiro o `lock`, depois o `refresh`: o `refresh` com lock levaria o FOR UPDATE ao LEFT JOIN do perfil (OneToOne
 * inverso, sempre carregado), e o PostgreSQL recusa FOR UPDATE no lado anulável de um outer join.
 */
final class TravaDoUsuario
{
    public static function travarERecarregar(EntityManagerInterface $em, User $usuario): void
    {
        $em->lock($usuario, LockMode::PESSIMISTIC_WRITE);
        $em->refresh($usuario);
    }
}
