<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Functional;

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * M1 (desenho 03 VS 09.12.26), Importar em lote com CPF/CNPJ (L1 chips e leitura do nome, L2 seletor de nível).
 * Lê o JS, o modal e as traduções: aparência (cor, hover) é da comparação na tela; aqui a estrutura e os valores copiados.
 */
final class ImportarLoteDocumentoTelaTest extends TestCase
{
    #[TestDox('o modal traz o seletor de nível entre o resumo e a tabela, com o rótulo e a dica do desenho')]
    public function testModalTemSeletorDeNivel(): void
    {
        $twig = $this->ler('templates/expediente/_importar_lote_modal.html.twig');
        self::assertStringContainsString('data-il="nivel-caixa"', $twig);
        self::assertStringContainsString('<select id="il-nivel-select" data-il="nivel">', $twig);
        self::assertLessThan(strpos($twig, 'class="il-tabela"'), strpos($twig, 'data-il="nivel-caixa"'));
        self::assertGreaterThan(strpos($twig, 'data-il="resumo"'), strpos($twig, 'data-il="nivel-caixa"'));
        foreach ([
            '.il-nivel { display:flex; align-items:center; gap:9px; flex-wrap:wrap; background:#f5f8fa; border:1px solid #e1e8ed; border-radius:3px; padding:8px 11px; }',
            'grid-template-columns:28px 76px minmax(0,1fr) 128px 96px; gap:8px;',
            '.il-chip { font-size:10.5px; font-weight:bold; border-radius:3px; padding:2px 6px; white-space:nowrap;',
            '.il-chip.doc { color:#1e7b45; background:#e9f6ee; }',
            '.il-chip.processo { color:#0a5c86; background:#e5f1f7; }',
            '.il-chip.complemento { color:#6b4f08; background:#fdf6e6; }',
            '.il-aviso-linha { font-size:11.5px; color:#8a6200;',
            '.il-origem { font-size:11px; color:#9aabb7;',
            '.il-cli.sem-nome { border-color:#e0b63a; }',
        ] as $css) {
            self::assertStringContainsString($css, $twig);
        }
    }

    #[TestDox('o JS porta o lerNome: regex do CNJ, CNPJ antes do CPF, pesos do CNPJ e dígitos verificadores')]
    public function testJsLeONome(): void
    {
        $js = $this->ler('public/js/expediente-importar-lote.js');
        self::assertStringContainsString('function lerNome(bruto)', $js);
        self::assertStringContainsString('/(\d{7}-?\d{2}\.?\d{4}\.?\d\.?\d{2}\.?\d{4})/', $js);
        self::assertStringContainsString('/(?:^|[^\d])(\d{2}\.?\d{3}\.?\d{3}\/?\d{4}-?\d{2})(?![\d])/', $js);
        self::assertStringContainsString('/(?:^|[^\d])(\d{3}\.?\d{3}\.?\d{3}-?\d{2})(?![\d])/', $js);
        self::assertLessThan(strpos($js, 'RE_CPF.exec(t)'), strpos($js, 'RE_CNPJ.exec(t)'), 'CNPJ antes do CPF');
        self::assertStringContainsString("'BUSCA E APREENSAO'", $js);
        self::assertStringContainsString('|CNM|QNM|QNA|', $js);
        self::assertStringContainsString('[5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]', $js);
        self::assertStringContainsString('[6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]', $js);
        self::assertStringContainsString("'$1.$2.$3/$4-$5'", $js);
        self::assertStringContainsString("'$1.$2.$3-$4'", $js);
    }

    #[TestDox('cada pasta manda o documento lido no POST, trata a corrida 409 sem parar o lote e conta as ligadas')]
    public function testJsPostEFim(): void
    {
        $js = $this->ler('public/js/expediente-importar-lote.js');
        self::assertStringContainsString("dados.append('documento', p.doc)", $js);
        self::assertStringContainsString("dados.append('complemento', p.complemento)", $js);
        self::assertStringContainsString('criada.http === 409', $js);
        self::assertStringContainsString('p.erroLinha = criada.erro', $js);
        self::assertStringContainsString('p.aviso = criada.aviso', $js);
        self::assertStringContainsString('if (criada.ligada) { conta.ligadas++; }', $js);
        self::assertStringContainsString("'expediente.js.lote.fim_ligadas'", $js);
        self::assertStringContainsString("(p.doc.length === 14 ? 'CNPJ ' : 'CPF ')", $js);
        self::assertStringNotContainsString('cliente já cadastrado', $js, 'o chip 6 do desenho é código morto e não entra');
    }

