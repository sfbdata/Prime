<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Ponto\DTO\LinhaDaFolhaImpressa;
use App\Ponto\Entity\JustificativaPonto;
use App\Ponto\Service\ImagemDaFolha\ImagemDaFolha;
use App\Ponto\Service\ImagemDaFolha\PaginaDaFolha;
use App\Ponto\Service\ImagemDaFolha\TabelaDaFolha;
use App\Ponto\Service\ImagemDoComprovante\TelaDoComprovante;
use App\Ponto\Service\LinhasDaFolhaImpressa;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * As observações do dia na tabela da folha em PDF (spec ponto-desenho-0811, E16, decisão 27; P35 a e P34; desenho 16
 * L622 e L673), medidas com as fontes de verdade, na escala do PDF. A fonte encolhe de 10 até 8, um ponto por vez, até
 * caber na coluna; se nem em 8 couber, só os ajustes da E10 ("<Batida> ajustada em ...", que vêm primeiro) se cortam
 * com "...", e o feriado, a pendência e as justificativas ficam inteiros. Se nem eles sozinhos couberem, corta o texto
 * todo, como antes. A linha não cresce, e a impressão dos registros continua com a observação inteira.
 *
 * Cada dia é montado pelo {@see LinhasDaFolhaImpressa} a partir da linha do motor da folha, como no PDF.
 */
#[Group('ponto')]
#[CoversClass(TabelaDaFolha::class)]
#[CoversClass(LinhasDaFolhaImpressa::class)]
#[CoversClass(LinhaDaFolhaImpressa::class)]
final class TabelaDaFolhaTest extends TestCase
{
    /** A largura útil da coluna "Justificativa / Observações" (316 menos 6 de cada lado). */
    private const LARGURA_DA_OBSERVACAO = 304;
    private const FERIADO = 'Nossa Senhora Aparecida';

    /** A página da última tabela desenhada, para medir o texto com as mesmas fontes. */
    private PaginaDaFolha $pagina;

    /**
     * @param array<string, mixed>        $campos         a linha do motor da folha
     * @param list<array{string, string}> $justificativas tipo e situação
     * @param list<string>                $inteiros       o que precisa sair inteiro no que é desenhado
     */
    #[DataProvider('diasComAjuste')]
    #[TestDox('$_dataName')]
    public function testOsAjustesSeCortamAntesDoResto(array $campos, array $justificativas, array $inteiros, int $tamanho, bool $cortada): void
    {
        $linha = $this->linha($campos, $justificativas);

        $desenhada = $this->observacaoDesenhada($linha);

        foreach ($inteiros as $inteiro) {
            self::assertStringContainsString($inteiro, $desenhada['texto']);
        }
        self::assertSame($tamanho, (int) $desenhada['tamanho'], 'o tamanho da fonte');
        self::assertLessThanOrEqual(self::LARGURA_DA_OBSERVACAO, $this->pagina->largura($desenhada['texto'], 'normal', $desenhada['tamanho']), 'cabe na coluna');
        self::assertSame($cortada, str_contains($desenhada['texto'], '...'), 'cortada com "..."');
        self::assertTrue(mb_check_encoding($desenhada['texto'], 'UTF-8'), 'o corte não parte um caractere');
        if ($cortada) {
            self::assertStringStartsWith('Entrada', $desenhada['texto'], 'o corte é só na parte dos ajustes, que vem primeiro');
            self::assertMatchesRegularExpression('/\.\.\. · ' . preg_quote($inteiros[0], '/') . '/u', $desenhada['texto'], 'o "..." fica no fim dos ajustes, antes do resto');
        }
        self::assertSame($linha->observacao, $linha->paraAImpressao()['observacao'], 'a impressão dos registros (decisão 3) continua com o texto inteiro');
    }

