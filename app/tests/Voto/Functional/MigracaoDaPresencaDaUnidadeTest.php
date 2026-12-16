<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use App\Tests\Factory\Voto\UnidadeDaAssembleiaFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Test\Factories;

/** A `Version20261216140000` desce e sobe de verdade, dentro da transação do DAMA, com uma unidade já gravada. */
#[CoversNothing]
#[Group('voto')]
final class MigracaoDaPresencaDaUnidadeTest extends KernelTestCase
{
    use Factories;

    private const COLUNAS = ['link_aberto_em', 'presente_em'];

    #[TestDox('down tira só as duas colunas da presença; up as devolve nulas, e a unidade gravada continua lá')]
    public function testDownEUp(): void
    {
        self::bootKernel();
        $id = (int) UnidadeDaAssembleiaFactory::createOne()->_real()->getId();
        $antes = $this->colunas();
        self::assertSame(self::COLUNAS, array_values(array_intersect($antes, self::COLUNAS)));

        $this->executar('--down');
        self::assertSame(array_values(array_diff($antes, self::COLUNAS)), $this->colunas());

        // Outro boot: a mesma migration não roda duas vezes na mesma instância (fica congelada).
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->executar('--up');
        self::assertSame($antes, $this->colunas());
        self::assertSame(['link_aberto_em' => null, 'presente_em' => null], $this->banco()->fetchAssociative('SELECT link_aberto_em, presente_em FROM voto.assembleia_unidade WHERE id = ?', [$id]));
    }

    private function executar(string $sentido): void
    {
        $comando = new CommandTester((new Application(self::$kernel))->find('doctrine:migrations:execute'));
        self::assertSame(0, $comando->execute(['versions' => ['DoctrineMigrations\\Version20261216140000'], $sentido => true], ['interactive' => false]));
    }

    /** @return list<string> */
    private function colunas(): array
    {
        return $this->banco()->fetchFirstColumn("SELECT column_name FROM information_schema.columns WHERE table_schema = 'voto' AND table_name = 'assembleia_unidade' ORDER BY column_name");
    }

    private function banco(): Connection
    {
        return static::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}
