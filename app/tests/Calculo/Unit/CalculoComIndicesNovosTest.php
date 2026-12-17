<?php

declare(strict_types=1);

namespace App\Tests\Calculo\Unit;

use App\AtualizacaoMonetaria\Enum\SerieIndice;
use App\AtualizacaoMonetaria\Repository\IndiceMonetarioRepository;
use App\AtualizacaoMonetaria\Service\TabelaIndices;
use App\Calculo\DTO\CalculoInput;
use App\Calculo\DTO\ErroDoCalculo;
use App\Calculo\DTO\ResultadoDoCalculo;
use App\Calculo\Service\CalculadoraDeAtualizacao;
use App\Calculo\Service\SeriesDoCalculo;
use App\Calculo\UseCase\CalcularAtualizacaoUseCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * As opções novas do campo "Índice de correção" (IPCA em todo o período, IPCA-E, IGP-M, IGP-DI, INCC), com séries
 * fabricadas à mão e contas conferidas na calculadora: nenhuma chamada ao Banco Central.
 */
final class CalculoComIndicesNovosTest extends TestCase
{
    private const DELTA = 1e-9;

    /** @param array<string, mixed> $campos */
    private function entrada(string $indice, array $campos = []): CalculoInput
    {
        return CalculoInput::fromArray($campos + [
            'idx' => $indice, 'jur' => 'nenhum', 'proj' => 'nao', 'ini' => 'valores', 'ate' => '2026-04-10',
            'vals' => [['d' => '2026-01-15', 'v' => '1.000,00', 't' => 'Parcela']],
        ]);
    }

    /** @param array<string, array<string, string>> $variacoes */
    private function series(array $variacoes): SeriesDoCalculo
    {
        return new SeriesDoCalculo(new TabelaIndices($variacoes));
    }

    /** @param array<string, array<string, string>> $variacoes */
    private function calcular(CalculoInput $in, array $variacoes): ResultadoDoCalculo
    {
        return (new CalculadoraDeAtualizacao())->calcular($in, $this->series($variacoes), '2026-04-30');
    }

    /** @return iterable<string, array{string, string}> */
    public static function opcoesNovas(): iterable
    {
        yield 'IPCA todo o período' => ['ipca', 'IPCA'];
        yield 'IPCA-E' => ['ipca_e', 'IPCA_E'];
        yield 'IGP-M' => ['igp_m', 'IGP_M'];
        yield 'IGP-DI' => ['igp_di', 'IGP_DI'];
        yield 'INCC' => ['incc', 'INCC'];
    }

    #[DataProvider('opcoesNovas')]
    public function testUmMesCorrigeSoOMesDoValor(string $opcao, string $serie): void
    {
        // R$ 1.000,00 de 15/01 até 10/02: conta o mês de janeiro (1,00%) e para antes de fevereiro
        $r = $this->calcular(
            $this->entrada($opcao, ['ate' => '2026-02-10']),
            [$serie => ['2026-01-01' => '1.000000', '2026-02-01' => '5.000000']],
        );

        self::assertEqualsWithDelta(1.01, $r->linhas[0]->fator, self::DELTA);
        self::assertEqualsWithDelta(1010.0, $r->linhas[0]->corrigido, self::DELTA);
        self::assertSame(0, $r->mesesSemIndice);
    }

    public function testVariosMesesAcumulamOFator(): void
    {
        // jan 1,00% · fev 0,50% · mar 0,30%: 1,01 x 1,005 x 1,003 = 1,0181 (1,01505 x 1,003 = 1,01809515)
        $r = $this->calcular(
            $this->entrada('igp_m', ['vals' => [['d' => '2026-01-15', 'v' => '2.000,00', 't' => '']]]),
            ['IGP_M' => ['2026-01-01' => '1.000000', '2026-02-01' => '0.500000', '2026-03-01' => '0.300000']],
        );

        self::assertEqualsWithDelta(1.01809515, $r->linhas[0]->fator, self::DELTA);
        self::assertEqualsWithDelta(2036.1903, $r->linhas[0]->corrigido, 1e-4);
    }

    public function testMesNegativoDeflacaoEntraNoCalculo(): void
    {
        // fev -0,40% (IGP-DI de deflação): 1.000,00 x 0,996 = 996,00 e o total fica ABAIXO do valor original
        $r = $this->calcular(
            $this->entrada('igp_di', ['ate' => '2026-03-05', 'vals' => [['d' => '2026-02-05', 'v' => '1.000,00', 't' => '']]]),
            ['IGP_DI' => ['2026-02-01' => '-0.400000']],
        );

        self::assertEqualsWithDelta(0.996, $r->linhas[0]->fator, self::DELTA);
        self::assertEqualsWithDelta(996.0, $r->linhas[0]->corrigido, self::DELTA);
        self::assertSame(0, $r->mesesSemIndice);
    }

