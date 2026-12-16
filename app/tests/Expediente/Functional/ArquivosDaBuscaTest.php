<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Permission\ResourceAccess;
use App\Entity\Tenant\Tenant;
use App\Expediente\Controller\ArquivosDaBuscaController;
use App\Expediente\UseCase\BuscarArquivosDoExpedienteUseCase;
use App\Pasta\Entity\AbaDaPasta;
use App\Pasta\Entity\AbaOcultaDaPasta;
use App\Pasta\Entity\NivelDeAcesso;
use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\PastaCompartilhamento;
use App\Pasta\Entity\PastaDocumento;
use App\Pasta\Entity\PastaProcesso;
use App\Pasta\Entity\PastaSecao;
use App\Pasta\Entity\PermissoesDoCompartilhamento;
use App\Pasta\Repository\ArquivosPorNomeRepository;
use App\Processo\Entity\Processo;
use App\Shared\Doctrine\DQL\NomeDeBusca;
use App\Tests\Factory\Cliente\ClientePFFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Pasta\Functional\CriaCenarioDoCadeadoFuncionalTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A seção "Arquivos com esse nome" da busca do Expediente. A regra que manda: a busca mostra o arquivo se, e só se, a aba
 * Documentos da pasta o mostra para a mesma pessoa.
 */
#[CoversClass(ArquivosDaBuscaController::class)]
#[CoversClass(BuscarArquivosDoExpedienteUseCase::class)]
#[CoversClass(ArquivosPorNomeRepository::class)]
#[CoversClass(NomeDeBusca::class)]
final class ArquivosDaBuscaTest extends JusPrimeWebTestCase
{
    use CriaCenarioDoCadeadoFuncionalTrait;

    private const VE_PASTAS = ['modules.expediente.view', 'modules.pastas.view', 'resources.pasta.view'];
    private const SO_A_TELA = ['modules.expediente.view', 'modules.pastas.view'];

