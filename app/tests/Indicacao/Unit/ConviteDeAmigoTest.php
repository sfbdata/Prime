<?php

declare(strict_types=1);

namespace App\Tests\Indicacao\Unit;

use App\Entity\Auth\User;
use App\Indicacao\DTO\ConviteDeAmigoOutput;
use App\Indicacao\Entity\Indicacao;
use App\Indicacao\Enum\CanalDeIndicacao;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** O convite por e-mail na tela Convidar Amigos (desenho 19 VS 30.11.26): reenviar, cancelar, limpar e a situação. */
#[CoversClass(Indicacao::class)]
#[CoversClass(ConviteDeAmigoOutput::class)]
final class ConviteDeAmigoTest extends TestCase
{
    private function convite(): Indicacao
    {
        return Indicacao::porEmail(new User(), null, 'ana@exemplo.com', null, new \DateTimeImmutable('2026-12-01 10:00'));
    }

    #[TestDox('reenviar conta mais um, renova a validade a partir do reenvio e reabre o cancelado; o 4º é recusado')]
    public function testReenviar(): void
    {
        $c = $this->convite();
        self::assertEquals(new \DateTimeImmutable('2026-12-08 10:00'), $c->expiraEm());
        $c->cancelar(new \DateTimeImmutable('2026-12-02'));

        $c->reenviar(new \DateTimeImmutable('2026-12-05 09:00'));

        self::assertSame(1, $c->getReenvios());
        self::assertNull($c->getCanceladaEm());
        self::assertEquals(new \DateTimeImmutable('2026-12-12 09:00'), $c->expiraEm());
        $c->reenviar(new \DateTimeImmutable('2026-12-06'));
        $c->reenviar(new \DateTimeImmutable('2026-12-07'));
        $this->expectException(\DomainException::class);
        $c->reenviar(new \DateTimeImmutable('2026-12-08'));
    }

    #[TestDox('limpar cancela junto só o que está em aberto; depois de limpo nada mais muda')]
    public function testLimpar(): void
    {
        $aberto = $this->convite();
        $aberto->limpar(new \DateTimeImmutable('2026-12-03'), true);
        self::assertNotNull($aberto->getCanceladaEm());
        self::assertNotNull($aberto->getLimpaEm());

        $concluido = $this->convite();
        $concluido->limpar(new \DateTimeImmutable('2026-12-03'), false);
        self::assertNull($concluido->getCanceladaEm());

        $this->expectException(\DomainException::class);
        $concluido->cancelar(new \DateTimeImmutable('2026-12-04'));
    }

    #[TestDox('só o convite por e-mail muda por aqui')]
    public function testSoPorEmail(): void
    {
        $this->expectException(\DomainException::class);
        Indicacao::porCanal(new User(), null, CanalDeIndicacao::Link, new \DateTimeImmutable())->cancelar(new \DateTimeImmutable());
    }

    #[TestDox('situação: cancelado vence aceito; aceito vence expirado; sem nada disso, Enviado')]
    public function testSituacao(): void
    {
        $agora = new \DateTimeImmutable('2026-12-10');
        $vencido = new \DateTimeImmutable('2026-12-09');
        $valido = new \DateTimeImmutable('2026-12-11');

        self::assertSame(ConviteDeAmigoOutput::CANCELADO, ConviteDeAmigoOutput::situacao(true, true, $valido, $agora));
        self::assertSame(ConviteDeAmigoOutput::ACEITO, ConviteDeAmigoOutput::situacao(false, true, $vencido, $agora));
        self::assertSame(ConviteDeAmigoOutput::EXPIRADO, ConviteDeAmigoOutput::situacao(false, false, $vencido, $agora));
        self::assertSame(ConviteDeAmigoOutput::ENVIADO, ConviteDeAmigoOutput::situacao(false, false, $valido, $agora));
    }
}
