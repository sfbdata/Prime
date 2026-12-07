<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Entity\Auth\User;
use App\Entity\Tenant\Sede;
use App\Entity\Tenant\Tenant;
use App\Ponto\Entity\BatidaRecusada;
use App\Ponto\Enum\MotivoDaRecusaDeGps;
use App\Ponto\Service\PosicaoNaCerca;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Spec `ponto-recusas-de-gps.md` §2 e R9: o motivo é obrigatório; a precisão é opcional e só entra quando é um número
 * finito maior que zero que cabe na coluna, com duas casas.
 */
#[Group('ponto')]
#[CoversClass(BatidaRecusada::class)]
#[CoversClass(MotivoDaRecusaDeGps::class)]
final class BatidaRecusadaTest extends TestCase
{
    #[TestDox('A linha guarda a pessoa, o escritório, a hora e o motivo; a precisão pode faltar')]
    public function testMotivoObrigatorioPrecisaoOpcional(): void
    {
        [$pessoa, $escritorio, $quando] = [new User(), new Tenant(), new \DateTimeImmutable('2026-12-07 08:00:00')];

        $recusa = new BatidaRecusada($escritorio, $pessoa, $quando, MotivoDaRecusaDeGps::SemPosicao, null);

        self::assertSame([$escritorio, $pessoa, $quando, MotivoDaRecusaDeGps::SemPosicao, null, null], [
            $recusa->getTenant(), $recusa->getUser(), $recusa->getOcorridaEm(), $recusa->getMotivo(), $recusa->getPrecisaoGps(), $recusa->getId(),
        ]);
    }

    /** @return iterable<string, array{?float, ?string}> */
    public static function precisoes(): iterable
    {
        yield 'número inteiro' => [10.0, '10.00'];
        yield 'arredonda para duas casas' => [7.126, '7.13'];
        yield 'meia casa' => [12.5, '12.50'];
        yield 'o maior que cabe' => [BatidaRecusada::PRECISAO_MAXIMA, '99999999.99'];
        yield 'ausente' => [null, null];
        yield 'zero' => [0.0, null];
        yield 'arredonda para zero' => [0.004, null];
        yield 'a menor que sobra depois de arredondar' => [0.005, '0.01'];
        yield 'negativa' => [-3.0, null];
        yield 'infinita' => [\INF, null];
        yield 'NaN' => [\NAN, null];
        yield 'grande demais para a coluna' => [1.0e9, null];
    }

    #[DataProvider('precisoes')]
    #[TestDox('R9: a precisão $enviada vira $gravada')]
    public function testPrecisao(?float $enviada, ?string $gravada): void
    {
        $recusa = new BatidaRecusada(new Tenant(), new User(), new \DateTimeImmutable(), MotivoDaRecusaDeGps::PosicaoInvalida, $enviada);

        self::assertSame($gravada, $recusa->getPrecisaoGps());
    }

    #[TestDox('Os cinco motivos têm o valor da spec (o quinto, sem sede, é da §10.2)')]
    public function testValoresDosMotivos(): void
    {
        self::assertSame(
            ['fora_do_raio', 'gps_impreciso', 'sem_posicao', 'posicao_invalida', 'sem_sede'],
            array_map(static fn (MotivoDaRecusaDeGps $m): string => $m->value, MotivoDaRecusaDeGps::cases()),
        );
    }

    #[TestDox('A recusa da cerca: INCERTA é GPS impreciso; FORA é fora do raio')]
    public function testMotivoDaCerca(): void
    {
        self::assertSame(MotivoDaRecusaDeGps::GpsImpreciso, MotivoDaRecusaDeGps::daSituacaoDaCerca(PosicaoNaCerca::INCERTA));
        self::assertSame(MotivoDaRecusaDeGps::ForaDoRaio, MotivoDaRecusaDeGps::daSituacaoDaCerca(PosicaoNaCerca::FORA));
    }

    /** @return iterable<string, array{PosicaoNaCerca, MotivoDaRecusaDeGps}> */
    public static function posicoesRecusadas(): iterable
    {
        yield 'FORA sem nenhuma sede válida' => [PosicaoNaCerca::fora(null, null, null, 10.0), MotivoDaRecusaDeGps::SemSede];
        yield 'FORA com sede longe' => [PosicaoNaCerca::fora(new Sede(), 1112.0, 100, 10.0), MotivoDaRecusaDeGps::ForaDoRaio];
        yield 'INCERTA' => [PosicaoNaCerca::incerta(new Sede(), 133.0, 100, 300.0), MotivoDaRecusaDeGps::GpsImpreciso];
    }

    #[DataProvider('posicoesRecusadas')]
    #[TestDox('§10.2 S1: a recusa pela posição inteira, $_dataName')]
    public function testMotivoDaPosicao(PosicaoNaCerca $posicao, MotivoDaRecusaDeGps $motivo): void
    {
        self::assertSame($motivo, MotivoDaRecusaDeGps::daPosicaoNaCerca($posicao));
    }
}
