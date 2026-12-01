<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Unit;

use App\Tests\Support\CatalogoPtBr;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * E8 da frente de fidelidade — folha do CSS e do JS da Lista do Expediente contra o desenho de 13/10
 * (`03 - EXPEDIENTE Lista 1.1.dc.html`). Teste de folha não vê cascata nem comportamento: a medição na tela
 * (spec §13) é a prova. Aqui ficam o que não pode regredir em silêncio: o escopo (nada vaza da `.exp-body`),
 * os valores do desenho, os menus SÓ com ações que existem e a pergunta da exclusão de marcador.
 */
final class ExpedienteListaDesenhoFolhaTest extends TestCase
{
    private const DIR = __DIR__ . '/../../../';

    private static function ler(string $arquivo): string
    {
        return (string) file_get_contents(self::DIR . $arquivo);
    }

    private static function css(): string
    {
        return (string) preg_replace('#/\*.*?\*/#s', '', self::ler('public/css/expediente-lista.css'));
    }

    #[TestDox('escopo: toda regra do expediente-lista.css mora sob .exp-body (ou é o menu/aviso flutuante .exp-ctx/.exp-aviso, ou keyframes)')]
    public function testNadaVazaDaPagina(): void
    {
        // `[{}]` antes do seletor: pega também as regras de dentro de @media.
        preg_match_all('/(?:^|[{}])\s*([^{}@]+)\{/', self::css(), $m);
        foreach ($m[1] as $grupo) {
            foreach (explode(',', $grupo) as $sel) {
                $sel = trim($sel);
                if ($sel === '' || preg_match('/^(\d+%|from|to)/', $sel)) {
                    continue;
                }
                self::assertMatchesRegularExpression('/^(\.exp-body|\[data-bs-theme="dark"\] \.exp-body|\.exp-ctx|\.exp-aviso)/', $sel, 'seletor fora do escopo: ' . $sel);
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function valores(): iterable
    {
        yield 'hover da linha #2b7ab0 (guia visual v30)' => ['--ex-linha-hover:  #2b7ab0;'];
        yield 'faixa do hover #1f6f9c' => ['--ex-linha-barra:  #1f6f9c;'];
        yield 'prioridade normal #eef2f5/#1f3644 (dc L.431)' => ['--ex-prio-normal-bg: #eef2f5;  --ex-prio-normal-tx: #1f3644;'];
        yield 'prioridade "alta" (= Prioridade do sistema) #fdf0e1/#9a5208' => ['--ex-prio-alta-bg:   #fdf0e1;  --ex-prio-alta-tx:   #9a5208;'];
        yield 'urgente #fbe7e7/#a3232b' => ['--ex-prio-urg-bg:    #fbe7e7;  --ex-prio-urg-tx:    #a3232b;'];
        yield 'situação ativo #1e7b45 / ponto #2fa35f (dc L.432)' => ['--ex-sit-ativo-tx:   #1e7b45;  --ex-sit-ativo-pt:   #2fa35f;'];
        yield 'situação arquivado #34505f / ponto #62798a' => ['--ex-sit-arq-tx:     #34505f;  --ex-sit-arq-pt:     #62798a;'];
        yield 'cabeçalho da tabela #f4f7f9' => ['--ex-cab-tabela:   #f4f7f9;'];
        yield 'barra do acervo #f7f9fb' => ['--ex-barra:        #f7f9fb;'];
        yield 'Nova Pasta #e2e9ee' => ['--ex-botao:        #e2e9ee;'];
        yield 'colunas do desenho VS 18.10.26 (dc L.594 COLW: fixas no mínimo 74 · 105 · 82 · 98)' => ['col[data-col="resp"]    { width: 20.8% !important; }'];
        // E8b: Cliente e Ação em 2fr:1.5fr. `calc` com % é ignorado no <col>; em percentual, as duas dividem a sobra
        // das colunas fixas na razão 40:30 (= 2:1.5), medido na tela.
        yield 'Cliente 2fr (dc L.594)' => ['col[data-col="cliente"] { width: 26% !important; }'];
        yield 'Ação 1.4fr (dc L.594)' => ['col[data-col="acao"]    { width: 18.2% !important; }'];
        yield 'período num bloco só, 34px, fundo do campo (dc L.109)' => ['.exp-body .pasta-filtros-periodo { flex: 0 1 250px; height: 34px; min-width: 120px; max-width: 250px; gap: 2px; padding: 0 4px; border-radius: 4px; background: var(--ex-campo); }'];
        yield 'datas do período encolhem dentro do bloco (dc L.109)' => ['.exp-body .pasta-filtros-periodo .pasta-data-campo .form-control { flex: 1 1 0; min-width: 0; width: 0; }'];
        yield '"a" entre as datas #7d909d (dc L.109)' => ['--ex-periodo-sep:  #7d909d;'];
    }

    #[DataProvider('valores')]
    #[TestDox('valor do desenho: $_dataName')]
    public function testValoresDoDesenho(string $trecho): void
    {
        self::assertStringContainsString($trecho, self::ler('public/css/expediente-lista.css'));
    }

    #[TestDox('hover da linha: fundo azul, faixa interna de 4px, tudo branco — e a lápide (pasta excluída) fica de fora')]
    public function testHoverDaLinha(): void
    {
        $css = self::css();
        self::assertStringContainsString('tr.pasta-row-link:not(.pasta-excluida):hover > td {', $css);
        self::assertStringContainsString('box-shadow: inset 4px 0 0 var(--ex-linha-barra), 0 4px 12px rgba(10,111,160,.16);', $css);
        self::assertMatchesRegularExpression('/:hover > td \*[^{]*\{\s*color: #fff !important;/', $css);
    }

    #[TestDox('situação: o ponto é ::before guiado por data-situacao (o duplo clique reescreve o texto do selo)')]
    public function testSituacaoPeloAtributo(): void
    {
        $css = self::css();
        self::assertStringContainsString('.exp-body .js-toggle-situacao[data-situacao="ativo"]::before', $css);
        self::assertStringContainsString('.exp-body .js-toggle-situacao[data-situacao="arquivado"]::before', $css);
        $js = self::ler('templates/expediente/index.html.twig');
        self::assertStringContainsString("badge.dataset.situacao = res.data.novaSituacao;", $js, 'premissa: o duplo clique atualiza o atributo');
    }

    #[TestDox('revisão: a ação do item roda DEPOIS do clique (senão o menu de responsável abria e fechava no mesmo clique); aviso por região viva criada na carga; "Copiar nome" sem o "+N"')]
    public function testCorrecoesDaRevisao(): void
    {
        $js = self::ler('public/js/expediente-lista.js');
        self::assertStringContainsString("fechar(false);\n                // Depois que ESTE clique terminar de subir", $js);
        self::assertStringContainsString('setTimeout(it.acao, 0);', $js);
        self::assertStringNotContainsString("fechar(false);\n                it.acao();", $js);
        self::assertStringContainsString("vivo.setAttribute('role', 'status');", $js);
        self::assertStringContainsString("aviso.setAttribute('aria-hidden', 'true');", $js);
        self::assertStringContainsString("var nome = linha.getAttribute('data-nome') || '';", $js, 'E12: o nome vem pronto da linha (vários clientes juntos por "; ", sem o "+N")');
        self::assertStringContainsString("if (e.key === 'Tab') { e.preventDefault(); fechar(true); return; }", $js, 'Tab devolve o foco a quem abriu');

    }

    #[TestDox('menu: teclado (setas, Home/End, Esc devolve o foco, Tab fecha) e a tecla de menu abre junto do elemento')]
    public function testMenuTeclado(): void
    {
        $js = self::ler('public/js/expediente-lista.js');
        foreach (["e.key === 'Escape'", "e.key === 'ArrowDown'", "e.key === 'ArrowUp'", "e.key === 'Home'", "e.key === 'End'", "e.key === 'Tab'"] as $tecla) {
            self::assertStringContainsString($tecla, $js);
        }
        self::assertStringContainsString("if (!x && !y) {", $js);
        self::assertStringContainsString("b.setAttribute('role', it.marcado === undefined ? 'menuitem' : 'menuitemcheckbox');", $js);
    }

    #[TestDox('período: "a" entre as datas, como o desenho (dc L.109), sem travessão (regra do dono de 15/10)')]
    public function testSeparadorDoPeriodo(): void
    {
        $f = self::ler('templates/pasta/_filtros.html.twig');
        self::assertStringContainsString('<span class="pasta-filtros-periodo-sep" aria-hidden="true">{{ \'pasta_lista.filtros.periodo_sep\'|trans }}</span>', $f);
        self::assertSame('a', CatalogoPtBr::carregar()['pasta_lista']['filtros']['periodo_sep']);
        self::assertStringNotContainsString('pasta-filtros-periodo-sep">–', $f);
    }

    #[TestDox('LX-TAB-03 (decisão do dono, 15/10: responsividade primeiro): sem os mínimos 220/190 do dc; piso de 1028px em vez de 1100; coluna escondida não reserva largura')]
    public function testLargurasSemRolagemLateralDesnecessaria(): void
    {
        $css = (string) preg_replace('/\s+/', ' ', self::css());
        // 818px das colunas fixas + Cliente 120 e Ação 90 (2:1.5). Medido: a 1366px cabe sem rolagem (com 1100, rolava 32px).
        self::assertStringContainsString('.exp-body #tabelaPastas { min-width: 1148px; }', $css, 'E12: + Réu');
        self::assertStringNotContainsString('min-width: 1100px', $css);
        self::assertStringNotContainsString('minmax(', $css, 'os mínimos 220/190 do dc não entram');
        // Célula escondida sai da grade e a seguinte herdava o <col> dela (a 900px a Situação ficava com os 220px
        // do Responsável): quem sai é o próprio <col>, e o piso desce junto.
        // O <col> do Réu sai junto (a célula já saía no `_lista`), e as porcentagens que ficam voltam a somar 100%.
        self::assertStringContainsString('@media (max-width: 900px) { .exp-body.exp-demandas #tabelaPastas { min-width: 742px; } .exp-body.exp-demandas #tabelaPastas col[data-col="reu"], .exp-body.exp-demandas #tabelaPastas col[data-col="acao"], .exp-body.exp-demandas #tabelaPastas col[data-col="resp"], .exp-body.exp-demandas #tabelaPastas col[data-col="metas"] { display: none; } .exp-body.exp-demandas #tabelaPastas col[data-col="cliente"] { width: 62.7% !important; } .exp-body.exp-demandas #tabelaPastas col[data-col="marc"] { width: 37.3% !important; } }', $css);
        self::assertStringContainsString('@media (max-width: 768px) { .exp-body.exp-demandas #tabelaPastas { min-width: 452px; } .exp-body.exp-demandas #tabelaPastas col[data-col="marc"] { display: none; } .exp-body.exp-demandas #tabelaPastas col[data-col="cliente"] { width: 100% !important; } }', $css);

        // Os cortes são os mesmos em que o `_tabela` esconde as células.
        $t = (string) preg_replace('/\s+/', ' ', self::ler('templates/expediente/_lista.html.twig'));
        self::assertStringContainsString('@media (max-width: 900px) { .exp-demandas .col-acao-tabela, .exp-demandas .col-resp-tabela, .exp-demandas .col-tarefas-tabela, .exp-demandas .col-reu-tabela { display: none; } }', $t);
        self::assertStringContainsString('@media (max-width: 768px) { .exp-demandas .col-marc-tabela { display: none; } }', $t);
    }

    #[TestDox('LX-TAB-02 (dc L.145 + syncCab): cabeçalho fixo sob o topo da página e rolando junto na horizontal; o próprio thead desce, sem clone')]
    public function testCabecalhoFixo(): void
    {
        $css = (string) preg_replace('/\s+/', ' ', self::css());
        self::assertStringContainsString('.exp-body #tabelaPastas thead { position: relative; z-index: 3; }', $css, 'por cima das linhas');
        self::assertStringContainsString('@media print { .exp-body #tabelaPastas thead { transform: none !important; } }', $css);

        $js = self::ler('public/js/expediente-lista.js');
        self::assertStringContainsString("document.getElementById('tabelaPastas')", $js);
        self::assertStringContainsString("document.querySelector('.app-header')", $js, 'para logo abaixo do topo fixo do sistema');
        self::assertStringContainsString("'translateY(' + desce + 'px)'", $js);
        self::assertStringContainsString('Math.max(0, r.height - cab.offsetHeight)', $js, 'não passa do fim da tabela');
        self::assertStringContainsString('{ passive: true, capture: true }', $js, 'rolagem da janela ou de qualquer contêiner');
        self::assertStringContainsString('new MutationObserver(agendar)', $js, 'a tabela chega por AJAX (filtro, página, marcador)');
        self::assertStringNotContainsString('cloneNode', $js, 'um cabeçalho só: ordenação, estilos e leitor de tela seguem no original');
    }

    #[TestDox('moldura de alerta (dc 03 L.259-271): faixa vermelha, círculo com ⚠, título e botões centralizados; só quando pedida')]
    public function testMolduraDeAlertaDaExclusao(): void
    {
        $js = self::ler('public/js/pasta-dialogos.js');
        self::assertStringContainsString("fundo.classList.toggle('is-alerta', o.moldura === 'alerta');", $js, 'opcional: a Pasta segue com a janela da E7');
        self::assertStringContainsString('.filter(visivel)', $js, 'o Tab não para no X escondido da moldura de alerta');

        $j = (string) preg_replace('/\s+/', ' ', self::ler('templates/_partials/_janela_confirmacao.html.twig'));
        foreach ([
            '--cf-al-faixa: #c0392b;', '--cf-al-circulo: #fbecec;', '--cf-al-titulo: #12242f;', '--cf-al-texto: #34505f;',
            '--cf-al-ok-hv: #a3232b;', '--cf-al-cancelar: #e2e9ee;', '--cf-al-cancelar-tx: #1f3644;', '--cf-al-cancelar-hv: #d3dde4;',
            '.ps-cf-fundo.is-alerta { background: rgba(14,37,51,.38); }',
            'width: min(430px, 100%); box-shadow: 0 26px 60px -20px rgba(12,48,72,.45);',
            'border-top: 5px solid var(--cf-al-faixa);',
            'width: 64px; height: 64px; border-radius: 50%; background: var(--cf-al-circulo);',
            'font-size: 17px; font-weight: 700; color: var(--cf-al-titulo); text-align: center;',
            '.ps-cf-fundo.is-alerta .ps-cf-fechar { display: none; }',
            'height: 38px; padding: 0 18px; font-size: 14px;',
        ] as $trecho) {
            self::assertStringContainsString($trecho, $j);
        }
    }
}
