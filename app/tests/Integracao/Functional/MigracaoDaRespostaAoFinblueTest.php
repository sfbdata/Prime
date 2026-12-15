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
 * Migration da resposta a "Enviar ao FinBlue?" (spec docs-pasta-finblue-1512, B3): quatro colunas em `pasta_documento`,
 * todas anuláveis e sem padrão, para a tabela grande não ser reescrita. O down só tira as quatro.
 */
#[CoversNothing]
final class MigracaoDaRespostaAoFinblueTest extends KernelTestCase
{
    private const VERSAO = 'DoctrineMigrations\\Version20261215140000';
    private const COLUNAS = [
        'finblue_enviar' => 'boolean',
        'finblue_respondido_em' => 'timestamp without time zone',
        'finblue_respondido_por_id' => 'integer',
        'finblue_tipo' => 'character varying',
    ];

    #[TestDox('up deixa as quatro colunas anuláveis e sem padrão, com a FK em SET NULL; down tira só elas')]
    public function testUpEDown(): void
    {
        self::bootKernel();
        $this->conferirNoAr($this->banco());

        self::assertSame(0, $this->executar('--down'));
        $banco = $this->banco();
        self::assertSame([], $this->colunas($banco), 'o down tira as quatro colunas');
        self::assertNull($this->regraDaFk($banco));
        self::assertSame(1, (int) $banco->fetchOne("SELECT COUNT(*) FROM information_schema.columns WHERE table_name = 'pasta_documento' AND column_name = 'assinado_por_id'"), 'o resto da tabela continua');

        self::ensureKernelShutdown();
        self::bootKernel();
        self::assertSame(0, $this->executar('--up'));
        $this->conferirNoAr($this->banco());
    }

    private function conferirNoAr(Connection $banco): void
    {
        $colunas = $this->colunas($banco);
        self::assertSame(self::COLUNAS, array_column($colunas, 'data_type', 'column_name'));
        self::assertSame(['YES'], array_values(array_unique(array_column($colunas, 'is_nullable'))));
        // O PostgreSQL guarda o DEFAULT NULL de alguns tipos como `NULL::tipo`: é o mesmo que não ter padrão.
        foreach (array_column($colunas, 'column_default') as $padrao) {
            self::assertStringStartsWith('NULL', $padrao ?? 'NULL');
        }
        self::assertSame('n', $this->regraDaFk($banco), 'a pessoa sair do sistema não apaga o documento nem a resposta');
    }

    /** @return list<array<string, mixed>> */
    private function colunas(Connection $banco): array
    {
        return $banco->fetchAllAssociative(
            "SELECT column_name, data_type, is_nullable, column_default FROM information_schema.columns
              WHERE table_name = 'pasta_documento' AND column_name LIKE 'finblue%' ORDER BY column_name",
        );
    }

    private function regraDaFk(Connection $banco): ?string
    {
        $regra = $banco->fetchOne("SELECT confdeltype FROM pg_constraint WHERE conname = 'fk_69d2b381bdbbd23e'");

        return $regra === false ? null : (string) $regra;
    }

    private function executar(string $sentido): int
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('doctrine:migrations:execute'));

        return $tester->execute(['versions' => [self::VERSAO], $sentido => true], ['interactive' => false]);
    }

    private function banco(): Connection
    {
        return static::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }
}
