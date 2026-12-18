<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Apoio;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Tests\Factory\Auth\UserFactory;
use Doctrine\ORM\EntityManagerInterface;

/** Um primário (perfil de sistema) e um colaborador comum no escritório, para as regras "só o primário" do WhatsApp. */
trait PessoasDoEscritorio
{
    protected function primarioDe(Tenant $tenant): User
    {
        return $this->pessoaDe($tenant, true);
    }

    protected function colaboradorDe(Tenant $tenant): User
    {
        return $this->pessoaDe($tenant, false);
    }

    private function pessoaDe(Tenant $tenant, bool $sistema): User
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = UserFactory::createOne(['roles' => ['ROLE_USER']])->_real();
        $perfil = (new TenantRole())->setTenant($tenant)->setName('Perfil ' . uniqid())->setIsSystem($sistema);
        $em->persist($perfil);
        $em->persist((new UserTenant($user, $tenant))->setTenantRole($perfil));
        $em->flush();

        return $user;
    }
}
