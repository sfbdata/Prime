<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261215130000;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(Version20261215130000::class)]
final class MigracaoDaMarcaCorrigirDaUnidadeTest extends KernelTestCase
{
    #[TestDox('down remove a coluna marca_corrigir e up a devolve anulável, sem outra alteração na tabela')]
    public function testDownUp(): void
    {
        self::bootKernel();
        $banco = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $colunas = static fn (): array => $banco->fetchFirstColumn("SELECT column_name FROM information_schema.columns WHERE table_schema = 'voto' AND table_name = 'assembleia_unidade' ORDER BY column_name");
        $antes = $colunas();
        self::assertContains('marca_corrigir', $antes);

        $comando = new CommandTester((new Application(self::$kernel))->find('doctrine:migrations:execute'));
        self::assertSame(0, $comando->execute(['versions' => ['DoctrineMigrations\\Version20261215130000'], '--down' => true], ['interactive' => false]));
        self::assertSame(array_values(array_diff($antes, ['marca_corrigir'])), $colunas(), 'down tira só a coluna da marca');

        // Outro boot: a mesma migration não roda duas vezes na mesma instância (fica congelada).
        self::ensureKernelShutdown();
        self::bootKernel();
        $banco = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $comando = new CommandTester((new Application(self::$kernel))->find('doctrine:migrations:execute'));
        self::assertSame(0, $comando->execute(['versions' => ['DoctrineMigrations\\Version20261215130000'], '--up' => true], ['interactive' => false]));
        self::assertSame($antes, $colunas(), 'up devolve só a coluna da marca');
        self::assertSame('YES', $banco->fetchOne("SELECT is_nullable FROM information_schema.columns WHERE table_schema = 'voto' AND table_name = 'assembleia_unidade' AND column_name = 'marca_corrigir'"));
    }
}
