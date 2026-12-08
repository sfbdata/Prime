<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Entity\Auth\User;
use App\Entity\Tenant\Sede;
use App\Entity\Tenant\Tenant;
use App\Ponto\DTO\RegistrarRedeDaSedeInput;
use App\Ponto\Entity\RedeDaSede;
use App\Ponto\Repository\RedeDaSedeRepository;
use App\Ponto\Service\ChavesDoHmacDoPonto;
use App\Ponto\Service\EnvioLidoDaBatida;
use App\Ponto\Service\PosicaoNaCerca;
use App\Ponto\Service\RedeDoPedido;
use App\Ponto\UseCase\RegistrarRedeDaSedeUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Spec `ponto-sem-gps-rede-do-escritorio.md` §3.3: a batida aceita pelo GPS dentro da sede anota a rede embaralhada; o
 * pedido sem rede que valha não anota; a falha vai para o log, sem o IP, e nunca sobe (A4).
 */
#[Group('ponto')]
#[CoversClass(RegistrarRedeDaSedeUseCase::class)]
#[CoversClass(RegistrarRedeDaSedeInput::class)]
#[CoversClass(RedeDaSede::class)]
final class RegistrarRedeDaSedeUseCaseTest extends TestCase
{
    private const IP = '200.160.2.3';

