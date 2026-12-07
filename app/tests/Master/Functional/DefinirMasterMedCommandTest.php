<?php

declare(strict_types=1);

namespace App\Tests\Master\Functional;

use App\Entity\Audit\AuditLog;
use App\Entity\Auth\User;
use App\Master\Command\DefinirMasterMedCommand;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `app:master-med:definir <email> [--remover]` (spec docs/specs/master-med-perfil-e-casca.md, MM4): dá e tira só o
 * `ROLE_MASTER_MED`; recusa e-mail inexistente e conta desativada; idempotente.
 */
#[CoversClass(DefinirMasterMedCommand::class)]
final class DefinirMasterMedCommandTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    #[TestDox('concede o papel (e-mail em qualquer caixa) sem mexer nos outros papéis; rodar de novo não muda nada')]
    public function testConcede(): void
    {
        $user = $this->criarUsuario(['ROLE_SUPER_ADMIN', 'ROLE_MASTER_PRIMARIO', 'ROLE_ALGUM_OUTRO']);

        $tester = $this->tester();
        $tester->execute(['email' => strtoupper((string) $user->getEmail())]);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('agora é Master Med', $tester->getDisplay());

        $this->em->clear();
        self::assertSame(
            ['ROLE_SUPER_ADMIN', 'ROLE_MASTER_PRIMARIO', 'ROLE_ALGUM_OUTRO', 'ROLE_MASTER_MED', 'ROLE_USER'],
            array_values($this->recarregar($user)->getRoles()),
        );

        $tester->execute(['email' => $user->getEmail()]);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Nada a fazer', $tester->getDisplay());
        $this->em->clear();
        self::assertSame(1, array_count_values($this->recarregar($user)->getRoles())['ROLE_MASTER_MED'] ?? 0, 'sem papel repetido');
    }

    #[TestDox('--remover tira só o ROLE_MASTER_MED; os papéis de Master do BlueJus ficam; rodar de novo não muda nada')]
    public function testRemove(): void
    {
        $user = $this->criarUsuario(['ROLE_SUPER_ADMIN', 'ROLE_MASTER_MED']);

        $tester = $this->tester();
        $tester->execute(['email' => $user->getEmail(), '--remover' => true]);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('deixou de ser Master Med', $tester->getDisplay());

        $this->em->clear();
        self::assertSame(['ROLE_SUPER_ADMIN', 'ROLE_USER'], array_values($this->recarregar($user)->getRoles()));

        $tester->execute(['email' => $user->getEmail(), '--remover' => true]);
        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('Nada a fazer', $tester->getDisplay());
    }

    #[TestDox('e-mail inexistente: falha sem mexer em ninguém')]
    public function testEmailInexistente(): void
    {
        $outro = $this->criarUsuario([]);

        $codigo = $this->tester()->execute(['email' => 'ninguem-' . uniqid() . '@test.com']);

        self::assertSame(Command::FAILURE, $codigo);
        $this->em->clear();
        self::assertNotContains('ROLE_MASTER_MED', $this->recarregar($outro)->getRoles());
    }

    #[TestDox('conta desativada não vira Master Med')]
    public function testContaDesativada(): void
    {
        $inativo = $this->criarUsuario([], false);

        $codigo = $this->tester()->execute(['email' => $inativo->getEmail()]);

        self::assertSame(Command::FAILURE, $codigo);
        $this->em->clear();
        self::assertNotContains('ROLE_MASTER_MED', $this->recarregar($inativo)->getRoles());
    }

    #[TestDox('o comando não toca em outras contas')]
    public function testNaoMexeEmOutrasContas(): void
    {
        $alvo = $this->criarUsuario([]);
        $outroMed = $this->criarUsuario(['ROLE_MASTER_MED']);
        $master = $this->criarUsuario(['ROLE_SUPER_ADMIN']);

        $this->tester()->execute(['email' => $alvo->getEmail()]);

        $this->em->clear();
        self::assertSame(['ROLE_MASTER_MED', 'ROLE_USER'], array_values($this->recarregar($outroMed)->getRoles()));
        self::assertSame(['ROLE_SUPER_ADMIN', 'ROLE_USER'], array_values($this->recarregar($master)->getRoles()));
        self::assertContains('ROLE_MASTER_MED', $this->recarregar($alvo)->getRoles());
    }

    #[TestDox('dar e tirar o papel deixam, cada um, uma linha de auditoria da troca de roles, sem escritório')]
    public function testAuditoria(): void
    {
        $user = $this->criarUsuario([]);

        $tester = $this->tester();
        $tester->execute(['email' => $user->getEmail()]);
        $tester->assertCommandIsSuccessful();
        $tester->execute(['email' => $user->getEmail(), '--remover' => true]);
        $tester->assertCommandIsSuccessful();

        $linhasDeRoles = array_values(array_filter(
            $this->em->getRepository(AuditLog::class)->findBy(['entityClass' => User::class, 'entityId' => (string) $user->getId(), 'action' => 'update']),
            static fn (AuditLog $a): bool => str_contains((string) json_encode($a->getChanges()), 'ROLE_MASTER_MED'),
        ));
        self::assertCount(2, $linhasDeRoles, 'uma linha ao dar e uma ao tirar');
        foreach ($linhasDeRoles as $linha) {
            self::assertNull($linha->getTenantId(), 'ato de plataforma grava sem escritório');
        }
    }

    private function tester(): CommandTester
    {
        $application = new Application(self::$kernel);

        return new CommandTester($application->find('app:master-med:definir'));
    }

    /** @param list<string> $papeis */
    private function criarUsuario(array $papeis, bool $ativo = true): User
    {
        $user = new User();
        $user->setEmail(uniqid('master_med_') . '@test.com');
        $user->setFullName('Usuário Master Med Teste');
        $user->setRoles($papeis);
        $user->setIsActive($ativo);
        $user->setPassword('x');
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function recarregar(User $user): User
    {
        $recarregado = $this->em->find(User::class, $user->getId());
        self::assertNotNull($recarregado);

        return $recarregado;
    }
}
