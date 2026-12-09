<?php

declare(strict_types=1);

namespace App\Tests\Arquitetura;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Acesso guiado, nível 3 "Domínio por módulo" (desenho bj-guia-v3.js de 09/12/26, FASES e escolherFase): lê o texto
 * dos arquivos para provar que as 7 fases e os 29 passos do desenho estão no JS e no catálogo (pt_BR e en), com os
 * títulos do desenho, que os textos ajustados não voltam a prometer o que o sistema não faz, que os valores literais
 * do desenho estão no CSS e que o script entra depois do motor. Que o balão acerta o alvo é o smoke do dono.
 */
#[CoversNothing]
final class AcessoGuiadoFasesArquiteturaTest extends TestCase
{
    private const APP = __DIR__ . '/../..';

    /** Fase => títulos dos passos, na ordem do desenho. */
    private const TITULOS = [
        'exp' => ['A tela de trabalho do escritório', 'Busca', 'Filtro por responsável', 'Prioridade', 'Período', 'Visualizar', 'Nova Pasta', 'Marcadores', 'A linha da pasta'],
        'dem' => ['Para que serve', 'Nova demanda', 'Agrupar por marcador', 'Concluir e reabrir'],
        'met' => ['A sua lista', 'Concluir etapa', 'Filtros'],
        'push' => ['O que o Push faz', 'Cadastrar o monitoramento', 'Vincular à pasta', 'Tratar o que chegou'],
        'ass' => ['Para que serve', 'Novo envio', 'Acompanhamento'],
        'age' => ['Três coisas na mesma tela', 'Novo compromisso', 'Visões'],
        'ext' => ['Para que serve', 'Publicar a diligência', 'Escolher o parceiro'],
    ];

    #[TestDox('o catálogo (pt_BR e en) tem nome, subtítulo e os passos de cada fase com título, texto e Detalhar mais')]
    public function testCatalogoDasFases(): void
    {
        foreach (['pt_BR', 'en'] as $idioma) {
            $fases = $this->fases($idioma);
            foreach (self::TITULOS as $id => $titulos) {
                self::assertNotSame('', trim((string) ($fases[$id]['nome'] ?? '')), "$id.nome $idioma");
                self::assertNotSame('', trim((string) ($fases[$id]['sub'] ?? '')), "$id.sub $idioma");
                $passos = array_filter(array_keys($fases[$id]), static fn ($k): bool => 1 === preg_match('/^p\d+$/', (string) $k));
                self::assertCount(\count($titulos), $passos, "$id $idioma");
                foreach (array_keys($titulos) as $k) {
                    foreach (['titulo', 'texto', 'mais'] as $campo) {
                        self::assertNotSame('', trim((string) ($fases[$id]['p' . ($k + 1)][$campo] ?? '')), "$id.p" . ($k + 1) . ".$campo $idioma");
                    }
                }
            }
            foreach (['detalhar', 'menos', 'abrir_tela', 'aviso'] as $chave) {
                self::assertNotSame('', trim((string) ($fases[$chave] ?? '')), "$chave $idioma");
            }
            foreach (['rotulo', 'aria', 'titulo_feitas', 'titulo_inicio', 'texto', 'selo_concluida', 'selo_parou', 'selo_passos', 'voltar', 'fechar'] as $chave) {
                self::assertNotSame('', trim((string) ($fases['janela'][$chave] ?? '')), "janela.$chave $idioma");
            }
        }
    }

    #[TestDox('os títulos das fases e dos passos e os textos da janela e do balão são os do desenho (pt_BR)')]
    public function testTextosDoDesenho(): void
    {
        $fases = $this->fases('pt_BR');
        foreach (self::TITULOS as $id => $titulos) {
            foreach ($titulos as $k => $titulo) {
                self::assertSame($titulo, $fases[$id]['p' . ($k + 1)]['titulo'], "$id.p" . ($k + 1));
            }
        }
        self::assertSame(
            ['Expediente', 'Demandas', 'Minhas Metas', 'Push Processual', 'Assinatura', 'Agenda', 'Trabalho Externo'],
            array_map(static fn (string $id): string => $fases[$id]['nome'], array_keys(self::TITULOS))
        );
        self::assertSame('APROFUNDADO POR MÓDULO', $fases['janela']['rotulo']);
        self::assertSame('Você já concluiu {k} de {m} módulos', $fases['janela']['titulo_feitas']);
        self::assertSame('{chamada}, escolha o módulo', $fases['janela']['titulo_inicio']);
        self::assertSame('Cada fase cobre uma aba do sistema, botão por botão, em poucos minutos. Onde houver mais a dizer, o balão oferece Detalhar mais. Faça na ordem que quiser, uma por vez.', $fases['janela']['texto']);
        self::assertSame(
            ['CONCLUÍDA', '{n} DE {m}', '{m} PASSOS', 'Voltar aos roteiros', 'Fechar'],
            [$fases['janela']['selo_concluida'], $fases['janela']['selo_parou'], $fases['janela']['selo_passos'], $fases['janela']['voltar'], $fases['janela']['fechar']]
        );
        self::assertSame(['Detalhar mais', 'Mostrar menos', 'Abrir esta tela'], [$fases['detalhar'], $fases['menos'], $fases['abrir_tela']]);
        self::assertSame('Este comando não está nesta tela. Use Abrir esta tela para ver o botão destacado no lugar certo.', $fases['aviso']);
    }

