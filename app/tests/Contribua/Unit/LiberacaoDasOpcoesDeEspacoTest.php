<?php

declare(strict_types=1);

namespace App\Tests\Contribua\Unit;

use App\Contribua\Entity\EspacoDoEscritorio;
use App\Contribua\Enum\OrigemDaLiberacao;
use App\Contribua\Service\LiberacaoDasOpcoesDeEspaco;
use App\Tests\Contribua\Doubles\CriaSituacaoDoEspaco;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(LiberacaoDasOpcoesDeEspaco::class)]
#[CoversClass(EspacoDoEscritorio::class)]
final class LiberacaoDasOpcoesDeEspacoTest extends TestCase
{
    use CriaSituacaoDoEspaco;

    /** @return iterable<string, array{float, bool}> */
    public static function usosEm10Gb(): iterable
    {
        yield '9,6 GB (96%) não libera' => [9.6, false];
        yield '9,69 GB (96,9%) não libera, mesmo arredondando para 97' => [9.69, false];
        yield '9,7 GB (97%) libera' => [9.7, true];
        yield '10 GB (100%) libera' => [10.0, true];
        yield '24 GB (240%) libera' => [24.0, true];
    }

    #[DataProvider('usosEm10Gb')]
    #[TestDox('Sem liberação do Master, libera só com uso a partir de 97% do limite')]
    public function testRegraDos97PorCento(float $usoEmGb, bool $liberadas): void
    {
        $retrato = $this->situacaoDeTeste($this->gb($usoEmGb))->doEscritorio(7);

        self::assertSame($liberadas, $retrato->opcoesLiberadas);
        self::assertSame($liberadas ? OrigemDaLiberacao::Auto : null, $retrato->liberadaPor);
    }

    #[TestDox('A marca automática vale pelas horas de exibição, mesmo com o uso abaixo de 97% (a marca já foi gravada)')]
    public function testAutoVale24HorasDepoisDeGravada(): void
    {
        $espaco = new EspacoDoEscritorio($this->escritorioDeTeste(), $this->planosDeTeste()->free());
        $espaco->liberarOpcoes(OrigemDaLiberacao::Auto, new \DateTimeImmutable());

        self::assertTrue($this->situacaoDeTeste($this->gb(5), $espaco)->doEscritorio(7)->opcoesLiberadas);
        self::assertSame(OrigemDaLiberacao::Auto, $this->situacaoDeTeste($this->gb(9.8), $espaco)->doEscritorio(7)->liberadaPor);
    }

    #[TestDox('origem(): sem registro vale Auto só a partir de 97%; sem espaço também')]
    public function testOrigemSemRegistro(): void
    {
        $agora = new \DateTimeImmutable('2026-12-02 10:00:00');
        $semRegistro = new EspacoDoEscritorio($this->escritorioDeTeste(), $this->planosDeTeste()->free());

        foreach ([null, $semRegistro] as $espaco) {
            self::assertNull(LiberacaoDasOpcoesDeEspaco::origem($espaco, $this->gb(9.6), $this->gb(10), $agora, 24));
            self::assertSame(OrigemDaLiberacao::Auto, LiberacaoDasOpcoesDeEspaco::origem($espaco, $this->gb(9.7), $this->gb(10), $agora, 24));
            self::assertNull(LiberacaoDasOpcoesDeEspaco::origem($espaco, $this->gb(50), null, $agora, 24), 'sem limite, nunca');
        }
        self::assertNull(LiberacaoDasOpcoesDeEspaco::visiveisAte($semRegistro, 24));
        self::assertNull(LiberacaoDasOpcoesDeEspaco::visiveisAte(null, 24));
    }

