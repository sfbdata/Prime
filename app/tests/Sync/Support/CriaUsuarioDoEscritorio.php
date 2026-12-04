<?php

declare(strict_types=1);

namespace App\Tests\Sync\Support;

use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Auth\UserTenantFactory;
use Zenstruck\Foundry\Persistence\Proxy;

/** Cria usuário com vínculo ativo no escritório informado (identidade válida para os comandos de sincronização). */
trait CriaUsuarioDoEscritorio
{
    private function usuarioDoEscritorio(object $tenant): Proxy
    {
        $user = UserFactory::createOne();
        UserTenantFactory::createOne(['user' => $user, 'tenant' => $tenant]);

        return $user;
    }
}
