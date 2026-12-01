<?php

declare(strict_types=1);

namespace App\Tests\Master\Unit;

use App\Tests\Support\CatalogoPtBr;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Bloco "Caixa de recompensas" da seção Recompensas (pedido M10.3; desenho 05 Perfis 1.2 VS 03.11.26, L416-421 e lógica
 * L1040, L1057, L1255-1260), lido como FOLHA no padrão de {@see PainelRecompensasJsTest}: sem navegador no PHPUnit, prova-se
 * o contrato do recompensas.js, do parcial Twig, do CSS e do catálogo (pt_BR e en simétricos) com o desenho.
 */
#[CoversNothing]
final class PainelCaixaDeRecompensasJsTest extends TestCase
{
    private const RAIZ = __DIR__ . '/../../../';

    private static function arquivo(string $caminho): string
    {
        return (string) file_get_contents(self::RAIZ . $caminho);
    }

    /** @return array<string, string> chave pontilhada => texto, só das folhas */
    private static function achatar(mixed $no, string $prefixo = ''): array
    {
        if (!\is_array($no)) {
            return [$prefixo => (string) $no];
        }
        $folhas = [];
        foreach ($no as $chave => $valor) {
            $folhas += self::achatar($valor, $prefixo === '' ? (string) $chave : $prefixo . '.' . $chave);
        }

        return $folhas;
    }

    /** @return array<string, string> */
    private static function catalogo(string $idioma): array
    {
        $no = $idioma === 'pt_BR' ? CatalogoPtBr::carregar() : Yaml::parseFile(self::RAIZ . 'translations/master/messages+intl-icu.en.yaml');

        return self::achatar($no);
    }

    #[TestDox('os textos do desenho: rótulos do bloco, botões, repasse automático, movimentos e mensagens do servidor')]
    public function testTextosDoDesenho(): void
    {
        $pt = self::catalogo('pt_BR');
        $esperado = [
            'master.recompensas.caixa.rotulo' => 'CAIXA DE RECOMPENSAS',
            'master.recompensas.caixa.aporte' => 'Aporte',
            'master.recompensas.caixa.repassar' => 'Repassar receita do mês',
            'master.recompensas.caixa.repasse_antes' => 'Repasse automático ',
            'master.recompensas.caixa.repasse_depois' => '% das assinaturas e mensalidades regionais',
            'master.recompensas.caixa.movimentos' => 'MOVIMENTOS',
            'master.js.recompensas.caixa.devido' => 'a pagar aos indicadores:',
            'master.js.recompensas.caixa.vazio' => 'Nenhum movimento ainda.',
            'master.js.recompensas.caixa.sem_receita' => 'Sem receita no mês para repassar.',
            'master.js.recompensas.caixa.falta' => 'O caixa ({saldo}) não cobre o saldo a pagar ({devido}). Faça um aporte; pagamentos acima do caixa ficam bloqueados.',
            'master.js.recompensas.caixa.repasse_texto' => 'Repassar {pct}% da receita do mês ({receita}) = {valor} para o caixa?',
        ];
        foreach ($esperado as $chave => $texto) {
            self::assertSame($texto, $pt[$chave] ?? null, $chave);
        }
    }

    #[TestDox('toda chave do caixa no JS e no Twig existe no catálogo, em pt_BR e em en, e as duas línguas têm as mesmas chaves e os mesmos parâmetros')]
    public function testChavesESimetria(): void
    {
        preg_match_all("/\\bT\\('(master\\.js\\.recompensas\\.caixa\\.[a-z_]+)'/", self::arquivo('public/js/master/recompensas.js'), $js);
        preg_match_all("/'(master\\.recompensas\\.caixa\\.[a-z_]+)'\\s*\\|\\s*trans/", self::arquivo('templates/master/_recompensas.html.twig'), $twig);
        self::assertGreaterThan(8, count(array_unique($js[1])));
        self::assertGreaterThan(8, count(array_unique($twig[1])));

        $pt = self::catalogo('pt_BR');
        $en = self::catalogo('en');
        $fonteJs = self::arquivo('public/js/master/recompensas.js');
        foreach (array_keys($pt) as $chave) {
            if (str_starts_with($chave, 'master.js.recompensas.caixa.')) {
                self::assertStringContainsString("'" . $chave . "'", $fonteJs, 'chave do catálogo sem uso no JS: ' . $chave);
            }
        }
        foreach (array_unique([...$js[1], ...$twig[1]]) as $chave) {
            self::assertArrayHasKey($chave, $pt, $chave);
            self::assertArrayHasKey($chave, $en, $chave);
        }
        $doCaixa = static fn (array $c): array => array_filter($c, static fn (string $k): bool => str_contains($k, 'recompensas.caixa.'), \ARRAY_FILTER_USE_KEY);
        self::assertSame(array_keys($doCaixa($pt)), array_keys($doCaixa($en)), 'pt_BR e en simétricos');
        foreach ($doCaixa($pt) as $chave => $texto) {
            preg_match_all('/\{(\w+)\}/', $texto, $a);
            preg_match_all('/\{(\w+)\}/', $en[$chave], $b);
            self::assertEqualsCanonicalizing($a[1], $b[1], 'parâmetros de ' . $chave);
            self::assertNotSame('', trim($en[$chave]), $chave);
        }
    }