    /** @return iterable<string, array{array<string, mixed>, list<array{string, string}>, list<string>, int, bool}> */
    public static function diasComAjuste(): iterable
    {
        $entrada = ['entradaAjuste' => ['tipo' => 'ajuste', 'por' => 'Gestora Ana', 'em' => '13/10/2026']];
        $saida = ['saidaAjuste' => ['tipo' => 'ajuste', 'por' => 'Gestora Ana', 'em' => '14/10/2026']];
        $incompleto = ['entrada' => '08:00:00', 'repouso' => '12:00:00', 'retorno' => '13:00:00', 'registroIncompleto' => true];
        $feriado = ['isFeriado' => true, 'nomeFeriado' => self::FERIADO];

        yield '1 ajuste e "Registro incompleto": já cabia em 10, sai inteiro em 10' => [
            $saida + $incompleto, [], ['Saída ajustada em 14/10/2026 · Registro incompleto'], 10, false,
        ];
        yield '1 ajuste e "Horário fora de sequência: revisar": não cabe em 10, encolhe para 9 e sai inteiro' => [
            $saida + ['entrada' => '08:00:00', 'repouso' => '12:30:00', 'retorno' => '12:10:00', 'saida' => '17:00:00'], [],
            ['Saída ajustada em 14/10/2026 · Horário fora de sequência: revisar'], 9, false,
        ];
        yield '1 ajuste, "Registro incompleto" e uma falta em análise: em 8 ainda não cabe, o ajuste se corta e a pendência e a justificativa ficam inteiras' => [
            $entrada + $incompleto, [['falta_justificada', 'pendente']], ['Registro incompleto · Falta Justificada: em análise'], 8, true,
        ];
        yield '2 ajustes, feriado e "Registro incompleto": os ajustes se cortam e o feriado e a pendência ficam inteiros' => [
            $entrada + $saida + $incompleto + $feriado, [], ['Feriado: ' . self::FERIADO . ' · Registro incompleto'], 8, true,
        ];
    }

    #[TestDox('Sem ajuste, a linha que já cabia sai em 10 como antes; a que não cabe em 10 encolhe um ponto por vez e sai inteira; a que nem em 8 cabe é cortada em 8')]
    public function testSemAjuste(): void
    {
        $feriado = ['isFeriado' => true, 'nomeFeriado' => self::FERIADO];
        $cabia = $this->observacaoDesenhada($this->linha($feriado + ['entrada' => '08:00:00', 'registroIncompleto' => true], []));
        $encolhe = $this->observacaoDesenhada($this->linha($feriado, [['atestado_medico', 'pendente']]));
        $longa = $this->linha($feriado + ['entrada' => '08:00:00', 'registroIncompleto' => true], [['falta_justificada', 'pendente']]);
        $cortada = $this->observacaoDesenhada($longa);

        self::assertSame(['Feriado: ' . self::FERIADO . ' · Registro incompleto', 10], [$cabia['texto'], (int) $cabia['tamanho']]);
        self::assertSame(['Feriado: ' . self::FERIADO . ' · Atestado Médico: em análise', 9], [$encolhe['texto'], (int) $encolhe['tamanho']]);
        self::assertSame([$this->pagina->caber($longa->observacao, 'normal', 8, self::LARGURA_DA_OBSERVACAO), 8], [$cortada['texto'], (int) $cortada['tamanho']]);
        self::assertStringEndsWith('...', $cortada['texto']);
    }

