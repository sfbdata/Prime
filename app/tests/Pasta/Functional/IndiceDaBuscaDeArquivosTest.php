<?php

declare(strict_types=1);

namespace App\Tests\Pasta\Functional;

use App\Pasta\Entity\PastaDocumento;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Query\Query;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use DoctrineMigrations\Version20261216120000;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * O índice da busca de arquivos (Version20261216120000). A migration não é executada aqui: ela roda fora de transação, e
 * descer e subir o índice de verdade mudaria o banco dos outros testes. Confere-se o que ela deixou e o que ela manda.
 */
#[CoversNothing]
final class IndiceDaBuscaDeArquivosTest extends KernelTestCase
{
    private const INDICE = 'idx_pasta_documento_nome_busca';

    private EntityManagerInterface $em;
    private Connection $banco;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->banco = $this->em->getConnection();
    }

    #[TestDox('O índice está válido, e a função dele não varia e acha o acento gravado separado da letra')]
    public function testIndiceEFuncaoNoBanco(): void
    {
        self::assertTrue((bool) $this->banco->fetchOne('SELECT i.indisvalid FROM pg_index i JOIN pg_class c ON c.oid = i.indexrelid WHERE c.relname = ?', [self::INDICE]));
        self::assertSame('i', $this->banco->fetchOne("SELECT provolatile FROM pg_proc WHERE proname = 'nome_de_busca'"));

        // Como na restauração de um backup, que roda sem o `public` no caminho.
        $this->banco->executeStatement("SET LOCAL search_path = ''");
        self::assertSame('procuracao.pdf', $this->banco->fetchOne('SELECT public.nome_de_busca(?)', ["PROCURAC\u{0327}A\u{0303}O.pdf"]));
    }

    #[TestDox('A consulta em DQL usa a mesma expressão do índice')]
    public function testConsultaUsaOIndice(): void
    {
        $sql = $this->em->createQueryBuilder()->select('d.id')->from(PastaDocumento::class, 'd')
            ->where('NOME_DE_BUSCA(d.nomeOriginal) LIKE NOME_DE_BUSCA(:termo)')->getQuery()->getSQL();
        self::assertIsString($sql);

        // Com a tabela quase vazia ler tudo é mais barato: aqui interessa só se o índice serve à consulta.
        $this->banco->executeStatement('SET LOCAL enable_seqscan = off');
        $this->banco->executeStatement('SET LOCAL enable_indexscan = off');
        $plano = implode("\n", $this->banco->fetchFirstColumn('EXPLAIN ' . str_replace('?', "'%procu%'", $sql)));
        self::assertStringContainsString('Bitmap Index Scan on ' . self::INDICE, $plano);
    }

    #[TestDox('O Doctrine não propõe apagar o índice')]
    public function testDoctrineNaoPropoeApagar(): void
    {
        $sql = (new SchemaTool($this->em))->getUpdateSchemaSql($this->em->getMetadataFactory()->getAllMetadata());
        self::assertStringNotContainsStringIgnoringCase(self::INDICE, implode("\n", $sql));
    }

    #[TestDox('A migration não trava a gravação e aceita rodar de novo se parou no meio')]
    public function testMigrationSemTravaERepetivel(): void
    {
        require_once \dirname(__DIR__, 3) . '/migrations/Version20261216120000.php';

        $sobe = new Version20261216120000($this->banco, new NullLogger());
        self::assertFalse($sobe->isTransactional(), 'CONCURRENTLY não roda dentro de transação');
        $sobe->up(new Schema());
        $passos = array_map(static fn (Query $q): string => $q->getStatement(), $sobe->getSql());
        self::assertCount(4, $passos);
        self::assertStringStartsWith('CREATE EXTENSION IF NOT EXISTS', $passos[0]);
        self::assertStringStartsWith('CREATE OR REPLACE FUNCTION', $passos[1]);
        self::assertSame('DROP INDEX CONCURRENTLY IF EXISTS ' . self::INDICE, $passos[2], 'o índice inválido da tentativa anterior sai antes');
        self::assertStringStartsWith('CREATE INDEX CONCURRENTLY ' . self::INDICE, $passos[3]);

        $desce = new Version20261216120000($this->banco, new NullLogger());
        $desce->down(new Schema());
        self::assertSame([
            'DROP INDEX CONCURRENTLY IF EXISTS ' . self::INDICE,
            'DROP FUNCTION IF EXISTS public.nome_de_busca(text)',
            'DROP EXTENSION IF EXISTS pg_trgm',
        ], array_map(static fn (Query $q): string => $q->getStatement(), $desce->getSql()));
    }
}