    #[TestDox('Prazo vencido: a liberação some depois de gravada em + horas; o Master renovando renova o prazo')]
    public function testPrazoVencidoERenovacao(): void
    {
        $gravada = new \DateTimeImmutable('2026-12-02 10:00:00');
        $espaco = new EspacoDoEscritorio($this->escritorioDeTeste(), $this->planosDeTeste()->free());
        $espaco->liberarOpcoes(OrigemDaLiberacao::Master, $gravada);

        self::assertEquals(new \DateTimeImmutable('2026-12-03 10:00:00'), LiberacaoDasOpcoesDeEspaco::visiveisAte($espaco, 24));
        self::assertSame(OrigemDaLiberacao::Master, LiberacaoDasOpcoesDeEspaco::origem($espaco, $this->gb(1), $this->gb(10), new \DateTimeImmutable('2026-12-03 09:59:59'), 24));
        self::assertNull(LiberacaoDasOpcoesDeEspaco::origem($espaco, $this->gb(1), $this->gb(10), new \DateTimeImmutable('2026-12-03 10:00:00'), 24), 'no instante do fim já recolheu');
        self::assertNull(LiberacaoDasOpcoesDeEspaco::origem($espaco, $this->gb(1), $this->gb(10), new \DateTimeImmutable('2026-12-04 10:00:00'), 24));
        self::assertSame(OrigemDaLiberacao::Master, LiberacaoDasOpcoesDeEspaco::origem($espaco, $this->gb(1), $this->gb(10), new \DateTimeImmutable('2026-12-04 09:59:59'), 48), 'as horas vêm da configuração');

        self::assertTrue($espaco->liberarOpcoes(OrigemDaLiberacao::Master, new \DateTimeImmutable('2026-12-04 08:00:00')), 'o Master sempre grava');
        self::assertSame(OrigemDaLiberacao::Master, LiberacaoDasOpcoesDeEspaco::origem($espaco, $this->gb(1), $this->gb(10), new \DateTimeImmutable('2026-12-04 10:00:00'), 24));
    }

    #[TestDox('Depois de qualquer registro, os 97% não liberam sozinhos de novo: Auto vencida some mesmo com uso alto')]
    public function testAutoVencidaNaoVoltaCom97(): void
    {
        $espaco = new EspacoDoEscritorio($this->escritorioDeTeste(), $this->planosDeTeste()->free());
        $espaco->liberarOpcoes(OrigemDaLiberacao::Auto, new \DateTimeImmutable('2026-12-02 10:00:00'));

        self::assertNull(LiberacaoDasOpcoesDeEspaco::origem($espaco, $this->gb(9.8), $this->gb(10), new \DateTimeImmutable('2026-12-03 10:00:01'), 24));
        self::assertFalse($espaco->liberarOpcoes(OrigemDaLiberacao::Auto, new \DateTimeImmutable('2026-12-03 10:00:01')), 'a Auto não grava com registro anterior');
    }

    #[TestDox('Fechada (compra concluída): nunca libera, nem com 97% ou 100% de uso; visiveisAte é nulo; o Master reabre')]
    public function testFechadaNaoVoltaCom97(): void
    {
        $espaco = new EspacoDoEscritorio($this->escritorioDeTeste(), $this->planosDeTeste()->free());
        $espaco->recolherOpcoes(new \DateTimeImmutable('2026-12-02 10:00:00'));
        $agora = new \DateTimeImmutable('2026-12-02 10:30:00');

        self::assertSame(OrigemDaLiberacao::Fechada, $espaco->getOpcoesLiberadasPor());
        self::assertNull(LiberacaoDasOpcoesDeEspaco::origem($espaco, $this->gb(9.8), $this->gb(10), $agora, 24));
        self::assertNull(LiberacaoDasOpcoesDeEspaco::origem($espaco, $this->gb(30), $this->gb(10), $agora, 24));
        self::assertNull(LiberacaoDasOpcoesDeEspaco::visiveisAte($espaco, 24));
        self::assertFalse($espaco->liberarOpcoes(OrigemDaLiberacao::Auto, $agora));
        self::assertTrue($espaco->liberarOpcoes(OrigemDaLiberacao::Master, $agora));
        self::assertSame(OrigemDaLiberacao::Master, LiberacaoDasOpcoesDeEspaco::origem($espaco, $this->gb(1), $this->gb(10), $agora, 24));
    }

