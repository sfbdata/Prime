<?php

declare(strict_types=1);

namespace App\Tests\Pasta\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Pasta\DTO\AlcanceDosArquivos;
use App\Pasta\Entity\NivelDeAcesso;
use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\PastaDocumento;
use App\Pasta\Entity\PastaSecao;
use App\Pasta\Repository\ArquivosPorNomeRepository;
use App\Service\Tenant\TenantContext;
use App\Tests\Functional\JusPrimeWebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * A busca de arquivos tem dois caminhos, os blocos de pastas e a consulta inteira, e a pessoa não pode notar qual foi: a
 * mesma lista, na mesma ordem, com a mesma permissão.
 */
#[CoversClass(ArquivosPorNomeRepository::class)]
final class ArquivosEmBlocosTest extends JusPrimeWebTestCase
{
    use CriaCenarioDoCadeadoFuncionalTrait;

    private const VE_PASTAS = ['modules.expediente.view', 'modules.pastas.view', 'resources.pasta.view'];

    private Tenant $tenant;
    private User $primario;
    private ArquivosPorNomeRepository $arquivos;
    private int $proximo = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararCliente();
        [$this->primario, $this->tenant] = $this->criarEscritorio();
        $this->arquivos = static::getContainer()->get(ArquivosPorNomeRepository::class);
    }

    #[TestDox('blocos e consulta inteira dão a mesma lista, na mesma ordem, para cada pessoa, tamanho de bloco e página')]
    public function testMesmaListaNosDoisCaminhos(): void
    {
        $comum = $this->criarColaborador($this->tenant, 'Carlos Comum', self::VE_PASTAS);
        $naGrade = $this->criarColaborador($this->tenant, 'Gina Grade', self::VE_PASTAS);
        $restrito = $this->criarColaborador($this->tenant, 'Rita Restrita', self::VE_PASTAS);
        $this->em()->getRepository(UserTenant::class)->findOneBy(['user' => $restrito])?->getTenantRole()?->restringirAsPastasSobResponsabilidade('Prospectador');
        $p = $this->montar($naGrade, $restrito);

        $tudo = new AlcanceDosArquivos(null, [], []);
        $casos = [
            'primário' => [$this->primario, $tudo, 22],
            'comum' => [$comum, $tudo, 16],
            'na grade' => [$naGrade, $tudo, 19],
            'restrito' => [$restrito, $tudo, 3],
            'só as liberadas' => [$comum, new AlcanceDosArquivos([(int) $p['10']->getId(), (int) $p['todos']->getId()], [], []), 3],
            'abas ocultas' => [$comum, new AlcanceDosArquivos(null, [(int) $p['10']->getId()], [(int) $p['9']->getId()]), 12],
        ];
        foreach ($casos as $caso => [$pessoa, $alcance, $quantos]) {
            $this->naSessaoDe($pessoa);
            $inteira = $this->arquivos->paginaInteira('lote', $pessoa, $this->tenant, $alcance, 0, 100);
            self::assertCount($quantos, $inteira, $caso);
            foreach ([[1, 1, 100], [2, 3, 100], [4, 100], [100]] as $blocos) {
                foreach ([[0, 100], [0, 5], [3, 4], [5, 1], [$quantos - 1, 5], [$quantos, 5]] as [$desde, $limite]) {
                    self::assertEquals(
                        \array_slice($inteira, $desde, $limite),
                        $this->arquivos->paginaEmBlocos('lote', $pessoa, $this->tenant, $alcance, $desde, $limite, $blocos),
                        sprintf('%s, blocos %s, desde %d, limite %d', $caso, implode('+', $blocos), $desde, $limite),
                    );
                }
            }
        }
    }

    #[TestDox('pasta que a pessoa não alcança, apagada ou de outro escritório não ocupa lugar no bloco')]
    public function testBlocoSoComPastasDaPessoa(): void
    {
        $comum = $this->criarColaborador($this->tenant, 'Carlos Comum', self::VE_PASTAS);
        $restrito = $this->criarColaborador($this->tenant, 'Rita Restrita', self::VE_PASTAS);
        $this->em()->getRepository(UserTenant::class)->findOneBy(['user' => $restrito])?->getTenantRole()?->restringirAsPastasSobResponsabilidade('Prospectador');
        $p = $this->montar($comum, $restrito);
        [, $outro] = $this->criarEscritorio();
        $this->criarPasta($outro)->setNup('9999');
        $this->em()->flush();
        $pastas = fn (User $pessoa, AlcanceDosArquivos $alcance, int $bloco): array => array_values(array_unique(array_column(
            $this->arquivos->paginaEmBlocos('lote', $pessoa, $this->tenant, $alcance, 0, 4, [$bloco]) ?? [],
            'pastaId',
        )));

        // Pela ordem: 9999 (outro escritório), 2026/3, 99 (vazia), 60 (na lixeira), 50 (trancada), 10 (a mais nova), 10...
        // Três pastas bastam para as 4 linhas, se nenhuma das que ela não alcança entrar na conta.
        $this->naSessaoDe($comum);
        self::assertSame([(int) $p['2026/3']->getId(), (int) $p['10 de novo']->getId()], $pastas($comum, new AlcanceDosArquivos(null, [], []), 3));
        self::assertSame([(int) $p['2026/3']->getId(), (int) $p['10']->getId()], $pastas($comum, new AlcanceDosArquivos(null, [(int) $p['10 de novo']->getId()], []), 3));
        self::assertSame([(int) $p['9']->getId()], $pastas($comum, new AlcanceDosArquivos([(int) $p['9']->getId()], [], []), 1));
        $this->naSessaoDe($restrito);
        self::assertSame([(int) $p['da restrita']->getId()], $pastas($restrito, new AlcanceDosArquivos(null, [], []), 1));
    }

    #[TestDox('os blocos têm teto: o que eles não alcançam vai para a consulta inteira, e nada se perde')]
    public function testTetoDosBlocos(): void
    {
        $tudo = new AlcanceDosArquivos(null, [], []);
        for ($i = 1; $i <= 6; ++$i) {
            $this->documento($this->pasta((string) (100 + $i)), 'comum.pdf');
        }
        $antiga = $this->pasta('1');
        $this->documento($antiga, 'raro.pdf');
        $this->em()->flush();
        $this->naSessaoDe($this->primario);

        self::assertNull($this->arquivos->paginaEmBlocos('raro', $this->primario, $this->tenant, $tudo, 0, 5, [2, 3]), 'os blocos pararam no teto');
        self::assertSame(['raro.pdf'], array_column($this->arquivos->paginaInteira('raro', $this->primario, $this->tenant, $tudo, 0, 5), 'nome'));
        self::assertCount(5, $this->arquivos->paginaEmBlocos('comum', $this->primario, $this->tenant, $tudo, 0, 5, [2, 3]) ?? [], 'encheu bem no último bloco');
        self::assertNull($this->arquivos->paginaEmBlocos('comum', $this->primario, $this->tenant, $tudo, 1990, 41), 'longe demais na lista');
        self::assertSame([], $this->arquivos->pagina('comum', $this->primario, $this->tenant, $tudo, 1990, 41));
    }

    #[TestDox('com mais pastas que o teto, a busca ainda acha o arquivo da última')]
    public function testAlemDoTetoDeVerdade(): void
    {
        $ultima = $this->pasta('1');
        $this->documento($ultima, 'raro.pdf');
        $this->em()->flush();
        $campos = array_diff($this->em()->getConnection()->fetchFirstColumn("SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'pasta' AND is_generated = 'NEVER'"), ['id', 'nup']);
        $this->em()->getConnection()->executeStatement(sprintf(
            "INSERT INTO pasta (id, nup, %1\$s) SELECT 900000000 + g, '7' || lpad(g::text, 5, '0'), %1\$s FROM pasta, generate_series(1, 510) g WHERE id = %2\$d",
            implode(', ', $campos),
            $ultima->getId(),
        ));
        $this->naSessaoDe($this->primario);

        $tudo = new AlcanceDosArquivos(null, [], []);
        self::assertNull($this->arquivos->paginaEmBlocos('raro', $this->primario, $this->tenant, $tudo, 0, 41));
        self::assertSame([(int) $ultima->getId()], array_column($this->arquivos->pagina('raro', $this->primario, $this->tenant, $tudo, 0, 41), 'pastaId'));
    }

    /** @return array<string, Pasta> */
    private function montar(User $naGrade, User $restrito): array
    {
        $p = [];
        // Número fora de ordem, repetido, com texto e sem número: os desempates todos.
        foreach (['9' => '9', '10' => '10', '10 de novo' => '10', '2026/3' => '2026/3', 'texto' => 'AVULSA', 'todos' => '50', 'por pessoa' => '7', 'da restrita' => '8', 'vazia' => '99', 'na lixeira' => '60'] as $rotulo => $nup) {
            $p[(string) $rotulo] = $this->pasta($nup);
            if ($rotulo !== 'vazia') {
                foreach (['Lote B.pdf', 'lote á.pdf'] as $nome) {
                    $this->documento($p[(string) $rotulo], $nome);
                }
            }
        }
        $this->documento($p['9'], 'lote á.pdf'); // mesmo nome: desempata pelo id
        $this->documento($p['9'], 'contrato do lote.pdf')->setCategoria(PastaDocumento::CATEGORIA_CONTRATO);
        $this->documento($p['10'], 'outro nome.pdf');
        $this->documento($p['por pessoa'], 'lote C.pdf');
        $this->documento($p['da restrita'], 'lote C.pdf');
        $this->documento($p['todos'], 'lote C.pdf');
        $this->documento($p['10'], 'lote apagado.pdf')->marcarExcluido($this->primario, new \DateTimeImmutable());
        $secao = (new PastaSecao())->setPasta($p['10'])->setTenant($this->tenant)->setNome('Provas');
        $this->em()->persist($secao);
        $this->documento($p['10'], 'lote na subpasta.pdf')->setSecao($secao);
        $apagada = (new PastaSecao())->setPasta($p['10'])->setTenant($this->tenant)->setNome('Apagada');
        $apagada->marcarExcluido($this->primario, new \DateTimeImmutable());
        $this->em()->persist($apagada);
        $this->documento($p['10'], 'lote da subpasta apagada.pdf')->setSecao($apagada);
        $p['na lixeira']->marcarExcluida($this->primario, new \DateTimeImmutable());
        $p['da restrita']->setResponsavel($restrito);
        $this->trancar($p['todos'], $this->primario);
        $this->trancar($p['por pessoa'], $this->primario, [[$naGrade, NivelDeAcesso::Visualizar]]);
        [, $outro] = $this->criarEscritorio();
        $this->documento($this->criarPasta($outro), 'lote de outro escritorio.pdf');
        $this->em()->flush();

        return $p;
    }

    private function pasta(string $nup): Pasta
    {
        $pasta = $this->criarPasta($this->tenant);
        $pasta->setNup($nup);

        return $pasta;
    }

    private function documento(Pasta $pasta, string $nome): PastaDocumento
    {
        $doc = new PastaDocumento();
        $doc->setTitulo($nome)->setCategoria(PastaDocumento::CATEGORIA_DEMAIS)->setCaminhoArquivo('blocos_' . ++$this->proximo . '.pdf')
            ->setNomeOriginal($nome)->setMimeType('application/pdf')->setTamanhoBytes(2048);
        $doc->setPasta($pasta);
        $doc->setTenant($pasta->getTenant());
        $this->em()->persist($doc);

        return $doc;
    }

    private function naSessaoDe(User $pessoa): void
    {
        static::getContainer()->get(TenantContext::class)->fixarSemSessao($this->tenant, $this->em()->getRepository(UserTenant::class)->findOneBy(['user' => $pessoa, 'tenant' => $this->tenant]));
    }
}