    #[TestDox('Só com os ajustes (as quatro batidas ajustadas), que nem em 8 cabem: corta os ajustes com "..." em 8, sem separador sobrando e sem partir um caractere')]
    public function testSoAjustesQueNaoCabem(): void
    {
        $ajuste = static fn (string $em): array => ['tipo' => 'ajuste', 'por' => 'Gestora Ana', 'em' => $em];
        $linha = $this->linha([
            'entradaAjuste' => $ajuste('13/10/2026'), 'repousoAjuste' => $ajuste('14/10/2026'),
            'retornoAjuste' => $ajuste('15/10/2026'), 'saidaAjuste' => $ajuste('16/10/2026'),
            'entrada' => '08:00:00', 'repouso' => '12:00:00', 'retorno' => '13:00:00', 'saida' => '17:00:00',
        ], []);
        $desenhada = $this->observacaoDesenhada($linha);

        self::assertGreaterThan(self::LARGURA_DA_OBSERVACAO, $this->pagina->largura($linha->observacao, 'normal', 8), 'o cenário: nem em 8 cabe');
        self::assertSame(8, (int) $desenhada['tamanho']);
        self::assertStringStartsWith('Entrada ajustada em 13/10/2026', $desenhada['texto']);
        self::assertStringEndsWith('...', $desenhada['texto']);
        self::assertStringNotContainsString(' · ...', $desenhada['texto'], 'sem separador sobrando antes do "..."');
        self::assertLessThanOrEqual(self::LARGURA_DA_OBSERVACAO, $this->pagina->largura($desenhada['texto'], 'normal', $desenhada['tamanho']), 'cabe na coluna');
        self::assertTrue(mb_check_encoding($desenhada['texto'], 'UTF-8'), 'o corte não parte um caractere');
        self::assertSame($linha->observacao, $linha->paraAImpressao()['observacao'], 'a impressão dos registros continua com o texto inteiro');
    }

    #[TestDox('Se nem o feriado, a pendência e as justificativas sozinhos cabem em 8, corta o texto todo com "...", como antes')]
    public function testRestoQueNaoCabeSozinho(): void
    {
        $linha = $this->linha(
            ['entradaAjuste' => ['tipo' => 'ajuste', 'por' => 'Gestora Ana', 'em' => '13/10/2026'], 'entrada' => '08:00:00', 'registroIncompleto' => true, 'isFeriado' => true, 'nomeFeriado' => self::FERIADO],
            [['atestado_medico', 'pendente'], ['esquecimento_registro', 'pendente'], ['falta_justificada', 'rejeitado']],
        );

        $desenhada = $this->observacaoDesenhada($linha);

        self::assertSame(8, (int) $desenhada['tamanho']);
        self::assertSame($this->pagina->caber($linha->observacao, 'normal', 8, self::LARGURA_DA_OBSERVACAO), $desenhada['texto']);
        self::assertStringStartsWith('Entrada ajustada em 13/10/2026 · Feriado', $desenhada['texto']);
        self::assertStringEndsWith('...', $desenhada['texto']);
    }

