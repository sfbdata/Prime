<?php

declare(strict_types=1);

namespace App\Tests\Recompensa\Unit;

use App\Recompensa\Entity\MovimentoDoCaixa;
use App\Recompensa\Exception\RecompensaRecusada;
use App\Tests\Indicacao\Support\Pessoas;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(MovimentoDoCaixa::class)]
final class MovimentoDoCaixaTest extends TestCase
{
    private const EM = '2026-12-01 12:00:00';

    private function em(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::EM);
    }

    #[TestDox('aporte: entrada com origem aporte, sem indicador, descrição aparada')]
    public function testAporte(): void
    {
        $master = Pessoas::master();
        $m = MovimentoDoCaixa::aporte(150000, '  Verba de marketing  ', $master, $this->em());

        self::assertSame(['entrada', 'aporte', 150000, 'Verba de marketing'], [$m->getTipo(), $m->getOrigem(), $m->getValorCentavos(), $m->getDescricao()]);
        self::assertTrue($m->ehEntrada());
        self::assertNull($m->getIndicador());
        self::assertSame($master, $m->getCriadoPor());
        self::assertEquals($this->em(), $m->getCriadoEm());
        self::assertNull($m->getId());
    }

    #[TestDox('aporte sem descrição (nula ou em branco) vale "Aporte do Master"')]
    public function testAporteComDescricaoPadrao(): void
    {
        self::assertSame('Aporte do Master', MovimentoDoCaixa::aporte(100, null, null, $this->em())->getDescricao());
        self::assertSame('Aporte do Master', MovimentoDoCaixa::aporte(100, "  \t ", null, $this->em())->getDescricao());
    }

    #[TestDox('repasse da receita: entrada receita_do_mes com a descrição "N% da receita do mês"')]
    public function testReceitaDoMes(): void
    {
        $m = MovimentoDoCaixa::receitaDoMes(1234, 20, null, $this->em());

        self::assertSame(['entrada', 'receita_do_mes', 1234, '20% da receita do mês'], [$m->getTipo(), $m->getOrigem(), $m->getValorCentavos(), $m->getDescricao()]);
        self::assertNull($m->getIndicador());
    }

    #[TestDox('pagamento: saída com o indicador e "Pagamento a <nome>"')]
    public function testPagamento(): void
    {
        $ana = Pessoas::usuario(7, 'Ana Souza');
        $m = MovimentoDoCaixa::pagamento(4000, $ana, ' Ana Souza ', Pessoas::master(), $this->em());

        self::assertSame(['saida', 'pagamento', 4000, 'Pagamento a Ana Souza'], [$m->getTipo(), $m->getOrigem(), $m->getValorCentavos(), $m->getDescricao()]);
        self::assertFalse($m->ehEntrada());
        self::assertSame($ana, $m->getIndicador());
    }

    #[TestDox('pagamento a um nome enorme corta a descrição nos 255 caracteres')]
    public function testPagamentoComNomeLongo(): void
    {
        $m = MovimentoDoCaixa::pagamento(100, Pessoas::usuario(7), str_repeat('á', 400), null, $this->em());

        self::assertSame(255, mb_strlen($m->getDescricao()));
        self::assertStringStartsWith('Pagamento a áá', $m->getDescricao());
    }

    /** @return iterable<string, array{int}> */
    public static function valoresRecusados(): iterable
    {
        yield 'zero' => [0];
        yield 'negativo' => [-1];
        yield 'acima do teto' => [MovimentoDoCaixa::VALOR_MAXIMO + 1];
    }

    #[DataProvider('valoresRecusados')]
    #[TestDox('recusa valor zero, negativo ou acima de R$ 9.999.999,99, em qualquer fábrica')]
    public function testRecusaValor(int $valor): void
    {
        foreach ([
            static fn () => MovimentoDoCaixa::aporte($valor, null, null, new \DateTimeImmutable()),
            static fn () => MovimentoDoCaixa::receitaDoMes($valor, 20, null, new \DateTimeImmutable()),
            static fn () => MovimentoDoCaixa::pagamento($valor, Pessoas::usuario(1), 'Ana', null, new \DateTimeImmutable()),
        ] as $fabrica) {
            try {
                $fabrica();
                self::fail('o valor ' . $valor . ' devia ser recusado');
            } catch (RecompensaRecusada) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[TestDox('o teto exato e 1 centavo são aceitos')]
    public function testLimitesAceitos(): void
    {
        self::assertSame(1, MovimentoDoCaixa::aporte(1, null, null, $this->em())->getValorCentavos());
        self::assertSame(MovimentoDoCaixa::VALOR_MAXIMO, MovimentoDoCaixa::aporte(MovimentoDoCaixa::VALOR_MAXIMO, null, null, $this->em())->getValorCentavos());
    }

    #[TestDox('descrição do aporte com mais de 255 caracteres é recusada')]
    public function testRecusaDescricaoLonga(): void
    {
        $this->expectException(RecompensaRecusada::class);
        MovimentoDoCaixa::aporte(100, str_repeat('a', 256), null, $this->em());
    }
}