    private Tenant $tenant;
    private User $primario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararCliente();
        [$this->primario, $this->tenant] = $this->criarEscritorio();
    }

    #[TestDox('paridade: cada pessoa acha na busca exatamente os arquivos que a aba Documentos de cada pasta mostra para ela')]
    public function testParidadeComAAbaDocumentos(): void
    {
        $comum        = $this->criarColaborador($this->tenant, 'Carlos Comum', self::VE_PASTAS);
        $naGrade      = $this->criarColaborador($this->tenant, 'Gina Grade', self::VE_PASTAS);
        $restrito     = $this->criarColaborador($this->tenant, 'Rita Restrita', self::VE_PASTAS);
        $semPastas    = $this->criarColaborador($this->tenant, 'Sergio Sem Pastas', self::SO_A_TELA);
        $comLiberacao = $this->criarColaborador($this->tenant, 'Lia Liberada', self::SO_A_TELA);
        $this->vinculoDe($restrito)->getTenantRole()?->restringirAsPastasSobResponsabilidade('Prospectador');

        // O Master entra por um vínculo cujo perfil não dá nada: passa só pelo papel global.
        $master = $this->criarColaborador($this->tenant, 'Marta Master', []);
        $master->setRoles(['ROLE_SUPER_ADMIN']);

        $pastas = $this->montarAsPastas($naGrade, $restrito, $comLiberacao);

        $tudo = ['livre', 'na subpasta', 'contrato sem financeiro', 'sem financeiro', 'sem documentos', 'todos', 'por pessoa', 'da restrita', 'compartilhada', 'liberada', 'liberada e trancada', 'em segredo'];
        $esperado = [
            'Master'            => [$master, $tudo],
            'primário'          => [$this->primario, $tudo],
            'comum'             => [$comum, ['livre', 'na subpasta', 'sem financeiro', 'da restrita', 'compartilhada', 'liberada', 'em segredo']],
            'na grade'          => [$naGrade, ['livre', 'na subpasta', 'sem financeiro', 'por pessoa', 'da restrita', 'compartilhada', 'liberada', 'em segredo']],
            'restrita'          => [$restrito, ['da restrita', 'compartilhada']],
            'perfil sem pastas' => [$semPastas, []],
            'com liberação'     => [$comLiberacao, ['liberada']],
        ];
        foreach ($esperado as $quem => [$pessoa, $rotulos]) {
            $this->entrar($pessoa, $this->tenant);
            $naBusca = $this->nomesNaBusca('PARIDADE');
            $nasAbas = $this->nomesNasAbas($pastas, 'PARIDADE');
            self::assertSame($nasAbas, $naBusca, $quem . ': a busca e a aba Documentos discordam');
            $nomes = array_map(static fn (string $r): string => 'PARIDADE ' . $r . '.pdf', $rotulos);
            sort($nomes);
            self::assertSame($nomes, $naBusca, $quem);
        }
    }

    #[TestDox('nada de outro escritório, da lixeira ou de pasta excluída aparece, nem para o primário')]
    public function testForaOQueNaoEstaVivoNemEDoEscritorio(): void
    {
        [$outroPrimario, $outro] = $this->criarEscritorio();
        $pasta = $this->criarPasta($this->tenant);
        $this->documento($pasta, 'VIVO.pdf');
        $this->documento($pasta, 'VIVO na lixeira.pdf')->marcarExcluido($this->primario, new \DateTimeImmutable());
        $secao = $this->subpasta($pasta, 'Excluída');
        $this->documento($pasta, 'VIVO em subpasta excluida.pdf', $secao);
        $secao->marcarExcluido($this->primario, new \DateTimeImmutable());
        $apagada = $this->criarPasta($this->tenant);
        $this->documento($apagada, 'VIVO de pasta excluida.pdf');
        $apagada->marcarExcluida($this->primario, new \DateTimeImmutable());
        $this->documento($this->criarPasta($outro), 'VIVO de outro.pdf');
        $this->em()->flush();

        $this->entrar($this->primario, $this->tenant);
        self::assertSame(['VIVO.pdf'], $this->nomesNaBusca('vivo'));
        $this->entrar($outroPrimario, $outro);
        self::assertSame(['VIVO de outro.pdf'], $this->nomesNaBusca('vivo'));
    }

    /** @return iterable<string, array{0: string, 1: list<string>}> */
    public static function termos(): iterable
    {
        yield 'sem acento acha com acento' => ['procuracao', ['Procuração.pdf', "Procurac\u{0327}a\u{0303}o do Mac.pdf"]];
        yield 'com acento e caixa acha os dois' => ['PROCURAÇÃO', ['Procuração.pdf', "Procurac\u{0327}a\u{0303}o do Mac.pdf"]];
        yield 'acento separado na busca' => ["procurac\u{0327}a\u{0303}o", ['Procuração.pdf', "Procurac\u{0327}a\u{0303}o do Mac.pdf"]];
        yield 'porcento é letra' => ['100%', ['acordo 100%.pdf']];
        yield 'sublinhado é letra' => ['a_b', ['a_b.txt']];
        yield 'barra invertida é letra' => ['c\\d', ['c\\d.txt']];
        yield 'espaços das pontas não contam' => ['  axb  ', ['axb.txt']];
        yield 'aspas não quebram' => ["d'agua", ["caixa d'água.png"]];
        yield 'uma letra não busca' => ['a', []];
        yield 'vazio não busca' => ['   ', []];
        yield 'nada com esse nome' => ['inexistente', []];
    }

    /** @param list<string> $esperado */
    #[TestDox('a busca por nome: $_dataName')]
    #[DataProvider('termos')]
    public function testPrecisao(string $termo, array $esperado): void
    {
        $pasta = $this->criarPasta($this->tenant);
        foreach (['Procuração.pdf', "Procurac\u{0327}a\u{0303}o do Mac.pdf", 'acordo 100%.pdf', 'acordo 1000.pdf', 'a_b.txt', 'axb.txt', 'c\\d.txt', "caixa d'água.png"] as $nome) {
            $this->documento($pasta, $nome);
        }
        $this->em()->flush();
        $this->entrar($this->primario, $this->tenant);

        sort($esperado);
        self::assertSame($esperado, $this->nomesNaBusca($termo));
    }

    #[TestDox('a linha tem o arranjo e os textos do desenho e leva ao arquivo dentro da pasta')]
    public function testLinhaDoDesenho(): void
    {
        $cliente = ClientePFFactory::createOne(['tenant' => $this->tenant, 'nomeCompleto' => 'Simone Moura'])->_real();
        $pasta = $this->criarPasta($this->tenant);
        $pasta->setNup('1365')->addCliente($cliente);
        $doc = $this->documento($pasta, 'Laudo.PDF', $this->subpasta($pasta, 'Fotos', $this->subpasta($pasta, 'Provas')), 187392);
        $doc->marcarModificadoEm(new \DateTimeImmutable('2025-01-27 10:00'));
        $this->em()->flush();
        $this->entrar($this->primario, $this->tenant);

        $pagina = $this->buscar('laudo');

        self::assertSame('ARQUIVOS COM ESSE NOME', $pagina->filter('.exp-arq > .exp-arq-cab > .exp-arq-titulo')->text());
        self::assertSame('1', $pagina->filter('.exp-arq > .exp-arq-cab > .exp-arq-resumo')->text());
        self::assertCount(0, $pagina->filter('.exp-arq-mais'));
        $linha = $pagina->filter('.exp-arq > .exp-arq-lista > a.exp-arq-linha');
        self::assertCount(1, $linha);
        self::assertSame(sprintf('/pasta/%d?pex_doc=%d#documentos', $pasta->getId(), $doc->getId()), $linha->attr('href'));
        self::assertCount(1, $linha->filter('a > i.bi-file-earmark-text.exp-arq-ic--documento'));
        self::assertSame('Laudo.PDF', $linha->filter('a > .exp-arq-meio > b.exp-arq-nome')->text());
        self::assertSame('PROVAS/FOTOS/ Pasta 1365 · ' . $cliente->getNomeExibicao(), $linha->filter('.exp-arq-meio > .exp-arq-onde')->text());
        self::assertSame('documento · 183 KB · 27/01/2025', $linha->filter('a > .exp-arq-det')->text());
        self::assertCount(1, $linha->filter('a > i.bi-chevron-right'));
    }

    #[TestDox('40 por vez, na ordem do desenho, e "Mostrar mais" continua de onde parou sem repetir')]
    public function testMostrarMais(): void
    {
        $velha = $this->criarPasta($this->tenant);
        $velha->setNup('9');
        $nova = $this->criarPasta($this->tenant);
        $nova->setNup('10');
        for ($i = 0; $i < 45; ++$i) {
            $this->documento($velha, 'igual.pdf');
        }
        $this->documento($nova, 'igual B.pdf');
        $this->documento($nova, 'Igual á.pdf');
        $this->em()->flush();
        $this->entrar($this->primario, $this->tenant);

        $primeira = $this->buscar('igual');
        self::assertSame('mostrando 40 de 47', $primeira->filter('.exp-arq-resumo')->text());
        self::assertSame('40', $primeira->filter('.exp-arq')->attr('data-proximo'));
        self::assertCount(1, $primeira->filter('.exp-arq > button.exp-arq-mais'));
        $links = $primeira->filter('.exp-arq-linha')->each(static fn (Crawler $l): string => (string) $l->attr('href'));
        self::assertCount(40, $links);
        // A pasta 10 antes da 9 (número, e não texto) e, nela, o "á" antes do "B".
        self::assertSame(['Igual á.pdf', 'igual B.pdf'], \array_slice($primeira->filter('.exp-arq-nome')->each(static fn (Crawler $n): string => $n->text()), 0, 2));

        $segunda = $this->buscar('igual', 40);
        self::assertSame('47', $segunda->filter('.exp-arq-resumo')->text());
        self::assertNull($segunda->filter('.exp-arq')->attr('data-proximo'));
        array_push($links, ...$segunda->filter('.exp-arq-linha')->each(static fn (Crawler $l): string => (string) $l->attr('href')));
        self::assertCount(47, array_unique($links));

        self::assertCount(0, $this->buscar('igual', 47)->filter('.exp-arq'));
        self::assertCount(40, $this->buscar('igual', -5)->filter('.exp-arq-linha'));
    }

    #[TestDox('o total não conta o arquivo que a pessoa não pode ver')]
    public function testTotalSoDoQueAPessoaVe(): void
    {
        $comum = $this->criarColaborador($this->tenant, 'Carlos Comum', self::VE_PASTAS);
        $aberta = $this->criarPasta($this->tenant);
        $trancada = $this->criarPasta($this->tenant);
        $semAba = $this->criarPasta($this->tenant);
        for ($i = 0; $i < 42; ++$i) {
            $this->documento($aberta, 'conta.pdf');
        }
        for ($i = 0; $i < 3; ++$i) {
            $this->documento($trancada, 'conta.pdf');
            $this->documento($semAba, 'conta.pdf');
        }
        $this->trancar($trancada, $this->primario);
        $this->em()->persist(AbaOcultaDaPasta::paraTodaAEquipe($this->tenant, $semAba, AbaDaPasta::Documentos, $this->primario, new \DateTimeImmutable()));
        $this->em()->flush();

        $this->entrar($this->primario, $this->tenant);
        self::assertSame('mostrando 40 de 48', $this->buscar('conta')->filter('.exp-arq-resumo')->text());
        $this->entrar($comum, $this->tenant);
        self::assertSame('mostrando 40 de 42', $this->buscar('conta')->filter('.exp-arq-resumo')->text());
    }

    #[TestDox('acima de 1000 arquivos, o total aparece como "1000+"')]
    public function testTetoDaContagem(): void
    {
        $pasta = $this->criarPasta($this->tenant);
        $molde = $this->documento($pasta, 'muitos.pdf');
        $this->em()->flush();
        $repetir = fn (int $n) => $this->em()->getConnection()->executeStatement(
            'INSERT INTO pasta_documento (id, titulo, categoria, caminho_arquivo, nome_original, mime_type, tamanho_bytes, uploaded_at, pasta_id, tenant_id, ordem)'
            . " SELECT nextval('pasta_documento_id_seq'), titulo, categoria, caminho_arquivo, nome_original, mime_type, tamanho_bytes, uploaded_at, pasta_id, tenant_id, ordem"
            . ' FROM pasta_documento, generate_series(1, ' . $n . ') WHERE id = ' . $molde->getId(),
        );
        $this->entrar($this->primario, $this->tenant);

        $repetir(999);
        self::assertSame('mostrando 40 de 1000', $this->buscar('muitos')->filter('.exp-arq-resumo')->text());
        $repetir(1);
        self::assertSame('mostrando 40 de 1000+', $this->buscar('muitos')->filter('.exp-arq-resumo')->text());
    }

    #[TestDox('o número de consultas não cresce com as pastas nem com os arquivos')]
    public function testConsultasNaoCrescem(): void
    {
        $this->encher(1, 'lote pequeno.pdf');
        $this->encher(10, 'lote grande.pdf');
        $this->entrar($this->primario, $this->tenant);
        $this->consultas('lote'); // aquecimento: a primeira requisição guarda na sessão o que é de uma vez só
        [$comUm, $linhasUm] = $this->consultas('lote pequeno');
        [$comDez, $linhasDez] = $this->consultas('lote grande');

        self::assertSame([1, 10], [$linhasUm, $linhasDez]);
        self::assertSame($comUm, $comDez);
    }

    #[TestDox('sem o módulo Expediente é 403; aberta direto no navegador, volta ao Expediente')]
    public function testPorta(): void
    {
        $this->entrar($this->primario, $this->tenant);
        $this->client->request('GET', '/expediente/painel/arquivos?busca=laudo');
        self::assertResponseRedirects('/expediente');

        $this->entrar($this->criarColaborador($this->tenant, 'Fora', ['modules.pastas.view', 'resources.pasta.view']), $this->tenant);
        $this->client->xmlHttpRequest('GET', '/expediente/painel/arquivos?busca=laudo');
        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('a seção fica no cartão do Acervo geral, depois da lista e fora dela; no painel do marcador, não existe')]
    public function testLugarNaTela(): void
    {
        $this->entrar($this->primario, $this->tenant);
        $this->client->xmlHttpRequest('GET', '/expediente/painel/acervo-geral');
        self::assertResponseIsSuccessful();
        // Sem os scripts da lista: o HTML dentro deles confunde o leitor de HTML do teste (no navegador, não).
        $html = (string) preg_replace('#<script\b.*?</script>#s', '', (string) $this->client->getResponse()->getContent());
        $crawler = new Crawler($html);

        self::assertCount(1, $crawler->filter('.exp-painel > #pastas-resultado + #arquivos-resultado'));
        self::assertSame('/expediente/painel/arquivos', $crawler->filter('#arquivos-resultado')->attr('data-url'));
        self::assertSame('Nenhuma pasta com esse nome. Veja abaixo os arquivos que batem com a busca.', $crawler->filter('#arquivos-resultado')->attr('data-vazio'));
        $marcador = (string) file_get_contents(dirname(__DIR__, 3) . '/templates/expediente/_painel_marcador.html.twig');
        self::assertStringNotContainsString('arquivos-resultado', $marcador);
    }

    /** @return list<Pasta> */
    private function montarAsPastas(User $naGrade, User $restrito, User $comLiberacao): array
    {
        $agora = new \DateTimeImmutable();
        $p = [];
        foreach (['livre', 'sem financeiro', 'sem documentos', 'todos', 'por pessoa', 'da restrita', 'compartilhada', 'liberada', 'liberada e trancada', 'em segredo'] as $rotulo) {
            $p[$rotulo] = $this->criarPasta($this->tenant, 'CLIENTE ' . $rotulo);
            $this->documento($p[$rotulo], 'PARIDADE ' . $rotulo . '.pdf');
        }
        $this->documento($p['livre'], 'PARIDADE na subpasta.pdf', $this->subpasta($p['livre'], 'Provas'));
        $this->documento($p['sem financeiro'], 'PARIDADE contrato sem financeiro.pdf')->setCategoria(PastaDocumento::CATEGORIA_CONTRATO);
        $this->em()->persist(AbaOcultaDaPasta::paraTodaAEquipe($this->tenant, $p['sem financeiro'], AbaDaPasta::Financeiro, $this->primario, $agora));
        $this->em()->persist(AbaOcultaDaPasta::paraTodaAEquipe($this->tenant, $p['sem documentos'], AbaDaPasta::Documentos, $this->primario, $agora));
        $this->trancar($p['todos'], $this->primario);
        $this->trancar($p['por pessoa'], $this->primario, [[$naGrade, NivelDeAcesso::Visualizar]]);
        $p['da restrita']->setResponsavel($restrito);
        $this->em()->persist(PastaCompartilhamento::interno($p['compartilhada'], $this->primario, $restrito, new PermissoesDoCompartilhamento(), null, null, $agora->modify('-2 days')));
        $this->trancar($p['liberada e trancada'], $this->primario);
        $this->liberar($comLiberacao, $p['liberada']);
        $this->liberar($comLiberacao, $p['liberada e trancada']);
        $this->porEmSegredo($p['em segredo']);
        $this->em()->flush();

        return array_values($p);
    }

    /** O segredo de justiça não esconde documento de ninguém na tela da pasta; a busca segue a aba. */
    private function porEmSegredo(Pasta $pasta): void
    {
        $processo = new Processo();
        $processo->setNumeroProcesso('0700123-45.2026.8.07.0001');
        $processo->setTenant($this->tenant);
        $processo->setNivelSigilo(5);
        self::assertTrue($processo->emSegredoDeJustica());
        $this->em()->persist($processo);
        $this->em()->persist(new PastaProcesso($pasta, $processo, $this->primario));
    }

    private function liberar(User $pessoa, Pasta $pasta): void
    {
        $acesso = new ResourceAccess();
        $acesso->setUser($pessoa);
        $acesso->setTenant($this->tenant);
        $acesso->setResourceType(ResourceAccess::RESOURCE_PASTA);
        $acesso->setResourceId((int) $pasta->getId());
        $acesso->setCanView(true);
        $this->em()->persist($acesso);
    }

    private function vinculoDe(User $pessoa): UserTenant
    {
        $vinculo = $this->em()->getRepository(UserTenant::class)->findOneBy(['user' => $pessoa, 'tenant' => $this->tenant]);
        self::assertInstanceOf(UserTenant::class, $vinculo);

        return $vinculo;
    }

    private function documento(Pasta $pasta, string $nome, ?PastaSecao $secao = null, int $bytes = 2048): PastaDocumento
    {
        $doc = new PastaDocumento();
        $doc->setTitulo($nome)->setCategoria(PastaDocumento::CATEGORIA_DEMAIS)->setCaminhoArquivo(uniqid('busca_') . '.pdf')
            ->setNomeOriginal($nome)->setMimeType('application/pdf')->setTamanhoBytes($bytes);
        $doc->setPasta($pasta);
        $doc->setSecao($secao);
        $doc->setTenant($pasta->getTenant());
        $this->em()->persist($doc);

        return $doc;
    }

    private function subpasta(Pasta $pasta, string $nome, ?PastaSecao $pai = null): PastaSecao
    {
        $secao = (new PastaSecao())->setPasta($pasta)->setTenant($pasta->getTenant())->setNome($nome)->setPai($pai);
        $this->em()->persist($secao);

        return $secao;
    }

    private function encher(int $quantas, string $nome): void
    {
        for ($i = 0; $i < $quantas; ++$i) {
            $cliente = ClientePFFactory::createOne(['tenant' => $this->tenant])->_real();
            $pasta = $this->criarPasta($this->tenant);
            $pasta->addCliente($cliente);
            $this->documento($pasta, $nome, $this->subpasta($pasta, 'Provas'));
        }
        $this->em()->flush();
    }

    private function buscar(string $termo, int $desde = 0): Crawler
    {
        $this->client->xmlHttpRequest('GET', '/expediente/painel/arquivos?' . http_build_query(['busca' => $termo, 'desde' => $desde]));
        self::assertResponseIsSuccessful();

        return new Crawler('<body>' . $this->client->getResponse()->getContent() . '</body>');
    }

    /** @return list<string> em ordem alfabética */
    private function nomesNaBusca(string $termo): array
    {
        $nomes = $this->buscar($termo)->filter('.exp-arq-nome')->each(static fn (Crawler $n): string => $n->text(null, false));
        sort($nomes);

        return $nomes;
    }

    /**
     * O que a aba Documentos entrega de cada pasta para quem está logado; a pasta recusada não entrega nada.
     *
     * @param list<Pasta> $pastas
     *
     * @return list<string>
     */
    private function nomesNasAbas(array $pastas, string $prefixo): array
    {
        $nomes = [];
        foreach ($pastas as $pasta) {
            $crawler = $this->client->request('GET', '/pasta/' . $pasta->getId());
            $dados = $this->client->getResponse()->getStatusCode() === 200 ? $crawler->filter('script#pexDados') : null;
            if ($dados === null || $dados->count() === 0) {
                continue;
            }
            foreach (json_decode($dados->text(null, false), true, 512, \JSON_THROW_ON_ERROR)['arquivos'] as $arquivo) {
                if (str_starts_with($arquivo['nome'], $prefixo)) {
                    $nomes[] = $arquivo['nome'];
                }
            }
        }
        sort($nomes);

        return $nomes;
    }

    /** @return array{0: int, 1: int} consultas e linhas */
    private function consultas(string $termo): array
    {
        $this->em()->clear();
        $this->client->enableProfiler();
        $linhas = $this->buscar($termo)->filter('.exp-arq-linha')->count();
        $perfil = $this->client->getProfile();
        self::assertNotFalse($perfil);

        return [$perfil->getCollector('db')->getQueryCount(), $linhas];
    }
}
