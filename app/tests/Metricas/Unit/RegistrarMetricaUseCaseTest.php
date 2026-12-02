<?php

declare(strict_types=1);

namespace App\Tests\Metricas\Unit;

use App\Metricas\Enum\TipoDeMetrica;
use App\Metricas\Repository\MetricaDiaRepository;
use App\Metricas\Service\ModuloDaTela;
use App\Metricas\UseCase\RegistrarMetricaUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(RegistrarMetricaUseCase::class)]
final class RegistrarMetricaUseCaseTest extends TestCase
{
    /** @return iterable<string, array{string, ?string, TipoDeMetrica, string}> */
    public static function gravados(): iterable
    {
        yield 'acesso' => ['acesso', null, TipoDeMetrica::Acesso, ''];
        yield 'acesso ignora a chave enviada' => ['acesso', '/pasta/12', TipoDeMetrica::Acesso, ''];
        yield 'erro' => ['erro', '', TipoDeMetrica::Erro, ''];
        yield 'tela vira o módulo' => ['tela', '/pasta/12', TipoDeMetrica::Tela, 'Pasta'];
        yield 'tela desconhecida vira Outra' => ['tela', '/zzz', TipoDeMetrica::Tela, 'Outra'];
        yield 'conversão: pedido de espaço' => ['conversao', 'Pedido de espaço', TipoDeMetrica::Conversao, 'Pedido de espaço'];
        yield 'conversão: assinatura de espaço' => ['conversao', 'Assinatura de espaço', TipoDeMetrica::Conversao, 'Assinatura de espaço'];
        yield 'conversão: conta criada' => ['conversao', 'Conta criada', TipoDeMetrica::Conversao, 'Conta criada'];
        yield 'origem' => ['origem', 'google', TipoDeMetrica::Origem, 'google'];
        yield 'origem com hífen, sublinhado e dígito' => ['origem', 'meta_ads-2', TipoDeMetrica::Origem, 'meta_ads-2'];
        yield 'origem com 24 caracteres' => ['origem', str_repeat('a', 24), TipoDeMetrica::Origem, str_repeat('a', 24)];
    }

    #[DataProvider('gravados')]
    #[TestDox('grava $tipo com a chave "$chave" como $chaveGravada')]
    public function testGravaOQueVale(string $tipo, ?string $chave, TipoDeMetrica $esperado, string $chaveGravada): void
    {
        $repo = $this->createMock(MetricaDiaRepository::class);
        $repo->expects(self::once())->method('somarUm')->with(self::anything(), $esperado, $chaveGravada);

        self::assertTrue($this->useCase($repo)->executar($tipo, $chave));
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function descartados(): iterable
    {
        yield 'tipo vazio' => [null, null];
        yield 'tipo fora da lista' => ['clique', 'x'];
        yield 'tipo em maiúscula' => ['ACESSO', null];
        yield 'tela sem caminho' => ['tela', 'pasta'];
        yield 'tela vazia' => ['tela', null];
        yield 'conversão fora da lista' => ['conversao', 'Comprou'];
        yield 'conversão com outra caixa' => ['conversao', 'conta criada'];
        yield 'conversão sem chave' => ['conversao', null];
        yield 'origem com maiúscula' => ['origem', 'Google'];
        yield 'origem com espaço' => ['origem', 'meu site'];
        yield 'origem com 25 caracteres' => ['origem', str_repeat('a', 25)];
        yield 'origem vazia' => ['origem', ''];
        yield 'origem com ponto' => ['origem', 'a.b'];
    }

    #[DataProvider('descartados')]
    #[TestDox('descarta sem gravar: tipo "$tipo", chave "$chave"')]
    public function testDescartaLixo(?string $tipo, ?string $chave): void
    {
        $repo = $this->createMock(MetricaDiaRepository::class);
        $repo->expects(self::never())->method('somarUm');

        self::assertFalse($this->useCase($repo)->executar($tipo, $chave));
    }

    #[TestDox('o dia é o de São Paulo: 01h UTC de 3/12 ainda é 2/12 no Brasil')]
    public function testDiaEmSaoPaulo(): void
    {
        $repo = $this->createMock(MetricaDiaRepository::class);
        $repo->expects(self::once())->method('somarUm')->with(
            self::callback(static fn (\DateTimeImmutable $dia): bool => $dia->format('Y-m-d') === '2026-12-02'),
            TipoDeMetrica::Acesso,
            '',
        );
        $useCase = new RegistrarMetricaUseCase($repo, new ModuloDaTela(), new MockClock(new \DateTimeImmutable('2026-12-03 01:00:00', new \DateTimeZone('UTC'))));

        $useCase->executar('acesso', null);
    }

    #[TestDox('origem nova acima de 50 no dia soma em "outras"; origem já contada no dia continua com o nome dela')]
    public function testTetoDeOrigensPorDia(): void
    {
        $repo = $this->createMock(MetricaDiaRepository::class);
        $repo->method('chaveExiste')->willReturnCallback(static fn (\DateTimeImmutable $d, TipoDeMetrica $t, string $chave): bool => $chave === 'google');
        $repo->method('quantasChaves')->willReturn(RegistrarMetricaUseCase::ORIGENS_POR_DIA);
        $gravadas = [];
        $repo->method('somarUm')->willReturnCallback(static function (\DateTimeImmutable $d, TipoDeMetrica $t, string $chave) use (&$gravadas): void {
            $gravadas[] = $chave;
        });

        $this->useCase($repo)->executar('origem', 'campanha-nova');
        $this->useCase($repo)->executar('origem', 'google');

        self::assertSame([RegistrarMetricaUseCase::OUTRAS_ORIGENS, 'google'], $gravadas);
    }

    #[TestDox('abaixo do teto, origem nova grava com o próprio nome')]
    public function testOrigemAbaixoDoTeto(): void
    {
        $repo = $this->createMock(MetricaDiaRepository::class);
        $repo->method('chaveExiste')->willReturn(false);
        $repo->method('quantasChaves')->willReturn(RegistrarMetricaUseCase::ORIGENS_POR_DIA - 1);
        $repo->expects(self::once())->method('somarUm')->with(self::anything(), TipoDeMetrica::Origem, 'campanha-nova');

        $this->useCase($repo)->executar('origem', 'campanha-nova');
    }

    private function useCase(MetricaDiaRepository $repo): RegistrarMetricaUseCase
    {
        return new RegistrarMetricaUseCase($repo, new ModuloDaTela(), new MockClock(new \DateTimeImmutable('2026-12-02 12:00:00')));
    }
}