    #[TestDox('o JS usa os diálogos da seção (sem prompt, confirm, alert nem localStorage), grava no servidor com o CSRF e não reusa o nome menu.caixa')]
    public function testJsSemAdereçosDoDesenho(): void
    {
        $js = self::arquivo('public/js/master/recompensas.js');

        foreach (['prompt(', 'alert(', 'localStorage'] as $proibido) {
            self::assertStringNotContainsString($proibido, $js, $proibido);
        }
        self::assertSame(1, substr_count($js, 'window.confirm('), 'só o confirm que já existia (aprovar suspeitas); o repasse usa a janela da seção');
        self::assertStringContainsString("caixa: \$('[data-mrc-menu]')", $js, 'menu.caixa continua sendo o menu de contexto');
        self::assertStringContainsString("const cofre = {", $js);
        self::assertStringContainsString("[data-mrc-cofre]", $js);
        self::assertStringContainsString("pedir(aporte ? raiz.dataset.urlCaixaAporte : raiz.dataset.urlCaixaReceita, 'POST'", $js);
        self::assertStringContainsString("pedir(raiz.dataset.urlCaixaRepasse, 'POST', { percentual: Number(texto) })", $js);
        self::assertStringContainsString("'X-CSRF-Token': TOKEN", $js);
        self::assertStringContainsString("{ valor, descricao: cof.origem.value.trim() }", $js, 'o valor vai como o Master digitou, em reais; o servidor lê');
    }

    #[TestDox('o desenho: caixa pelo `caixa` do JSON, saldo vermelho na falta, aviso, dinheiro por BJFormato, movimentos com + verde e menos vermelho, data pelo BJFormato')]
    public function testLogicaDoDesenho(): void
    {
        $js0 = (string) file_get_contents(__DIR__ . '/../../../public/js/master/recompensas.js');
        // Receita nula nas respostas das mutações (só o GET e o repasse a medem): o JS mantém a já lida e refaz o repasse.
        self::assertStringContainsString('d.caixa.receitaCentavos === null && estado && estado.caixa', $js0);

        $js = self::arquivo('public/js/master/recompensas.js');

        self::assertStringContainsString('desenharCofre(d.caixa);', $js);
        self::assertStringContainsString("cofre.saldo.classList.toggle('mrc-cofre-valor-falta', c.falta);", $js);
        self::assertStringContainsString('cofre.falta.hidden = !c.falta;', $js);
        self::assertStringContainsString("window.BJFormato.data(m.em)", $js);
        self::assertStringContainsString("(saida ? '\\u2212 ' : '+ ') + moeda(m.valorCentavos)", $js);
        self::assertStringContainsString("'mrc-cofre-mov-saida' : 'mrc-cofre-mov-entrada'", $js);
        self::assertStringContainsString("estado.caixa.repasseCentavos < 1) { avisar(T('master.js.recompensas.caixa.sem_receita'))", $js, 'sem receita avisa sem abrir a janela');
        self::assertStringContainsString("T('master.js.recompensas.caixa.repasse_texto', { pct: num(c.pct), receita: moeda(c.receitaCentavos), valor: moeda(c.repasseCentavos) })", $js);
        self::assertStringContainsString("cofre.pct.addEventListener('change', gravarPercentual);", $js);
        self::assertStringContainsString("Number(texto) > 100", $js, 'o percentual é conferido de 0 a 100 também aqui');
        self::assertStringContainsString("cofre.aporte.disabled = sim;", $js, 'os botões travam junto com a seção');
        self::assertStringContainsString("e.key !== 'Escape'", $js);
        self::assertStringContainsString("fecharCofre();\n  });", $js, 'Esc fecha a janela do caixa');
    }