    #[TestDox('liberarOpcoes(Fechada) lança LogicException: para fechar, recolherOpcoes()')]
    public function testLiberarComFechadaLanca(): void
    {
        $espaco = new EspacoDoEscritorio($this->escritorioDeTeste(), $this->planosDeTeste()->free());

        $this->expectException(\LogicException::class);
        $espaco->liberarOpcoes(OrigemDaLiberacao::Fechada, new \DateTimeImmutable());
    }

    #[TestDox('A liberação do Master é permanente, com qualquer uso, e prevalece sobre a automática')]
    public function testMasterPermanente(): void
    {
        $espaco = new EspacoDoEscritorio($this->escritorioDeTeste(), $this->planosDeTeste()->free());
        $espaco->liberarOpcoes(OrigemDaLiberacao::Master, new \DateTimeImmutable());

        self::assertSame(OrigemDaLiberacao::Master, $this->situacaoDeTeste($this->gb(1), $espaco)->doEscritorio(7)->liberadaPor);
        self::assertSame(OrigemDaLiberacao::Master, $this->situacaoDeTeste($this->gb(10), $espaco)->doEscritorio(7)->liberadaPor);
        self::assertFalse($espaco->liberarOpcoes(OrigemDaLiberacao::Auto, new \DateTimeImmutable()), 'a automática não rebaixa a do Master');
        self::assertSame(OrigemDaLiberacao::Master, $espaco->getOpcoesLiberadasPor());
    }

    #[TestDox('Master sobrescreve a marca automática; a automática repetida não grava de novo')]
    public function testGravacaoDaMarca(): void
    {
        $espaco = new EspacoDoEscritorio($this->escritorioDeTeste(), $this->planosDeTeste()->free());

        self::assertTrue($espaco->liberarOpcoes(OrigemDaLiberacao::Auto, new \DateTimeImmutable()));
        self::assertFalse($espaco->liberarOpcoes(OrigemDaLiberacao::Auto, new \DateTimeImmutable()));
        self::assertTrue($espaco->liberarOpcoes(OrigemDaLiberacao::Master, new \DateTimeImmutable()));
        self::assertSame(OrigemDaLiberacao::Master, $espaco->getOpcoesLiberadasPor());
    }

    #[TestDox('Trava D2: escritório Free sem liberação é recusado, com mensagem simples')]
    public function testTravaRecusaSemLiberacao(): void
    {
        $trava = new LiberacaoDasOpcoesDeEspaco($this->situacaoDeTeste($this->gb(2)), $this->planosDeTeste());

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage(LiberacaoDasOpcoesDeEspaco::NAO_LIBERADAS);
        $trava->exigirParaComprar($this->quemDeTeste(primario: true));
    }

    #[TestDox('Trava D2: passa com liberação do Master, com 97% de uso, para o Master e para quem já paga plano')]
    public function testTravaPassa(): void
    {
        $liberado = new EspacoDoEscritorio($this->escritorioDeTeste(), $this->planosDeTeste()->free());
        $liberado->liberarOpcoes(OrigemDaLiberacao::Master, new \DateTimeImmutable());
        $pago = new EspacoDoEscritorio($this->escritorioDeTeste(), $this->planosDeTeste()->findOneBy(['codigo' => 'essencial']));

        $casos = [
            'liberado pelo Master' => [$this->situacaoDeTeste($this->gb(1), $liberado), false],
            'uso a partir de 97%' => [$this->situacaoDeTeste($this->gb(9.8)), false],
            'Master' => [$this->situacaoDeTeste($this->gb(1)), true],
            'plano pago ativo' => [$this->situacaoDeTeste($this->gb(1), $pago), false],
        ];
        foreach ($casos as $nome => [$situacao, $master]) {
            (new LiberacaoDasOpcoesDeEspaco($situacao, $this->planosDeTeste()))->exigirParaComprar($this->quemDeTeste(primario: !$master, master: $master));
            self::assertTrue(true, $nome);
        }
    }
}
