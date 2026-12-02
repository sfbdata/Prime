<?php

declare(strict_types=1);

namespace App\Tests\Contribua\Unit;

use App\Contribua\Entity\ConfiguracaoDoEspaco;
use App\Contribua\Repository\ConfiguracaoDoEspacoRepository;
use App\Contribua\UseCase\ConfigurarCompraDeEspacoUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(ConfigurarCompraDeEspacoUseCase::class)]
#[CoversClass(ConfiguracaoDoEspaco::class)]
final class ConfigurarCompraDeEspacoUseCaseTest extends TestCase
{
    #[TestDox('Padrão do dono: liberação automática ligada e 24 horas de exibição')]
    public function testPadrao(): void
    {
        $configuracao = new ConfiguracaoDoEspaco();

        self::assertTrue($configuracao->isLiberacaoAutomatica());
        self::assertSame(24, $configuracao->getHorasDeExibicao());
    }

    #[TestDox('Grava a chave e as horas e salva com flush')]
    public function testGrava(): void
    {
        $configuracao = new ConfiguracaoDoEspaco();
        $repositorio = $this->createMock(ConfiguracaoDoEspacoRepository::class);
        $repositorio->method('atual')->willReturn($configuracao);
        $repositorio->expects(self::once())->method('salvar')->with($configuracao, true);

        (new ConfigurarCompraDeEspacoUseCase($repositorio))->executar(false, 72);

        self::assertFalse($configuracao->isLiberacaoAutomatica());
        self::assertSame(72, $configuracao->getHorasDeExibicao());
    }

    #[TestDox('Pix recorrente: nasce ligado; ausente (null) mantém o valor; true/false gravam')]
    public function testPixRecorrente(): void
    {
        $configuracao = new ConfiguracaoDoEspaco();
        $repositorio = $this->createMock(ConfiguracaoDoEspacoRepository::class);
        $repositorio->method('atual')->willReturn($configuracao);
        $caso = new ConfigurarCompraDeEspacoUseCase($repositorio);
        self::assertTrue($configuracao->isPixRecorrente(), 'padrão do Samuel: ligado');

        $caso->executar(true, 24);
        self::assertTrue($configuracao->isPixRecorrente(), 'ausente mantém');

        $caso->executar(true, 24, false);
        self::assertFalse($configuracao->isPixRecorrente());

        $caso->executar(false, 48);
        self::assertFalse($configuracao->isPixRecorrente(), 'ausente mantém desligado');

        $caso->executar(false, 48, true);
        self::assertTrue($configuracao->isPixRecorrente());
    }

    #[TestDox('Os limites 1 e 720 horas valem')]
    #[DataProvider('limitesValidos')]
    public function testLimitesValidos(int $horas): void
    {
        $configuracao = new ConfiguracaoDoEspaco();
        $configuracao->definirCompraDeEspaco(true, $horas);

        self::assertSame($horas, $configuracao->getHorasDeExibicao());
    }

    /** @return iterable<string, array{int}> */
    public static function limitesValidos(): iterable
    {
        yield 'mínimo' => [1];
        yield 'máximo' => [720];
    }

    #[TestDox('0, 721 e negativo são recusados com a mensagem do domínio; nada é salvo nem alterado')]
    #[DataProvider('limitesInvalidos')]
    public function testLimitesInvalidos(int $horas): void
    {
        $configuracao = new ConfiguracaoDoEspaco();
        $repositorio = $this->createMock(ConfiguracaoDoEspacoRepository::class);
        $repositorio->method('atual')->willReturn($configuracao);
        $repositorio->expects(self::never())->method('salvar');

        try {
            (new ConfigurarCompraDeEspacoUseCase($repositorio))->executar(false, $horas);
            self::fail('Devia recusar');
        } catch (\DomainException $e) {
            self::assertSame('Informe de 1 a 720 horas de exibição.', $e->getMessage());
        }
        self::assertTrue($configuracao->isLiberacaoAutomatica(), 'a chave também não muda quando as horas são recusadas');
        self::assertSame(24, $configuracao->getHorasDeExibicao());
    }

    /** @return iterable<string, array{int}> */
    public static function limitesInvalidos(): iterable
    {
        yield 'zero' => [0];
        yield 'acima do máximo' => [721];
        yield 'negativo' => [-5];
    }
}