    #[TestDox('o parcial: componentes do desenho (sem modal nem classe do Bootstrap), ícones e arranjo do bloco com as três colunas')]
    public function testParcial(): void
    {
        $twig = self::arquivo('templates/master/_recompensas.html.twig');

        self::assertGreaterThan(strpos($twig, 'data-mrc-aviso'), strpos($twig, 'data-mrc-cofre'));
        self::assertLessThan(strpos($twig, 'data-mrc-kpis'), strpos($twig, 'data-mrc-cofre'), 'o caixa vem antes dos KPIs (L416-421)');
        foreach (['bi-plus-lg', 'bi-arrow-down-circle', 'bi-exclamation-triangle'] as $icone) {
            self::assertStringContainsString($icone, $twig);
        }
        self::assertStringNotContainsString('modal-dialog', $twig);
        self::assertStringContainsString('min="0" max="100"', $twig);
        self::assertStringContainsString('role="status" hidden', $twig);
    }

    #[TestDox('CSS com os valores do desenho (L416-421), em tokens com par no tema escuro')]
    public function testCssDoDesenho(): void
    {
        $css = self::arquivo('public/css/master-recompensas.css');

        self::assertStringContainsString('.mrc-cofre { display: flex; flex-wrap: wrap; gap: 14px 24px; align-items: flex-start; background: var(--mrc-fundo); border: 1px solid var(--mrc-borda); border-left: 4px solid var(--mrc-verde); border-radius: 3px; margin-bottom: 14px; padding: 12px 16px; }', $css);
        self::assertStringContainsString('.mrc-cofre-rotulo { font-size: 11px; font-weight: bold; letter-spacing: .8px; color: var(--mrc-rotulo); }', $css);
        self::assertStringContainsString('.mrc-cofre-valor { display: block; font-size: 24px; color: var(--mrc-verde);', $css);
        self::assertStringContainsString('.mrc-cofre-valor.mrc-cofre-valor-falta { color: var(--mrc-vermelho); }', $css);
        self::assertStringContainsString('.mrc-cofre-aporte { border: none; background: #1e7b45; color: #fff; font-weight: bold; }', $css);
        self::assertStringContainsString('.mrc-cofre-pct input { width: 58px; height: 28px;', $css);
        self::assertStringContainsString('--mrc-verde: #1e7b45;', $css);
        self::assertStringContainsString('--mrc-vermelho: #a3232b;', $css);
        self::assertStringContainsString('--mrc-verde: #4cc08a; --mrc-vermelho: #f0a2a8;', $css, 'o par escuro dos tokens usados pelo bloco');
        self::assertSame(1, preg_match('/^\.mrc-cofre \{[^}]*\}/m', $css, $regra));
        self::assertStringNotContainsString('#fff', $regra[0], 'o fundo do bloco vem do token, não de #fff');
    }

    #[TestDox('nenhum arquivo novo do caixa tem travessão (— ou –)')]
    public function testSemTravessao(): void
    {
        foreach ([
            'public/js/master/recompensas.js', 'public/css/master-recompensas.css', 'templates/master/_recompensas.html.twig',
            'src/Recompensa/Entity/MovimentoDoCaixa.php', 'src/Recompensa/Repository/MovimentoDoCaixaRepository.php',
            'src/Recompensa/UseCase/AportarNoCaixaUseCase.php', 'src/Recompensa/UseCase/RepassarReceitaDoMesUseCase.php',
            'src/Recompensa/UseCase/AlterarRepasseDoCaixaUseCase.php', 'src/Recompensa/UseCase/ConsultarCaixaDeRecompensasUseCase.php',
            'src/Recompensa/DTO/AportarNoCaixaInput.php', 'src/Recompensa/DTO/AlterarRepasseDoCaixaInput.php',
            'src/Recompensa/DTO/CaixaDeRecompensasOutput.php', 'src/Recompensa/Service/ReceitaRecorrenteDoMes.php',
            'src/Recompensa/UseCase/DarBaixaDeRecompensaUseCase.php', 'migrations/Version20261201160000.php',
            'translations/master/messages+intl-icu.pt_BR.yaml', 'mudancas/caixa-recompensas.md',
        ] as $caminho) {
            self::assertDoesNotMatchRegularExpression('/[—–]/u', self::arquivo($caminho), $caminho);
        }
    }
}