    #[TestDox('M19.1: a coluna "Reconhecimento facial" por último, com "Não (Saída)" na linha e a legenda do vazio logo abaixo da tabela')]
    public function testColunaDoReconhecimentoFacial(): void
    {
        $linha = $this->linha(['entrada' => '08:00:00', 'saida' => '17:00:00', 'registroIncompleto' => true, 'facial' => 'nao', 'facialPorBatida' => ['entrada' => true, 'saida' => false]], []);
        $observacao = $this->observacaoDesenhada($linha);
        $textos = $this->pagina->textos();
        $porTexto = static function (string $procurado) use ($textos): array {
            $achados = array_values(array_filter($textos, static fn (array $t): bool => $t['texto'] === $procurado));
            self::assertCount(1, $achados, $procurado);

            return $achados[0];
        };

        $naoNaSaida = $porTexto('Não (Saída)');
        $inicioDaColuna = ImagemDaFolha::DIREITA - 90;
        self::assertGreaterThan($inicioDaColuna, $naoNaSaida['x'], 'na última coluna, depois da observação');
        self::assertGreaterThan($observacao['x'], $naoNaSaida['x']);
        self::assertLessThanOrEqual(ImagemDaFolha::DIREITA, $naoNaSaida['x'] + $this->pagina->largura('Não (Saída)', 'normal', $naoNaSaida['tamanho']), 'cabe na coluna');
        self::assertSame($observacao['y'], $naoNaSaida['y'], 'na mesma linha do dia');
        $tamanhosDoTitulo = [];
        foreach (['Reconhecimento', 'facial'] as $titulo) {
            self::assertGreaterThan($inicioDaColuna, $porTexto($titulo)['x'], 'o título na última coluna');
            $tamanhosDoTitulo[] = $porTexto($titulo)['tamanho'];
        }
        self::assertSame($tamanhosDoTitulo[0], $tamanhosDoTitulo[1], 'as duas linhas do título no mesmo tamanho');
        $legenda = $porTexto(TabelaDaFolha::LEGENDA_DO_FACIAL);
        self::assertStringStartsWith(LinhasDaFolhaImpressa::LEGENDA_DO_FACIAL . ' ', TabelaDaFolha::LEGENDA_DO_FACIAL, 'o vazio e, depois, as iniciais');
        self::assertStringEndsWith(LinhasDaFolhaImpressa::LEGENDA_DAS_INICIAIS, TabelaDaFolha::LEGENDA_DO_FACIAL);
        self::assertGreaterThan($naoNaSaida['y'], $legenda['y'], 'abaixo da tabela');
        self::assertEqualsWithDelta(ImagemDaFolha::DIREITA, $legenda['x'] + $this->pagina->largura(TabelaDaFolha::LEGENDA_DO_FACIAL, 'normal', 8), .01, 'alinhada à direita');
        self::assertGreaterThanOrEqual(ImagemDaFolha::X, $legenda['x'], 'cabe na largura da tabela');
        // A legenda cabe antes dos quadros mesmo no mês de 31 dias (que nunca sobem acima de 964).
        self::assertLessThan(964, TabelaDaFolha::TOPO + 36 + 31 * 19.6 + 9);
    }

    /**
     * O dia todo sem a facial (sem internet ou com o motor fora do ar) é comum: se os nomes inteiros não cabem nem em
     * 8, saem as iniciais, inteiras e sem "...". Os dados assinados guardam o texto inteiro.
     *
     * @param array<string, bool> $porBatida
     */
    #[DataProvider('batidasSemFacial')]
    #[TestDox('M19.1: $_dataName sem a facial: o texto sai inteiro na coluna, sem "..."')]
    public function testFacialDeVariasBatidasSaiInteiro(array $porBatida, string $inteiro, string $desenhado): void
    {
        $horas = ['entrada' => '08:00:00', 'repouso' => '12:00:00', 'retorno' => '13:00:00', 'saida' => '17:00:00'];
        $linha = $this->linha(array_intersect_key($horas, $porBatida) + ['registroIncompleto' => true, 'facial' => 'nao', 'facialPorBatida' => $porBatida], []);
        self::assertSame($inteiro, $linha->facial, 'o texto inteiro, o dos dados assinados');
        self::assertSame($inteiro, $linha->paraAImpressao()['facial']);

        $this->observacaoDesenhada($linha); // a observação ("Registro incompleto") só para o desenho conferir a linha
        $inicioDaColuna = ImagemDaFolha::DIREITA - 90;
        $naColuna = array_values(array_filter(
            $this->pagina->textos(),
            static fn (array $t): bool => $t['x'] > $inicioDaColuna && $t['y'] > TabelaDaFolha::TOPO + 36 && str_starts_with($t['texto'], 'Não'),
        ));

        self::assertCount(1, $naColuna);
        self::assertSame($desenhado, $naColuna[0]['texto']);
        self::assertStringNotContainsString('...', $naColuna[0]['texto']);
        self::assertGreaterThanOrEqual(8, $naColuna[0]['tamanho']);
        $largura = $this->pagina->largura($desenhado, 'normal', $naColuna[0]['tamanho']);
        self::assertGreaterThanOrEqual($inicioDaColuna, $naColuna[0]['x'], 'cabe na coluna (o x é o começo do texto)');
        self::assertLessThanOrEqual(ImagemDaFolha::DIREITA, $naColuna[0]['x'] + $largura, 'cabe na coluna');
    }

