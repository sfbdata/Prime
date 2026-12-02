<?php

declare(strict_types=1);

namespace App\Tests\Metricas\Unit;

use App\Legal\Repository\ConsentimentoCookiesRepository;
use App\Metricas\Enum\TipoDeMetrica;
use App\Metricas\Repository\MetricaDiaRepository;
use App\Metricas\UseCase\ConsultarMetricasUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(ConsultarMetricasUseCase::class)]
final class ConsultarMetricasUseCaseTest extends TestCase
{
    #[TestDox('período inválido cai em 14 dias; a janela termina hoje (dia de São Paulo) e a série não tem buraco')]
    public function testPeriodoPadraoESerieSemBuraco(): void
    {
        $metricas = $this->createMock(MetricaDiaRepository::class);
        $metricas->method('totaisPorDia')->willReturn([
            ['dia' => '2026-12-02', 'tipo' => 'acesso', 'total' => 40],
            ['dia' => '2026-12-02', 'tipo' => 'erro', 'total' => 2],
            ['dia' => '2026-11-25', 'tipo' => 'acesso', 'total' => 10],
        ]);
        $metricas->method('somasPorChave')->willReturn([]);
        $consent = $this->createMock(ConsentimentoCookiesRepository::class);
        $consent->method('totais')->willReturn(['aceitou' => 0, 'recusou' => 0, 'personalizou' => 0, 'funcionalidade' => 0, 'desempenho' => 0, 'publicidade' => 0]);

        $dados = $this->useCase($metricas, $consent)->executar(5);

        self::assertSame(14, $dados['dias']);
        self::assertSame('2026-11-19', $dados['de']);
        self::assertSame('2026-12-02', $dados['ate']);
        self::assertCount(14, $dados['serie']);
        self::assertSame(['dia' => '2026-12-02', 'acessos' => 40, 'erros' => 2], $dados['serie'][13]);
        self::assertSame(['dia' => '2026-11-25', 'acessos' => 10, 'erros' => 0], $dados['serie'][6]);
        self::assertSame(['dia' => '2026-11-20', 'acessos' => 0, 'erros' => 0], $dados['serie'][1]);
    }

    #[TestDox('os períodos 7, 30 e 90 são aceitos; telas, conversões e origens vêm do repositório, e o consentimento é de todos os registros')]
    public function testPeriodosEListas(): void
    {
        $metricas = $this->createMock(MetricaDiaRepository::class);
        $metricas->method('totaisPorDia')->willReturn([]);
        $metricas->method('somasPorChave')->willReturnCallback(static fn (TipoDeMetrica $tipo): array => [['chave' => $tipo->value, 'total' => 3]]);
        $consent = $this->createMock(ConsentimentoCookiesRepository::class);
        $totais = ['aceitou' => 4, 'recusou' => 1, 'personalizou' => 2, 'funcionalidade' => 5, 'desempenho' => 4, 'publicidade' => 3];
        $consent->method('totais')->willReturn($totais);
        $useCase = $this->useCase($metricas, $consent);

        foreach ([7, 30, 90] as $dias) {
            self::assertCount($dias, $useCase->executar($dias)['serie']);
        }
        $dados = $useCase->executar(7);
        self::assertSame([['chave' => 'tela', 'total' => 3]], $dados['telas']);
        self::assertSame([['chave' => 'conversao', 'total' => 3]], $dados['conversoes']);
        self::assertSame([['chave' => 'origem', 'total' => 3]], $dados['origens']);
        self::assertSame($totais, $dados['consentimento']);
    }

    private function useCase(MetricaDiaRepository $metricas, ConsentimentoCookiesRepository $consent): ConsultarMetricasUseCase
    {
        return new ConsultarMetricasUseCase($metricas, $consent, new MockClock(new \DateTimeImmutable('2026-12-02 12:00:00')));
    }
}
