<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Entity\MedPatrocinio;
use App\MasterMed\Enum\SeloDoPatrocinio;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** P8b: selo, mês de receita (limites exatos) e janela do alerta A5 do patrocínio, tudo por data (sem relógio real). */
#[CoversClass(MedPatrocinio::class)]
final class MedPatrocinioTest extends TestCase
{
    private function patrocinio(string $inicio, ?string $fim, bool $noAr = false): MedPatrocinio
    {
        $p = new MedPatrocinio('Lab Teste', 'Laboratório', 'Banner', new \DateTimeImmutable($inicio), $fim === null ? null : new \DateTimeImmutable($fim), null, 150000, new \DateTimeImmutable('2026-12-01'), null, 'Master', new \DateTimeImmutable('2026-12-01'));
        if ($noAr) {
            $p->ligarAOrdem($this->ordem(1), new \DateTimeImmutable('2026-12-01'));
            $p->confirmarNoAr($this->ordem(1), true, new \DateTimeImmutable('2026-12-01'));
        }

        return $p;
    }

    private function ordem(int $id): MedOrdem
    {
        $ordem = (new \ReflectionClass(MedOrdem::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(MedOrdem::class, 'id'))->setValue($ordem, $id);

        return $ordem;
    }

    /** @return iterable<string, array{string, ?string, bool, string, SeloDoPatrocinio}> */
    public static function selos(): iterable
    {
        yield 'fim ontem: encerrado, mesmo no ar' => ['2026-11-01', '2026-12-13', true, '2026-12-14', SeloDoPatrocinio::Encerrado];
        yield 'fim hoje: ainda no ar' => ['2026-11-01', '2026-12-14', true, '2026-12-14', SeloDoPatrocinio::NoAr];
        yield 'no ar sem fim' => ['2026-11-01', null, true, '2026-12-14', SeloDoPatrocinio::NoAr];
        yield 'no ar mas começa amanhã: programado' => ['2026-12-15', null, true, '2026-12-14', SeloDoPatrocinio::Programado];
        yield 'desligado: programado' => ['2026-11-01', null, false, '2026-12-14', SeloDoPatrocinio::Programado];
    }

    #[DataProvider('selos')]
    #[TestDox('selo: encerrado se o fim passou, no ar se ligado e já começou, senão programado')]
    public function testSelo(string $inicio, ?string $fim, bool $noAr, string $hoje, SeloDoPatrocinio $esperado): void
    {
        self::assertSame($esperado, $this->patrocinio($inicio, $fim, $noAr)->seloEm(new \DateTimeImmutable($hoje)));
    }

    /** @return iterable<string, array{string, ?string, bool}> */
    public static function meses(): iterable
    {
        yield 'começa 00:00 do dia 1 do mês' => ['2026-12-01', null, true];
        yield 'começa na véspera e segue' => ['2026-11-30', null, true];
        yield 'termina no dia 1 do mês' => ['2026-10-01', '2026-12-01', true];
        yield 'terminou na véspera do dia 1' => ['2026-10-01', '2026-11-30', false];
        yield 'começa no último dia do mês' => ['2026-12-31', null, true];
        yield 'começa no mês seguinte' => ['2027-01-01', null, false];
    }

    #[DataProvider('meses')]
    #[TestDox('o período toca o mês de dezembro nos limites exatos (virada de mês)')]
    public function testTocaOMes(string $inicio, ?string $fim, bool $esperado): void
    {
        self::assertSame($esperado, $this->patrocinio($inicio, $fim)->tocaOMes(new \DateTimeImmutable('2026-12-14 15:30:00')));
        self::assertSame($esperado, $this->patrocinio($inicio, $fim)->tocaOMes(new \DateTimeImmutable('2026-12-01 00:00:00')));
        self::assertSame($esperado, $this->patrocinio($inicio, $fim)->tocaOMes(new \DateTimeImmutable('2026-12-31 23:59:59')));
    }

    /** @return iterable<string, array{?string, bool, bool}> */
    public static function alertas(): iterable
    {
        yield 'fim hoje' => ['2026-12-14', true, true];
        yield 'fim em +15' => ['2026-12-29', true, true];
        yield 'fim em +16' => ['2026-12-30', true, false];
        yield 'fim ontem' => ['2026-12-13', true, false];
        yield 'sem fim' => [null, true, false];
        yield 'fim hoje mas desligado' => ['2026-12-14', false, false];
    }

    #[DataProvider('alertas')]
    #[TestDox('A5: no ar com fim de hoje até hoje+15 (inclusive); sem fim, ontem ou +16 não alertam')]
    public function testAlertaA5(?string $fim, bool $noAr, bool $esperado): void
    {
        self::assertSame($esperado, $this->patrocinio('2026-11-01', $fim, $noAr)->encerraEmAte(new \DateTimeImmutable('2026-12-14 23:59:59'), 15));
    }

    #[TestDox('confirmar só vale para a última ordem; resposta atrasada de ordem antiga não muda o estado')]
    public function testSoAUltimaOrdemValeParaOEstado(): void
    {
        $p = $this->patrocinio('2026-11-01', null, true);
        $p->ligarAOrdem($this->ordem(2), new \DateTimeImmutable('2026-12-02'));

        self::assertFalse($p->confirmarNoAr($this->ordem(1), false, new \DateTimeImmutable('2026-12-03')), 'ordem antiga ignorada');
        self::assertTrue($p->isNoAr());
        self::assertTrue($p->confirmarNoAr($this->ordem(2), false, new \DateTimeImmutable('2026-12-03')));
        self::assertFalse($p->isNoAr());
    }
}