    /** @return iterable<string, array{array<string, bool>, string, string}> */
    public static function batidasSemFacial(): iterable
    {
        yield '1 batida' => [['entrada' => true, 'saida' => false], 'Não (Saída)', 'Não (Saída)'];
        yield '2 batidas' => [['entrada' => false, 'saida' => false], 'Não (Entrada, Saída)', 'Não (E, S)'];
        yield '3 batidas' => [['entrada' => false, 'repouso' => false, 'retorno' => true, 'saida' => false], 'Não (Entrada, Repouso, Saída)', 'Não (E, I, S)'];
        yield '4 batidas' => [['entrada' => false, 'repouso' => false, 'retorno' => false, 'saida' => false], 'Não (Entrada, Repouso, Retorno, Saída)', 'Não (E, I, R, S)'];
    }

    /**
     * @param array<string, mixed>        $campos
     * @param list<array{string, string}> $justificativas tipo e situação
     */
    private function linha(array $campos, array $justificativas): LinhaDaFolhaImpressa
    {
        $data = '2026-10-12';
        $dia = $campos + [
            'diaMes' => '12', 'diaSemana' => 'ignorado', 'chaveDia' => $data,
            'entrada' => '', 'repouso' => '', 'retorno' => '', 'saida' => '',
            'fimSemana' => false, 'isFeriado' => false, 'nomeFeriado' => null,
            'minutosIntervalo' => null, 'minutosTrabalhadosDia' => null, 'saldoDia' => null, 'saldoAcumulado' => null,
            'registroIncompleto' => false, 'justificativa' => null, 'aConferir' => [],
        ];
        $doDia = array_map(static fn (array $j): JustificativaPonto => (new JustificativaPonto())->setData(new \DateTime($data))->setTipo($j[0])->setStatus($j[1]), $justificativas);

        return (new LinhasDaFolhaImpressa())->linha($dia, $doDia);
    }

    /**
     * Desenha a tabela só com este dia, na escala do PDF e com as fontes de verdade, e devolve a observação desenhada
     * (o texto que começa na coluna "Justificativa / Observações", abaixo do cabeçalho).
     *
     * @return array{texto: string, fonte: string, tamanho: float, x: float, y: float, cor: string}
     */
    private function observacaoDesenhada(LinhaDaFolhaImpressa $linha): array
    {
        $pastaDasFontes = dirname(__DIR__, 3) . '/vendor/dompdf/dompdf/lib/fonts';
        $fontes = [
            'normal'       => $pastaDasFontes . '/DejaVuSans.ttf',
            'negrito'      => $pastaDasFontes . '/DejaVuSans-Bold.ttf',
            'mono'         => $pastaDasFontes . '/DejaVuSansMono.ttf',
            'mono-negrito' => $pastaDasFontes . '/DejaVuSansMono-Bold.ttf',
        ];
        $this->pagina = new PaginaDaFolha(new TelaDoComprovante(ImagemDaFolha::ESCALA, $fontes, ImagemDaFolha::ALTURA, ImagemDaFolha::QUALIDADE_JPEG));
        (new TabelaDaFolha($this->pagina))->desenhar([$linha]);
        // M19.1: a observação mantém os 316; as colunas estreitas cederam a folga para o "Reconhecimento facial" (90).
        $inicioDaColuna = ImagemDaFolha::X + 30 + 60 + 54 * 4 + 72 + 48 + 58 + 6;
        $observacoes = array_values(array_filter(
            $this->pagina->textos(),
            static fn (array $t): bool => abs($t['x'] - $inicioDaColuna) < .01 && $t['y'] > TabelaDaFolha::TOPO + 36,
        ));
        self::assertCount(1, $observacoes, 'uma observação, numa linha só');

        return $observacoes[0];
    }
}