    #[TestDox('Anota a pessoa, o escritório, a sede, a rede embaralhada, a chegada e o dia da chegada, e nada vai ao log')]
    public function testAnota(): void
    {
        [$pessoa, $escritorio, $sede] = [new User(), new Tenant(), new Sede()];
        $chegada = new \DateTimeImmutable('2026-12-08 08:01:02');
        $anotada = null;
        $redes = $this->createMock(RedeDaSedeRepository::class);
        $redes->expects(self::once())->method('anotarEmTransacaoPropria')->willReturnCallback(static function (RedeDaSede $rede) use (&$anotada): void {
            $anotada = $rede;
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        (new RegistrarRedeDaSedeUseCase($redes, self::rede(), $logger))->executar(new RegistrarRedeDaSedeInput($pessoa, $escritorio, $sede, self::IP, $chegada));

        self::assertInstanceOf(RedeDaSede::class, $anotada);
        self::assertSame([$pessoa, $escritorio, $sede, $chegada], [$anotada->getUser(), $anotada->getTenant(), $anotada->getSede(), $anotada->getVistaEm()]);
        self::assertSame(self::rede()->embaralhada(self::IP, 0), $anotada->getRede());
        self::assertSame('2026-12-08 00:00:00', $anotada->getDia()->format('Y-m-d H:i:s'));
    }

    #[TestDox('N1/N5: IP privado, IP ausente ou falta do segredo do Ponto não anotam nada, sem erro e sem log')]
    public function testSemRedeNaoAnota(): void
    {
        $redes = $this->createMock(RedeDaSedeRepository::class);
        $redes->expects(self::never())->method('anotarEmTransacaoPropria');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        (new RegistrarRedeDaSedeUseCase($redes, self::rede(), $logger))->executar(self::input('172.18.0.4'));
        (new RegistrarRedeDaSedeUseCase($redes, self::rede(), $logger))->executar(self::input(null));
        (new RegistrarRedeDaSedeUseCase($redes, new RedeDoPedido(new ChavesDoHmacDoPonto(null)), $logger))->executar(self::input(self::IP));
    }

    #[TestDox('A4: a falha na gravação vai para o log com o escritório, a sede e a pessoa, sem o IP, e o UseCase não lança')]
    public function testFalhaVaiParaOLog(): void
    {
        $redes = $this->createStub(RedeDaSedeRepository::class);
        $redes->method('anotarEmTransacaoPropria')->willThrowException(new \RuntimeException('o banco recusou a linha'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            self::stringContains('rede da sede'),
            self::callback(static fn (array $contexto): bool => array_keys($contexto) === ['tenant_id', 'sede_id', 'user_id', 'erro']
                && $contexto['erro'] === 'o banco recusou a linha'
                && !str_contains((string) json_encode($contexto), self::IP)),
        );

        (new RegistrarRedeDaSedeUseCase($redes, self::rede(), $logger))->executar(self::input(self::IP));
    }

    #[TestDox('A4: nem a falha do próprio log sobe')]
    public function testFalhaDoLogNaoSobe(): void
    {
        $redes = $this->createStub(RedeDaSedeRepository::class);
        $redes->method('anotarEmTransacaoPropria')->willThrowException(new \Error('erro do PHP'));
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willThrowException(new \RuntimeException('o log caiu'));

        (new RegistrarRedeDaSedeUseCase($redes, self::rede(), $logger))->executar(self::input(self::IP));

        $this->addToAssertionCount(1);
    }

    #[TestDox('A1: a batida dentro da sede, enviada na hora, vira pedido de anotação com a sede, o IP e a chegada')]
    public function testDaBatidaAceita(): void
    {
        [$pessoa, $escritorio, $sede] = [new User(), new Tenant(), new Sede()];
        $envio = self::envio();

        $input = RegistrarRedeDaSedeInput::daBatidaAceita($pessoa, $escritorio, PosicaoNaCerca::dentro($sede, 20.0, 100, 10.0), false, $envio, self::IP);

        self::assertNotNull($input);
        self::assertSame([$pessoa, $escritorio, $sede, self::IP, $envio->chegada], [$input->pessoa, $input->escritorio, $input->sede, $input->ip, $input->chegada]);
    }

    #[TestDox('A1/A2: sem posição (home office, geolocalização desligada), fora, incerta, só pela margem, trabalho externo e fila sem internet não anotam')]
    public function testOQueNaoAnota(): void
    {
        [$pessoa, $escritorio, $sede] = [new User(), new Tenant(), new Sede()];
        $dentro = PosicaoNaCerca::dentro($sede, 20.0, 100, 10.0);
        $daFila = new EnvioLidoDaBatida(new \DateTimeImmutable('2026-12-08 09:00:00'), new \DateTimeImmutable('2026-12-08 08:00:00'), semInternet: true);

        self::assertNull(RegistrarRedeDaSedeInput::daBatidaAceita($pessoa, $escritorio, null, false, self::envio(), self::IP));
        self::assertNull(RegistrarRedeDaSedeInput::daBatidaAceita($pessoa, $escritorio, PosicaoNaCerca::fora($sede, 900.0, 100, 10.0), false, self::envio(), self::IP));
        self::assertNull(RegistrarRedeDaSedeInput::daBatidaAceita($pessoa, $escritorio, PosicaoNaCerca::incerta($sede, 150.0, 100, 300.0), false, self::envio(), self::IP));
        self::assertNull(RegistrarRedeDaSedeInput::daBatidaAceita($pessoa, $escritorio, PosicaoNaCerca::dentro($sede, 130.0, 100, 60.0, true), false, self::envio(), self::IP));
        self::assertNull(RegistrarRedeDaSedeInput::daBatidaAceita($pessoa, $escritorio, $dentro, true, self::envio(), self::IP));
        self::assertNull(RegistrarRedeDaSedeInput::daBatidaAceita($pessoa, $escritorio, $dentro, false, $daFila, self::IP));
    }

    #[TestDox('A rede da sede é sempre o valor embaralhado: o IP puro não entra na linha')]
    public function testIpPuroNaoEntra(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RedeDaSede(new Tenant(), new Sede(), new User(), self::IP, new \DateTimeImmutable());
    }

    private static function input(?string $ip): RegistrarRedeDaSedeInput
    {
        return new RegistrarRedeDaSedeInput(new User(), new Tenant(), new Sede(), $ip, new \DateTimeImmutable('2026-12-08 08:00:00'));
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
