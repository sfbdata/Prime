<?php

declare(strict_types=1);

namespace App\Tests\Contribua\Unit;

use App\Contribua\Entity\AssinaturaDeEspaco;
use App\Contribua\Entity\Plano;
use App\Contribua\Enum\FormaDePagamentoDoEspaco;
use App\Contribua\Service\PrazoDoPix;
use App\Entity\Tenant\Tenant;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(PrazoDoPix::class)]
#[CoversClass(AssinaturaDeEspaco::class)]
final class PrazoDoPixTest extends TestCase
{
    #[TestDox('O prazo é de 60 minutos contados de criada_em')]
    public function testPrazoDe60Minutos(): void
    {
        $pedido = $this->pedido();

        self::assertSame(60, AssinaturaDeEspaco::MINUTOS_DO_PIX);
        self::assertEquals($pedido->getCriadaEm()->modify('+60 minutes'), $pedido->pixVenceEm());
    }

    #[TestDox('Um segundo antes do limite ainda vale; no limite exato já venceu; depois, venceu e os segundos ficam em zero')]
    public function testLimiteExato(): void
    {
        $pedido = $this->pedido();
        $vence = $pedido->pixVenceEm();

        $antes = new PrazoDoPix(new MockClock($vence->modify('-1 second')));
        self::assertFalse($antes->venceu($pedido));
        self::assertSame(1, $antes->segundosRestantes($pedido));

        $exato = new PrazoDoPix(new MockClock($vence));
        self::assertTrue($exato->venceu($pedido));
        self::assertSame(0, $exato->segundosRestantes($pedido));

        $depois = new PrazoDoPix(new MockClock($vence->modify('+5 minutes')));
        self::assertTrue($depois->venceu($pedido));
        self::assertSame(0, $depois->segundosRestantes($pedido), 'nunca negativo');
    }

    #[TestDox('Recém-criado: faltam 3600 segundos, contados pelo relógio injetado')]
    public function testRecemCriado(): void
    {
        $pedido = $this->pedido();
        $prazo = new PrazoDoPix(new MockClock($pedido->getCriadaEm()));

        self::assertSame(3600, $prazo->segundosRestantes($pedido));
        self::assertFalse($prazo->venceu($pedido));
    }

    #[TestDox('A conciliação filtra pelo instante de 60 minutos atrás: criado nesse instante já venceu')]
    public function testLimiteDaConciliacao(): void
    {
        $agora = new \DateTimeImmutable('2026-12-03 12:00:00');
        $prazo = new PrazoDoPix(new MockClock($agora));

        self::assertEquals(new \DateTimeImmutable('2026-12-03 11:00:00'), $prazo->criadosAteVencer());
    }

    private function pedido(): AssinaturaDeEspaco
    {
        return new AssinaturaDeEspaco(new Tenant(), new Plano('essencial', 'Essencial', 20, 1990, 'Para o escritório que cresce', 2, 8), 'falso', 1990, null, 1, FormaDePagamentoDoEspaco::Pix);
    }
}
