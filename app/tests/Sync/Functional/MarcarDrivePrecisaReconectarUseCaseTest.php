<?php

declare(strict_types=1);

namespace App\Tests\Sync\Functional;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Entity\Auth\UserTenant;
use App\Sync\Entity\TenantDriveConexao;
use App\Sync\Exception\TokenDoDriveRecusadoException;
use App\Sync\UseCase\MarcarDrivePrecisaReconectarUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[CoversClass(MarcarDrivePrecisaReconectarUseCase::class)]
final class MarcarDrivePrecisaReconectarUseCaseTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    #[TestDox('quem conectou o Drive saiu do escritório: o aviso vai aos administradores ativos, uma vez só')]
    public function testSemQuemConectouAvisaOsAdministradores(): void
    {
        $tenant = $this->escritorio();
        $saiu = $this->pessoa();
        $admin = $this->pessoa();
        $colega = $this->pessoa();
        $this->vinculo($admin, $tenant, true);
        $this->vinculo($colega, $tenant, false);

        $conexao = new TenantDriveConexao($tenant);
        $conexao->registrarCredenciais('blob-cifrado', 'dono@escritorio.com', 'drive', $saiu);
        $conexao->definirRootFolder('ROOT');
        $this->em->persist($conexao);
        $this->em->flush();

        $useCase = self::getContainer()->get(MarcarDrivePrecisaReconectarUseCase::class);
        $recusa = TokenDoDriveRecusadoException::naRenovacao('invalid_grant', null);

        self::assertTrue($useCase->executar($tenant, $recusa));
        self::assertFalse($useCase->executar($tenant, $recusa), 'a segunda recusa não marca nem avisa de novo');

        self::assertSame(1, $this->avisos($tenant, $admin));
        self::assertSame(0, $this->avisos($tenant, $saiu), 'quem saiu do escritório não recebe aviso dele');
        self::assertSame(0, $this->avisos($tenant, $colega), 'só os administradores, não o escritório inteiro');
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM falha_agendada WHERE comando = :c',
            ['c' => MarcarDrivePrecisaReconectarUseCase::COMANDO . ' --tenant-id=' . $tenant->getId()],
        ));
    }

    #[TestDox('escritório sem conexão do Drive: nada marca nem avisa')]
    public function testSemConexaoNaoFazNada(): void
    {
        $tenant = $this->escritorio();
        $this->em->flush();

        $useCase = self::getContainer()->get(MarcarDrivePrecisaReconectarUseCase::class);

        self::assertFalse($useCase->executar($tenant, TokenDoDriveRecusadoException::naRenovacao('invalid_grant', null)));
    }

    private function escritorio(): Tenant
    {
        $tenant = (new Tenant())->setCidade('Maceió')->setEstado('AL');
        $tenant->setName('Escritório Drive ' . uniqid());
        $this->em->persist($tenant);

        return $tenant;
    }

    private function pessoa(): User
    {
        $user = (new User())->setEmail(uniqid('drive_') . '@test.com')->setFullName('Pessoa ' . uniqid())->setRoles(['ROLE_USER'])->setIsActive(true);
        $user->setPassword('x');
        $this->em->persist($user);

        return $user;
    }

    private function vinculo(User $user, Tenant $tenant, bool $administrador): void
    {
        $perfil = (new TenantRole())->setTenant($tenant)->setName(($administrador ? 'Administrador ' : 'Papel ') . uniqid())->setIsSystem($administrador);
        $this->em->persist($perfil);
        $this->em->persist((new UserTenant($user, $tenant))->setTenantRole($perfil));
    }

    private function avisos(Tenant $tenant, User $user): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM notificacao WHERE tenant_id = :t AND usuario_id = :u AND tipo = :tipo',
            ['t' => $tenant->getId(), 'u' => $user->getId(), 'tipo' => MarcarDrivePrecisaReconectarUseCase::TIPO_NOTIFICACAO],
        );
    }
}
