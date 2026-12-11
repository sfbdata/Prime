<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Enum\ViaDoResultado;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** Os estados da ordem do Master ao Med (spec master-med 7.2(b)): entregue, nova tentativa, expirada e o resultado tardio. */
#[CoversClass(MedOrdem::class)]
final class MedOrdemTest extends TestCase
{
    #[TestDox('Expirada aceita o resultado tardio pelo fato ou pela conferência; pela resposta da chamada, não')]
    public function testExpiradaComResultadoTardio(): void
    {
        $t0 = new \DateTimeImmutable('2026-12-11 10:00:00');
        foreach ([ViaDoResultado::Fato, ViaDoResultado::Conferencia] as $via) {
            $ordem = $this->ordem($t0);
            self::assertTrue($ordem->expirar());
            self::assertTrue($ordem->registrarResposta(true, $t0, null, $via), $via->value);
            self::assertSame([EstadoDaOrdem::Confirmada, $via], [$ordem->getEstado(), $ordem->getResultadoVia()]);
            self::assertFalse($ordem->registrarResposta(false, $t0, 'x', $via), 'confirmada continua final');
        }

        $ordem = $this->ordem($t0);
        $ordem->expirar();
        self::assertFalse($ordem->registrarResposta(true, $t0, null, ViaDoResultado::Resposta));
        self::assertSame(EstadoDaOrdem::Expirada, $ordem->getEstado());
        self::assertFalse($ordem->expirar(), 'expirada não expira de novo');
    }

    #[TestDox('Pendente: entregue uma vez; nova tentativa conta e agenda; encerrada não muda')]
    public function testEntregueENovaTentativa(): void
    {
        $t0 = new \DateTimeImmutable('2026-12-11 10:00:00');
        $ordem = $this->ordem($t0);

        self::assertTrue($ordem->agendarNovaTentativa($t0->modify('+60 seconds')));
        self::assertSame([1, '10:01:00'], [$ordem->getTentativas(), $ordem->getProximaTentativaEm()?->format('H:i:s')]);
        self::assertTrue($ordem->marcarEntregue($t0));
        self::assertFalse($ordem->marcarEntregue($t0->modify('+1 minute')));
        self::assertSame([EstadoDaOrdem::Entregue, '10:00:00'], [$ordem->getEstado(), $ordem->getEntregueEm()?->format('H:i:s')]);
        $ordem->registrarResposta(true, $t0, null, ViaDoResultado::Resposta);
        self::assertFalse($ordem->agendarNovaTentativa($t0));
        self::assertSame(1, $ordem->getTentativas());
    }

    private function ordem(\DateTimeImmutable $t0): MedOrdem
    {
        return new MedOrdem('0b7c2e9a-1f3d-4c5e-8a6b-9d0e1f2a3b4c', 'site.liberar', 'Master', $t0, $t0->modify('+1 day'));
    }
}
