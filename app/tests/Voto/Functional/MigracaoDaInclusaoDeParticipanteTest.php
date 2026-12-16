<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261216130000;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

#[CoversClass(Version20261216130000::class)]
final class MigracaoDaInclusaoDeParticipanteTest extends KernelTestCase
{
    private const NA_UNIDADE = ['inclusao_hash', 'inclusao_motivo', 'incluida_em', 'incluida_por_nome', 'versao_da_lista'];

    #[TestDox('down tira só as colunas da inclusão e o índice; up devolve tudo, com a versão 1 de padrão')]
    public function testDownUp(): void
    {
        $banco = $this->banco();
        [$unidade, $pauta] = [self::colunas($banco, 'assembleia_unidade'), self::colunas($banco, 'assembleia_pauta')];

        $this->migrar('--down');
        self::assertSame(array_values(array_diff($unidade, self::NA_UNIDADE)), self::colunas($banco, 'assembleia_unidade'));
        self::assertSame(array_values(array_diff($pauta, ['versao_da_lista'])), self::colunas($banco, 'assembleia_pauta'));
        self::assertFalse(self::indice($banco));

        // Outro boot: a mesma migration não roda duas vezes na mesma instância (fica congelada).
        self::ensureKernelShutdown();
        $banco = $this->banco();
        $this->migrar('--up');
        self::assertSame($unidade, self::colunas($banco, 'assembleia_unidade'));
        self::assertSame($pauta, self::colunas($banco, 'assembleia_pauta'));
        self::assertStringContainsString('WHERE (versao_da_lista > 1)', (string) self::indice($banco));
        $padrao = "SELECT is_nullable || ' ' || coalesce(column_default, '') FROM information_schema.columns WHERE table_schema = 'voto' AND table_name = ? AND column_name = 'versao_da_lista'";
        self::assertSame('NO 1', $banco->fetchOne($padrao, ['assembleia_unidade']));
        self::assertSame('YES ', $banco->fetchOne($padrao, ['assembleia_pauta']));
    }

    private function banco(): Connection
    {
        self::bootKernel();

        return static::getContainer()->get(EntityManagerInterface::class)->getConnection();
    }

    private function migrar(string $sentido): void
    {
        self::assertNotNull(self::$kernel);
        $comando = new CommandTester((new Application(self::$kernel))->find('doctrine:migrations:execute'));
        self::assertSame(0, $comando->execute(['versions' => ['DoctrineMigrations\\Version20261216130000'], $sentido => true], ['interactive' => false]));
    }

    /** @return list<string> */
    private static function colunas(Connection $banco, string $tabela): array
    {
        return array_map(strval(...), $banco->fetchFirstColumn("SELECT column_name FROM information_schema.columns WHERE table_schema = 'voto' AND table_name = ? ORDER BY column_name", [$tabela]));
    }

    private static function indice(Connection $banco): mixed
    {
        return $banco->fetchOne("SELECT indexdef FROM pg_indexes WHERE schemaname = 'voto' AND indexname = 'uniq_voto_assembleia_unidade_versao'");
    }
}
