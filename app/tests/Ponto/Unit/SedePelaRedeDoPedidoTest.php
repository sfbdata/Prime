<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Entity\Tenant\Sede;
use App\Entity\Tenant\Tenant;
use App\Ponto\Repository\RedeDaSedeRepository;
use App\Ponto\Service\ChavesDoHmacDoPonto;
use App\Ponto\Service\EnvioLidoDaBatida;
use App\Ponto\Service\RedeDoPedido;
use App\Ponto\Service\SedePelaRedeDoPedido;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Spec `ponto-sem-gps-rede-do-escritorio.md` §4.2: a sede pela rede do pedido. Consulta a rede embaralhada no dia da
 * chegada; a fila sem internet nunca entra (R2); sem rede que valha não consulta; a falha é "rede não conhecida", vai
 * para o log sem o IP e nunca sobe (R5).
 */
#[Group('ponto')]
#[CoversClass(SedePelaRedeDoPedido::class)]
final class SedePelaRedeDoPedidoTest extends TestCase
{
    private const IP = '200.160.2.3';

    #[TestDox('R3: consulta a rede embaralhada do pedido, no escritório e no dia da chegada, e devolve a sede da rede conhecida')]
    public function testDevolveASedeDaRedeConhecida(): void
    {
        [$escritorio, $sede, $envio] = [new Tenant(), new Sede(), self::envio()];
        $redes = $this->createMock(RedeDaSedeRepository::class);
        $redes->expects(self::once())->method('sedeDaRedeConhecida')
            ->with($escritorio, self::rede()->embaralhada(self::IP, 0), $envio->chegada)
            ->willReturn($sede);

        self::assertSame($sede, $this->servico($redes)->sede($escritorio, self::IP, $envio));
    }

    #[TestDox('R3/R4: a rede que não é conhecida devolve nulo')]
    public function testRedeNaoConhecida(): void
    {
        $redes = $this->createStub(RedeDaSedeRepository::class);
        $redes->method('sedeDaRedeConhecida')->willReturn(null);

        self::assertNull($this->servico($redes)->sede(new Tenant(), self::IP, self::envio()));
    }

    #[TestDox('R2: a batida da fila sem internet nunca entra pela rede: nem consulta')]
    public function testFilaSemInternetNaoConsulta(): void
    {
        $redes = $this->createMock(RedeDaSedeRepository::class);
        $redes->expects(self::never())->method('sedeDaRedeConhecida');
        $daFila = new EnvioLidoDaBatida(new \DateTimeImmutable('2026-12-08 09:00:00'), new \DateTimeImmutable('2026-12-08 08:00:00'), semInternet: true);

        self::assertNull($this->servico($redes)->sede(new Tenant(), self::IP, $daFila));
    }

    #[TestDox('R5: IP privado, IP ausente e falta do segredo do Ponto não consultam e devolvem nulo, sem log')]
    public function testSemRedeNaoConsulta(): void
    {
        $redes = $this->createMock(RedeDaSedeRepository::class);
        $redes->expects(self::never())->method('sedeDaRedeConhecida');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        self::assertNull((new SedePelaRedeDoPedido($redes, self::rede(), $logger))->sede(new Tenant(), '192.168.0.10', self::envio()));
        self::assertNull((new SedePelaRedeDoPedido($redes, self::rede(), $logger))->sede(new Tenant(), null, self::envio()));
        self::assertNull((new SedePelaRedeDoPedido($redes, new RedeDoPedido(new ChavesDoHmacDoPonto(null)), $logger))->sede(new Tenant(), self::IP, self::envio()));
    }

    #[TestDox('R5: a falha na consulta devolve nulo, vai para o log com o escritório e sem o IP, e não lança')]
    public function testFalhaVaiParaOLog(): void
    {
        $redes = $this->createStub(RedeDaSedeRepository::class);
        $redes->method('sedeDaRedeConhecida')->willThrowException(new \RuntimeException('o banco caiu'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            self::stringContains('rede do escritório'),
            self::callback(static fn (array $contexto): bool => array_keys($contexto) === ['tenant_id', 'erro']
                && $contexto['erro'] === 'o banco caiu'
                && !str_contains((string) json_encode($contexto), self::IP)),
        );

        self::assertNull((new SedePelaRedeDoPedido($redes, self::rede(), $logger))->sede(new Tenant(), self::IP, self::envio()));
    }

    #[TestDox('R5: nem a falha do próprio log sobe')]
    public function testFalhaDoLogNaoSobe(): void
    {
        $redes = $this->createStub(RedeDaSedeRepository::class);
        $redes->method('sedeDaRedeConhecida')->willThrowException(new \Error('erro do PHP'));
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willThrowException(new \RuntimeException('o log caiu'));

        self::assertNull((new SedePelaRedeDoPedido($redes, self::rede(), $logger))->sede(new Tenant(), self::IP, self::envio()));
    }

    private function servico(RedeDaSedeRepository $redes): SedePelaRedeDoPedido
    {
        return new SedePelaRedeDoPedido($redes, self::rede(), $this->createStub(LoggerInterface::class));
    }

    private static function envio(): EnvioLidoDaBatida
    {
        $agora = new \DateTimeImmutable('2026-12-08 08:00:00');

        return new EnvioLidoDaBatida($agora, $agora);
    }

    private static function rede(): RedeDoPedido
    {
        return new RedeDoPedido(new ChavesDoHmacDoPonto('segredo-de-teste'));
    }
}
