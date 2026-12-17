<?php

declare(strict_types=1);

namespace App\Tests\Calculo\Unit;

use App\AtualizacaoMonetaria\Repository\IndiceMonetarioRepository;
use App\Calculo\DTO\CalculoInput;
use App\Calculo\Service\ApresentacaoDoCalculo;
use App\Calculo\UseCase\ConsultarStatusDosIndicesUseCase;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Selo e detalhe por índice (fonte, último mês, última importação) e a fonte citada no PDF. */
final class StatusEFonteDosIndicesTest extends TestCase
{
    private function tradutor(): TranslatorInterface
    {
        $tradutor = $this->createStub(TranslatorInterface::class);
        $tradutor->method('trans')->willReturnCallback(static fn (string $id, array $p = []): string => $id . ($p === [] ? '' : ' ' . json_encode($p, \JSON_UNESCAPED_UNICODE)));

        return $tradutor;
    }

    /** @param array<string, array{ultima: \DateTimeImmutable, importadoEm: \DateTimeImmutable}> $resumo */
    private function obterStatus(array $resumo): array
    {
        $repositorio = $this->createStub(IndiceMonetarioRepository::class);
        $repositorio->method('resumoPorSerie')->willReturn($resumo);
        $repositorio->method('ultimaCompetenciaPublicada')->willReturnCallback(static fn ($serie): ?\DateTimeImmutable => $resumo[$serie->value]['ultima'] ?? null);

        return (new ConsultarStatusDosIndicesUseCase($repositorio, new ArrayAdapter(), new MockClock('2026-12-17 10:00:00'), $this->tradutor()))->executar();
    }

    private static function linha(string $ultima, string $importado): array
    {
        return ['ultima' => new \DateTimeImmutable($ultima), 'importadoEm' => new \DateTimeImmutable($importado)];
    }

    public function testDetalheDizFonteUltimoMesEUltimaImportacao(): void
    {
        $status = $this->obterStatus([
            'INPC' => self::linha('2026-11-01', '2026-12-11 01:00:00'),
            'IPCA' => self::linha('2026-11-01', '2026-12-11 01:00:00'),
            'SELIC' => self::linha('2026-11-01', '2026-12-11 01:00:00'),
            'IGP_M' => self::linha('2026-11-01', '2026-12-01 01:00:30'),
        ]);

        $texto = $status['detalhes']['igp_m']['texto'];
        self::assertTrue($status['detalhes']['igp_m']['carregado']);
        self::assertStringContainsString('"ultimo":"11\/2026"', $texto);
        self::assertStringContainsString('"importado":"01\/12\/2026"', $texto, 'importado_em, não a data da tentativa');
        self::assertStringContainsString('\"orgao\":\"FGV\"', $texto);
        self::assertStringContainsString('\"codigos\":\"189\"', $texto);
        self::assertArrayNotHasKey('nenhum', $status['detalhes']);
    }

    public function testIndiceNovoAindaNaoImportadoAvisaSemPorOSeloEmErro(): void
    {
        $status = $this->obterStatus([
            'INPC' => self::linha('2026-11-01', '2026-12-11 01:00:00'),
            'IPCA' => self::linha('2026-11-01', '2026-12-11 01:00:00'),
            'SELIC' => self::linha('2026-11-01', '2026-12-11 01:00:00'),
        ]);

        self::assertSame('ok', $status['estado'], 'série nova faltando nunca derruba o selo de quem usa INPC e IPCA');
        self::assertFalse($status['detalhes']['incc']['carregado']);
        self::assertStringContainsString('detalhe_nao_carregado', $status['detalhes']['incc']['texto']);
        self::assertStringContainsString('"indice":"INCC"', $status['detalhes']['incc']['texto']);
        self::assertTrue($status['detalhes']['inpc']['carregado']);
    }

    public function testOpcaoOficialUsaAImportacaoMaisRecenteDasDuasSeries(): void
    {
        $status = $this->obterStatus([
            'INPC' => self::linha('2026-11-01', '2026-12-11 01:00:00'),
            'IPCA' => self::linha('2026-11-01', '2026-12-12 01:00:00'),
            'SELIC' => self::linha('2026-11-01', '2026-12-11 01:00:00'),
        ]);

        self::assertStringContainsString('"importado":"12\/12\/2026"', $status['detalhes']['oficial']['texto']);
        self::assertStringContainsString('\"codigos\":\"188 e 433\"', $status['detalhes']['oficial']['texto']);
    }

    public function testSemNadaImportadoOSeloEmErroContinuaComoAntes(): void
    {
        $status = $this->obterStatus([]);

        self::assertSame('erro', $status['estado']);
        self::assertSame('calculo.indices.indisponiveis', $status['texto']);
    }

    public function testNotaDoPdfCitaOIndiceUsadoEAFonteSoParaAsOpcoesNovas(): void
    {
        $apresentacao = new ApresentacaoDoCalculo($this->tradutor());

        $igpm = $apresentacao->notaDeIndices(CalculoInput::fromArray(['idx' => 'igp_m']));
        $ipcaE = $apresentacao->notaDeIndices(CalculoInput::fromArray(['idx' => 'ipca_e']));
        $oficial = $apresentacao->notaDeIndices(CalculoInput::fromArray(['idx' => 'oficial']));
        $inpc = $apresentacao->notaDeIndices(CalculoInput::fromArray(['idx' => 'inpc']));

        self::assertStringContainsString('calculo.pdf.nota_indice_serie', $igpm);
        self::assertStringContainsString('"indice":"IGP-M","orgao":"FGV","codigo":"189"', $igpm);
        self::assertStringContainsString('"indice":"IPCA-E","orgao":"IBGE","codigo":"10764"', $ipcaE);
        self::assertSame('calculo.pdf.nota_indices', $oficial, 'texto de sempre');
        self::assertSame('calculo.pdf.nota_indices', $inpc);
        self::assertSame('calculo.criterio.indice_igp_m', $apresentacao->criterioDeIndice(CalculoInput::fromArray(['idx' => 'igp_m'])));
        self::assertSame('calculo.criterio.indice_oficial', $apresentacao->criterioDeIndice(CalculoInput::fromArray([])));
    }
}
