<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Entity\Auth\UserTenant;
use App\Master\Service\RegraDosMasters;
use App\Repository\UserTenantRepository;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Whatsapp\Service\MasterNaoLeConversas;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Zenstruck\Foundry\Test\Factories;

/**
 * B5 (spec whatsapp-api-oficial-1812 §10): o Master só lê conversas do escritório do qual é membro.
 */
#[CoversClass(MasterNaoLeConversas::class)]
final class MasterNaoLeConversasTest extends KernelTestCase
{
    use Factories;

    #[TestDox('Master membro do escritório passa; Master sem vínculo é recusado; usuário comum membro passa')]
    public function testSoOMasterSemVinculoERecusado(): void
    {
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $guarda = new MasterNaoLeConversas(static::getContainer()->get(RegraDosMasters::class), static::getContainer()->get(UserTenantRepository::class));
        $escritorio = TenantFactory::createOne()->_real();
        $masterMembro = UserFactory::createOne(['roles' => [RegraDosMasters::PAPEL_MASTER]])->_real();
        $masterDeFora = UserFactory::createOne(['roles' => [RegraDosMasters::PAPEL_MASTER]])->_real();
        $comum = UserFactory::createOne(['roles' => ['ROLE_USER']])->_real();
        $em->persist(new UserTenant($masterMembro, $escritorio));
        $em->persist(new UserTenant($comum, $escritorio));
        $em->flush();

        $guarda->exigirQueNaoSejaSoMaster($masterMembro, $escritorio);
        $guarda->exigirQueNaoSejaSoMaster($comum, $escritorio);

        $this->expectException(AccessDeniedException::class);
        $guarda->exigirQueNaoSejaSoMaster($masterDeFora, $escritorio);
    }
}