    #[TestDox('o seletor L2 tem no máximo 6 níveis, começa no nível descoberto e trava na importação')]
    public function testJsSeletorDeNivel(): void
    {
        $js = $this->ler('public/js/expediente-importar-lote.js');
        self::assertStringContainsString('if (z >= 6) { return; }', $js);
        self::assertStringContainsString('montar(lista, false, nivelDoCliente(lista));', $js);
        self::assertStringNotContainsString('s.pergunta', $js);
        self::assertStringContainsString('select.disabled = s.rodando || s.iniciou;', $js);
        self::assertStringContainsString('ops.length < 2', $js);
        self::assertStringContainsString("el('nivel').addEventListener('change'", $js);
        self::assertStringContainsString("'expediente.js.lote.nivel_propria'", $js);
        self::assertStringContainsString("'expediente.js.lote.chip_subpastas'", $js);
    }

    #[TestDox('os textos do desenho estão literais nas traduções em pt_BR e en, sem travessão')]
    public function testTextos(): void
    {
        $pt = $this->ler('translations/expediente/messages+intl-icu.pt_BR.yaml');
        foreach ([
            "'Cada pasta nova vem de:'",
            "'O sistema escolheu sozinho. Se a conta não bateu, troque o nível aqui.'",
            "'A própria pasta escolhida ({exemplo})'",
            "'{nivel}º nível · {quantos} pasta(s) · ex.: {exemplo}'",
            "'código de origem {codigo}'",
            "'processo {numero}'",
            "'{n} subpasta(s) mantida(s)'",
            "'A pasta não traz um nome de cliente: confira antes de importar.'",
            "'pasta de origem: {nome}'",
            "'CLIENTE E O QUE FOI LIDO'",
            "'. {n} pasta(s) já nasceram ligadas a um cliente que existia, com a qualificação aproveitada'",
        ] as $texto) {
            self::assertStringContainsString($texto, $pt);
        }
        $en = $this->ler('translations/expediente/messages+intl-icu.en.yaml');
        foreach (['nivel_rotulo:', 'nivel_dica:', 'chip_codigo:', 'chip_processo:', 'chip_subpastas:', 'aviso_sem_nome:', 'aviso_nome_longo:', 'pasta_de_origem:', 'nivel_propria:', 'nivel_n:', 'situacao_nao_criada:', 'fim_ligadas:'] as $chave) {
            self::assertStringContainsString($chave, $en);
        }
        self::assertStringNotContainsString("\u{2014}", $this->ler('public/js/expediente-importar-lote.js'));
        self::assertStringNotContainsString("\u{2013}", $this->ler('public/js/expediente-importar-lote.js'));
        self::assertStringNotContainsString("\u{2014}", $this->ler('templates/expediente/_importar_lote_modal.html.twig'));
    }

    #[TestDox('nenhum nome do módulo é declarado duas vezes: a lista de matérias não pode sobrescrever os seletores dos botões (ACOES)')]
    public function testSemNomeRepetidoNoModulo(): void
    {
        $js = $this->ler('public/js/expediente-importar-lote.js');
        preg_match_all('/^    (?:var|function) ([A-Za-z_]+)/m', $js, $m);
        self::assertSame([], array_keys(array_filter(array_count_values($m[1]), static fn (int $n): bool => $n > 1)));
        self::assertMatchesRegularExpression('/^    var ACOES = \'\[data-il="fechar"\]/m', $js);
        self::assertStringContainsString('e.target.closest(ACOES)', $js);
    }