    public function testDeflacaoNoMeioDeMesesPositivos(): void
    {
        // jan +1,00% · fev -0,50% : 1,01 x 0,995 = 1,00495
        $r = $this->calcular(
            $this->entrada('incc', ['ate' => '2026-03-10']),
            ['INCC' => ['2026-01-01' => '1.000000', '2026-02-01' => '-0.500000']],
        );

        self::assertEqualsWithDelta(1.00495, $r->linhas[0]->fator, self::DELTA);
    }

    public function testIpcaEmTodoOPeriodoNaoTrocaParaInpcAntesDeSetembroDe2024(): void
    {
        // a opção "oficial" usa INPC antes de 09/2024; "IPCA durante todo o período" usa o IPCA mesmo em 2024-01
        $variacoes = [
            'INPC' => ['2024-01-01' => '9.000000'],
            'IPCA' => ['2024-01-01' => '0.500000'],
        ];
        $base = ['ate' => '2024-02-10', 'vals' => [['d' => '2024-01-10', 'v' => '1.000,00', 't' => '']]];

        $ipca = $this->calcular($this->entrada('ipca', $base), $variacoes);
        $oficial = $this->calcular($this->entrada('oficial', $base), $variacoes);

        self::assertEqualsWithDelta(1.005, $ipca->linhas[0]->fator, self::DELTA);
        self::assertEqualsWithDelta(1.09, $oficial->linhas[0]->fator, self::DELTA, 'a opção de sempre não mudou');
    }

    public function testAsTresOpcoesDeSempreSeguemIguais(): void
    {
        $variacoes = ['INPC' => ['2026-01-01' => '2.000000'], 'IPCA' => ['2026-01-01' => '1.000000']];
        $base = ['ate' => '2026-02-10'];

        self::assertEqualsWithDelta(1.02, $this->calcular($this->entrada('inpc', $base), $variacoes)->linhas[0]->fator, self::DELTA);
        self::assertEqualsWithDelta(1.01, $this->calcular($this->entrada('oficial', $base), $variacoes)->linhas[0]->fator, self::DELTA);
        self::assertEqualsWithDelta(1.0, $this->calcular($this->entrada('nenhum', $base), $variacoes)->linhas[0]->fator, self::DELTA);
    }

    public function testMesSemIndiceNaoCorrigeEContaComoFaltante(): void
    {
        // série vai só até jan; fev e mar ficam sem índice com "não corrigir meses sem índice"
        $r = $this->calcular(
            $this->entrada('igp_m'),
            ['IGP_M' => ['2026-01-01' => '1.000000']],
        );

        self::assertEqualsWithDelta(1.01, $r->linhas[0]->fator, self::DELTA);
        self::assertSame(2, $r->mesesSemIndice);
    }

    public function testSelicNuncaEhOpcaoDeIndice(): void
    {
        $in = CalculoInput::fromArray(['idx' => 'selic']);

        self::assertSame('oficial', $in->indice, 'valor desconhecido cai no padrão de sempre');
        self::assertFalse(SerieIndice::SELIC->ehIndiceDeCorrecao());
        self::assertFalse(SerieIndice::TAXA_LEGAL->ehIndiceDeCorrecao());
        foreach (['IPCA_E', 'IGP_M', 'IGP_DI', 'INCC', 'INPC', 'IPCA'] as $nome) {
            self::assertTrue(SerieIndice::from($nome)->ehIndiceDeCorrecao(), $nome);
        }
    }

    public function testCodigosFonteEOrgaoDasSeriesNovas(): void
    {
        self::assertSame(['10764', '189', '190', '192'], array_map(static fn (SerieIndice $s): string => $s->codigoSgs(), [SerieIndice::IPCA_E, SerieIndice::IGP_M, SerieIndice::IGP_DI, SerieIndice::INCC]));
        self::assertSame('BCB/SGS/189', SerieIndice::IGP_M->fonte());
        self::assertSame(['IBGE', 'FGV', 'FGV', 'FGV'], array_map(static fn (SerieIndice $s): string => $s->orgao(), [SerieIndice::IPCA_E, SerieIndice::IGP_M, SerieIndice::IGP_DI, SerieIndice::INCC]));
    }

    public function testSeriesNecessariasSaoSoAsDaOpcaoEDosJuros(): void
    {
        $nomes = static fn (CalculoInput $in): array => array_map(static fn (SerieIndice $s): string => $s->value, $in->seriesNecessarias());

        self::assertSame(['IGP_M'], $nomes($this->entrada('igp_m')));
        self::assertSame(['IGP_M', 'SELIC', 'IPCA'], $nomes($this->entrada('igp_m', ['jur' => 'legal'])));
        self::assertSame(['INPC', 'IPCA', 'SELIC'], $nomes($this->entrada('oficial', ['jur' => 'legal'])));
        self::assertSame(['INPC'], $nomes($this->entrada('inpc')));
        self::assertSame([], $nomes($this->entrada('nenhum', ['jur' => '1'])));
    }

    // ---------- caso de uso: série faltando e data antes do início ----------