    #[TestDox('os textos ajustados não voltam a prometer o que o sistema não faz')]
    public function testTextosAjustadosNaoPrometem(): void
    {
        $texto = mb_strtolower(json_encode($this->fases('pt_BR'), \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
        foreach (['parte contrária', 'tratada', 'avaliação', 'avançam sozinhas', 'recalculado', 'fila à parte', 'movimentadas', 'noventa dias',
            'enviar para a lixeira', 'perfil de quem se candidatou', 'valor que você paga', 'dois ou três dias', 'histórico do caso', 'reenviar',
            'parcialmente assinado', 'prazo processual e tarefa interna', 'relatórios de produtividade'] as $promessa) {
            self::assertStringNotContainsString($promessa, $texto, $promessa);
        }
    }

    #[TestDox('o JS do nível 3 preenche as 7 fases na ordem do desenho, com um alvo por passo, e define BJGuia.escolherFase')]
    public function testJs(): void
    {
        $js = $this->ler('public/js/acesso-guiado-fases.js');
        preg_match_all("/\\['(exp|dem|met|push|ass|age|ext)', 'bi-[a-z0-9-]+', '[a-z]+', \\[/", $js, $ids);
        self::assertSame(array_keys(self::TITULOS), $ids[1]);
        foreach (['bi-folder2-open', 'bi-list-check', 'bi-bullseye', 'bi-rss', 'bi-pen', 'bi-calendar-event', 'bi-briefcase'] as $icone) {
            self::assertStringContainsString("'" . $icone . "'", $js, $icone);
        }
        self::assertStringContainsString('G.escolherFase = escolherFase;', $js);
        self::assertStringContainsString('G.fases.push(', $js);
        foreach (['fase_mais', 'fase_menos', 'fase_tela'] as $acao) {
            self::assertStringContainsString('G.acoesDoBalao.' . $acao, $js, $acao);
        }

        $twig = $this->ler('templates/menu_usuario/_configuracoes.html.twig');
        $motor = strpos($twig, "asset('js/acesso-guiado.js')");
        $fases = strpos($twig, "asset('js/acesso-guiado-fases.js')");
        self::assertNotFalse($motor);
        self::assertNotFalse($fases);
        self::assertGreaterThan($motor, $fases, 'o nível 3 entra depois do motor');
        self::assertStringContainsString("asset('css/acesso-guiado-fases.css')", $twig);
    }

    #[TestDox('o CSS do nível 3 tem os valores literais do desenho')]
    public function testCssDoDesenho(): void
    {
        $css = $this->ler('public/css/acesso-guiado-fases.css');
        foreach (['min(500px, 100%)', 'height: 5px', '#1d7a5f', '#d6e7df', '#f6fbf8', 'padding: 11px 13px', 'font-size: 14.5px', 'font-size: 12.5px',
            'border-radius: 15px', '#f4f8fb', 'border-left: 3px solid #0a6fa0', '#fff7e6', 'border-left: 3px solid #d99f14', '#6b4e07', 'border: 1px solid #c9d6df'] as $valor) {
            self::assertStringContainsString($valor, $css, $valor);
        }
    }

    /** @return array<string, mixed> */
    private function fases(string $idioma): array
    {
        return Yaml::parseFile(self::APP . '/translations/menu/messages+intl-icu.' . $idioma . '.yaml')['menu']['usuario']['guia']['fases'];
    }

    private function ler(string $relativo): string
    {
        $conteudo = file_get_contents(self::APP . '/' . $relativo);
        self::assertIsString($conteudo, $relativo);

        return $conteudo;
    }
}