    #[TestDox('lixo de sistema sai sem aviso e só é contado no cabeçalho, com as regras do desenho')]
    public function testLixoDeSistemaContadoNoCabecalho(): void
    {
        $js = $this->ler('public/js/expediente-importar-lote.js');
        self::assertStringContainsString('var LIXO = /^(\\.|~\\$|thumbs\\.db$|desktop\\.ini$|\\.ds_store$|icon\\r?$)/i;', $js);
        self::assertStringContainsString('var LIXO_EXT = /\\.(tmp|temp|lnk|url|ini|db|part|crdownload)$/i;', $js);
        self::assertStringContainsString('s.origem.ignorados++', $js);
        self::assertStringContainsString("'expediente.js.lote.resumo_ignorados'", $js);
        self::assertStringContainsString("resumo_ignorados: ' · {n} arquivo(s) de sistema ignorado(s)'", $this->ler('translations/expediente/messages+intl-icu.pt_BR.yaml'));
    }

    #[TestDox('cada linha resume os arquivos por tipo e avisa que compactado não é aberto')]
    public function testResumoPorTipoEAvisoDeCompactado(): void
    {
        $js = $this->ler('public/js/expediente-importar-lote.js');
        foreach (['documento', 'planilha', 'imagem', 'apresentacao', 'audio_video', 'email', 'compactado', 'assinatura'] as $tipo) {
            self::assertStringContainsString("['" . $tipo . "', /", $js);
            self::assertStringContainsString("'expediente.js.lote.tipo_" . $tipo . "_um', 'expediente.js.lote.tipo_" . $tipo . "_n']", $js);
        }
        self::assertStringContainsString('BJ_T.t(n === 1 ? t[2] : t[3], { n: n })', $js);
        self::assertStringNotContainsString("'expediente.js.lote.tipo_' +", $js);
        self::assertStringContainsString("'expediente.js.lote.aviso_compactado'", $js);
        self::assertStringContainsString('.il-tipos { font-size:11.5px; color:#5b7383; }', $this->ler('templates/expediente/_importar_lote_modal.html.twig'));

        $pt = $this->ler('translations/expediente/messages+intl-icu.pt_BR.yaml');
        $en = $this->ler('translations/expediente/messages+intl-icu.en.yaml');
        foreach (['documento', 'planilha', 'imagem', 'apresentacao', 'audio_video', 'email', 'compactado', 'assinatura', 'outro'] as $tipo) {
            foreach (['_um:', '_n:'] as $fim) {
                self::assertStringContainsString('tipo_' . $tipo . $fim, $pt);
                self::assertStringContainsString('tipo_' . $tipo . $fim, $en);
            }
        }
        self::assertStringContainsString("tipo_apresentacao_n: '{n} apresentações'", $pt);
        // Texto do desenho, desde que o upload passou a aceitar .zip, .rar e .7z (#1129) e depois .tar e .gz; o aviso só conta esses.
        self::assertStringContainsString("aviso_compactado: '{n} arquivo(s) compactado(s): entram como estão, sem abrir o conteúdo.'", $pt);
        self::assertStringContainsString('var COMPACTADO_ACEITO = /\\.(zip|rar|7z|tar|gz)$/i;', $js);
        self::assertStringContainsString("BJ_T.t('expediente.js.lote.aviso_compactado', { n: guardados })", $js);
    }

    #[TestDox('o Esc é só do lote quando ele está aberto e não fecha durante a importação')]
    public function testEscEmCamadas(): void
    {
        $js = $this->ler('public/js/expediente-importar-lote.js');
        self::assertMatchesRegularExpression(
            "/window\\.addEventListener\\('keydown', function \\(e\\) \\{\\s*if \\(e\\.key !== 'Escape' \\|\\| raiz\\.hidden \\|\\| camadaPorCima\\(\\)\\) \\{ return; \\}\\s*e\\.preventDefault\\(\\);\\s*e\\.stopImmediatePropagation\\(\\);\\s*fechar\\(\\);\\s*\\}, true\\);/",
            $js,
        );
        self::assertStringContainsString("document.querySelector('[data-ia-saldo-janela]')", $js);
        self::assertMatchesRegularExpression('/function fechar\\(\\) \\{\\s*if \\(s\\.rodando\\) \\{ return; \\}/', $js);
    }

    private function ler(string $arquivo): string
    {
        $caminho = dirname(__DIR__, 3) . '/' . $arquivo;
        self::assertFileExists($caminho);

        return (string) file_get_contents($caminho);
    }
}