    /** @param array<string, array<string, string>> $variacoes */
    private function useCase(array $variacoes): CalcularAtualizacaoUseCase
    {
        $repositorio = $this->createStub(IndiceMonetarioRepository::class);
        $repositorio->method('carregarTabela')->willReturn(new TabelaIndices($variacoes));
        $tradutor = $this->createStub(TranslatorInterface::class);
        $tradutor->method('trans')->willReturnCallback(static fn (string $id, array $p = []): string => $id . ($p === [] ? '' : ' ' . json_encode($p, \JSON_UNESCAPED_UNICODE)));

        return new CalcularAtualizacaoUseCase($repositorio, new CalculadoraDeAtualizacao(), new MockClock('2026-04-30 12:00:00'), $tradutor);
    }

    /** INPC, IPCA e Selic de jan a mar/2026, o que o sistema já tinha antes das opções novas. */
    private static function basesDeSempre(): array
    {
        $meses = ['2026-01-01' => '0.500000', '2026-02-01' => '0.400000', '2026-03-01' => '0.300000'];

        return ['INPC' => $meses, 'IPCA' => $meses, 'SELIC' => ['2026-01-01' => '1.000000', '2026-02-01' => '1.000000', '2026-03-01' => '1.000000']];
    }

    public function testIndiceNovoNaoCarregadoAvisaQualFaltaSemDerrubarOutros(): void
    {
        $useCase = $this->useCase(self::basesDeSempre());

        $novo = $useCase->executar($this->entrada('igp_m', ['proj' => 'nao']));
        $oficial = $useCase->executar($this->entrada('oficial', ['jur' => 'legal']));
        $inpc = $useCase->executar($this->entrada('inpc'));
        $ipca = $useCase->executar($this->entrada('ipca'));

        self::assertInstanceOf(ErroDoCalculo::class, $novo);
        self::assertStringContainsString('calculo.erro.indice_nao_carregado', $novo->mensagem);
        self::assertStringContainsString('IGP-M', $novo->mensagem);
        self::assertInstanceOf(ResultadoDoCalculo::class, $oficial, 'quem usa o índice de sempre nunca é derrubado');
        self::assertInstanceOf(ResultadoDoCalculo::class, $inpc);
        self::assertInstanceOf(ResultadoDoCalculo::class, $ipca);
    }

    public function testSerieDeSempreFaltandoMantemAMensagemDeSempre(): void
    {
        $r = $this->useCase([])->executar($this->entrada('inpc'));

        self::assertInstanceOf(ErroDoCalculo::class, $r);
        self::assertSame('calculo.erro.sem_indices', $r->mensagem);
    }

    public function testIndiceNovoCarregadoNaoPrecisaDasOutrasSeries(): void
    {
        // só IGP-M gravado, sem INPC, IPCA nem Selic: serve para quem escolheu IGP-M com juros simples
        $r = $this->useCase(['IGP_M' => ['2026-01-01' => '1.000000', '2026-02-01' => '1.000000', '2026-03-01' => '1.000000']])->executar($this->entrada('igp_m'));

        self::assertInstanceOf(ResultadoDoCalculo::class, $r);
        self::assertEqualsWithDelta(1.030301, $r->linhas[0]->fator, self::DELTA);
    }

    public function testDataAnteriorAoInicioDaSerieDaMensagemClaraEnaoTaxaZero(): void
    {
        $useCase = $this->useCase(['INCC' => ['2026-01-01' => '1.000000', '2026-02-01' => '1.000000', '2026-03-01' => '1.000000']]);

        $antes = $useCase->executar($this->entrada('incc', ['proj' => 'media', 'vals' => [['d' => '2025-12-10', 'v' => '100,00', 't' => '']]]));
        $abatimento = $useCase->executar($this->entrada('incc', ['abats' => [['d' => '2025-11-30', 'v' => '10,00', 't' => '']]]));
        $noInicio = $useCase->executar($this->entrada('incc', ['vals' => [['d' => '2026-01-01', 'v' => '100,00', 't' => '']]]));

        self::assertInstanceOf(ErroDoCalculo::class, $antes);
        self::assertStringContainsString('calculo.erro.antes_do_inicio_da_serie', $antes->mensagem);
        self::assertStringContainsString('"indice":"INCC"', $antes->mensagem);
        self::assertStringContainsString('"inicio":"01\/2026"', $antes->mensagem);
        self::assertStringContainsString('"data":"10\/12\/2025"', $antes->mensagem);
        self::assertInstanceOf(ErroDoCalculo::class, $abatimento, 'abatimento antigo também');
        self::assertInstanceOf(ResultadoDoCalculo::class, $noInicio, 'o primeiro mês da série é aceito');
    }

    public function testDataFinalAntesDoInicioNaoGeraErro(): void
    {
        // valor e data final no mesmo mês anterior à série: nenhum mês é corrigido, então não há o que recusar
        $r = $this->useCase(['INCC' => ['2026-01-01' => '1.000000']])->executar($this->entrada('incc', ['ate' => '2025-12-20', 'vals' => [['d' => '2025-12-10', 'v' => '100,00', 't' => '']]]));

        self::assertInstanceOf(ResultadoDoCalculo::class, $r);
    }
}
