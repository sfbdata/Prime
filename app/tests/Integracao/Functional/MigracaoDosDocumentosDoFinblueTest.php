<?php

declare(strict_types=1);

namespace App\Tests\Integracao\Functional;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Migration das chaves de documentos da pasta enviados ao FinBlue (spec docs-pasta-finblue-1512, B1): três colunas em
 * `integracao_finblue`, padrão desligado e `referencia`. O down só tira as três.
 */
#[CoversNothing]
final class MigracaoDosDocumentosDoFinblueTest extends KernelTestCase
{
    private const VERSAO = 'DoctrineMigrations\\Version20261215120000';
    private const COLUNAS = ['envia_contrato', 'envia_identificacao', 'modo_dos_documentos'];

    #[TestDox('up deixa as três colunas NOT NULL com padrão desligado e referencia; down tira só elas')]
    public function testUpEDown(): void
    {
        self::bootKernel();
        $banco = $this->banco();
        $colunas = $banco->fetchAllAssociative(
            "SELECT column_name, is_nullable, column_default, character_maximum_length FROM information_schema.columns
              WHERE table_name = 'integracao_finblue' AND column_name IN ('envia_contrato', 'envia_identificacao', 'modo_dos_documentos') ORDER BY column_name",
        );
        self::assertSame(['envia_contrato', 'envia_identificacao', 'modo_dos_documentos'], array_column($colunas, 'column_name'));
        self::assertSame(['NO', 'NO', 'NO'], array_column($colunas, 'is_nullable'));
        self::assertSame(['false', 'false', "'referencia'::character varying"], array_column($colunas, 'column_default'));
        self::assertSame(10, (int) $colunas[2]['character_maximum_length']);

        self::assertSame(0, $this->executar('--down'));
        $banco = $this->banco();
        self::assertSame(0, $this->contar($banco), 'o down tira as três colunas');
        self::assertSame(1, (int) $banco->fetchOne("SELECT COUNT(*) FROM information_schema.columns WHERE table_name = 'integracao_finblue' AND column_name = 'estado'"), 'o resto da tabela continua');

        self::ensureKernelShutdown();
        self::bootKernel();
        self::assertSame(0, $this->executar('--up'));
        self::assertSame(3, $this->contar($this->banco()));
    }

    private function executar(string $sentido): int
    {
        $application = new Application(self::$kernel);
        $tester = new CommandTester($application->find('doctrine:migrations:execute'));

        return $tester->execute(['versions' => [self::VERSAO], $sentido => true], ['interactive' => false]);
    }

    private function banco(): Connection
    {
        return static::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }

    private function contar(Connection $banco): int
    {
        return (int) $banco->fetchOne(
            "SELECT COUNT(*) FROM information_schema.columns WHERE table_name = 'integracao_finblue' AND column_name IN ('" . implode("', '", self::COLUNAS) . "')",
        );
    }
}
