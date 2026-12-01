<?php

declare(strict_types=1);

namespace App\Tests\ServiceDesk\Unit;

use App\ServiceDesk\Entity\ServicoDoServiceDesk;
use App\ServiceDesk\Enum\ChaveDaCobranca;
use App\ServiceDesk\Enum\CobradoPor;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(ServicoDoServiceDesk::class)]
#[CoversClass(CobradoPor::class)]
#[CoversClass(ChaveDaCobranca::class)]
final class ServicoDoServiceDeskTest extends TestCase
{
    #[TestDox('nasce com os dados dados e o nome sem espaços nas pontas')]
    public function testNasce(): void
    {
        $s = new ServicoDoServiceDesk('  Hora técnica ', 12_000, CobradoPor::Hora, true, 2);

        self::assertSame('Hora técnica', $s->getNome());
        self::assertSame(12_000, $s->getValorCentavos());
        self::assertSame(CobradoPor::Hora, $s->getCobradoPor());
        self::assertTrue($s->isOfertado());
        self::assertSame(2, $s->getOrdem());
        self::assertNull($s->getId());
    }

    #[TestDox('valor negativo ou acima de R$ 100.000,00 é recusado, no construtor e na alteração; zero vale')]
    public function testValor(): void
    {
        self::assertSame(0, (new ServicoDoServiceDesk('X', 0, CobradoPor::Servico, false, 1))->getValorCentavos());
        foreach ([-1, ServicoDoServiceDesk::VALOR_MAXIMO_CENTAVOS + 1] as $invalido) {
            try {
                new ServicoDoServiceDesk('X', $invalido, CobradoPor::Servico, false, 1);
                self::fail('devia recusar ' . $invalido);
            } catch (\DomainException) {
                self::assertTrue(true);
            }
        }
        $s = new ServicoDoServiceDesk('X', 100, CobradoPor::Mes, false, 1);
        $this->expectException(\DomainException::class);
        $s->alterarValor(-5);
    }

    #[TestDox('nome vazio no construtor é recusado; 121 caracteres também; 120 vale')]
    public function testNome(): void
    {
        self::assertSame(120, mb_strlen((new ServicoDoServiceDesk(str_repeat('á', 120), 0, CobradoPor::Mes, false, 1))->getNome()));
        foreach (['', '   ', str_repeat('a', 121)] as $invalido) {
            try {
                new ServicoDoServiceDesk($invalido, 0, CobradoPor::Mes, false, 1);
                self::fail('devia recusar o nome');
            } catch (\DomainException) {
                self::assertTrue(true);
            }
        }
    }

    #[TestDox('renomear em branco mantém o nome anterior (como o desenho); com texto, troca')]
    public function testRenomear(): void
    {
        $s = new ServicoDoServiceDesk('Antigo', 0, CobradoPor::Mes, false, 1);

        $s->renomear('   ');
        self::assertSame('Antigo', $s->getNome());
        $s->renomear(' Novo ');
        self::assertSame('Novo', $s->getNome());
    }

    #[TestDox('alterar valor, unidade e oferta muda o dado e a data da alteração')]
    public function testAlteracoes(): void
    {
        $antes = new \DateTimeImmutable('2026-12-01 10:00:00');
        $depois = new \DateTimeImmutable('2026-12-02 10:00:00');
        $s = new ServicoDoServiceDesk('X', 0, CobradoPor::Servico, false, 1, $antes);

        $s->alterarValor(4_990, $depois);
        $s->alterarCobradoPor(CobradoPor::Chamado, $depois);
        $s->definirOfertado(true, $depois);

        self::assertSame(4_990, $s->getValorCentavos());
        self::assertSame(CobradoPor::Chamado, $s->getCobradoPor());
        self::assertTrue($s->isOfertado());
        self::assertSame($depois, $s->getAlteradoEm());
    }

    #[TestDox('o enum tem as quatro unidades do desenho, com o valor gravado na coluna')]
    public function testEnumCobradoPor(): void
    {
        self::assertSame(['chamado', 'hora', 'servico', 'mes'], array_map(static fn (CobradoPor $c): string => $c->value, CobradoPor::cases()));
        self::assertSame(CobradoPor::Servico, CobradoPor::tryFrom('servico'));
        self::assertNull(CobradoPor::tryFrom('serviço'));
    }

    #[TestDox('as cinco chaves da cobrança: só "cobrar" começa desligada')]
    public function testChaves(): void
    {
        self::assertSame(['cobrar', 'pedirAceite', 'cartao', 'pix', 'saldo'], array_map(static fn (ChaveDaCobranca $c): string => $c->value, ChaveDaCobranca::cases()));
        self::assertFalse(ChaveDaCobranca::Cobrar->padrao());
        foreach ([ChaveDaCobranca::PedirAceite, ChaveDaCobranca::Cartao, ChaveDaCobranca::Pix, ChaveDaCobranca::Saldo] as $chave) {
            self::assertTrue($chave->padrao(), $chave->value);
        }
    }
}
