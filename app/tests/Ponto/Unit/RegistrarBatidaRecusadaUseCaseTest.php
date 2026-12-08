<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\DTO\RegistrarBatidaRecusadaInput;
use App\Ponto\Entity\BatidaRecusada;
use App\Ponto\Enum\MotivoDaRecusaDeGps;
use App\Ponto\Repository\BatidaRecusadaRepository;
use App\Ponto\UseCase\RegistrarBatidaRecusadaUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * Spec `ponto-recusas-de-gps.md`: a recusa de GPS vira uma linha com a pessoa, o escritório, a chegada, o motivo e a
 * precisão; a falha na gravação vai para o log e nunca sobe (R3). §10.3: acima do limite por pessoa a linha não entra.
 */
#[Group('ponto')]
#[CoversClass(RegistrarBatidaRecusadaUseCase::class)]
#[CoversClass(RegistrarBatidaRecusadaInput::class)]
final class RegistrarBatidaRecusadaUseCaseTest extends TestCase
{
    #[TestDox('Grava uma linha com a pessoa, o escritório, a chegada, o motivo e a precisão com duas casas, e nada vai ao log')]
    public function testGravaARecusa(): void
    {
        [$pessoa, $escritorio] = [new User(), new Tenant()];
        $chegada = new \DateTimeImmutable('2026-12-07 08:01:02');
        $gravada = null;
        $recusas = $this->createMock(BatidaRecusadaRepository::class);
        $recusas->expects(self::once())->method('gravarEmTransacaoPropria')
            ->willReturnCallback(static function (BatidaRecusada $recusa) use (&$gravada): void {
                $gravada = $recusa;
            });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method('error');

        (new RegistrarBatidaRecusadaUseCase($recusas, $logger, self::limitador()))
            ->executar(RegistrarBatidaRecusadaInput::doPedido($pessoa, $escritorio, $chegada, MotivoDaRecusaDeGps::GpsImpreciso, 60.456));

        self::assertInstanceOf(BatidaRecusada::class, $gravada);
        self::assertSame([$pessoa, $escritorio, $chegada, MotivoDaRecusaDeGps::GpsImpreciso, '60.46'], [
            $gravada->getUser(), $gravada->getTenant(), $gravada->getOcorridaEm(), $gravada->getMotivo(), $gravada->getPrecisaoGps(),
        ]);
    }

    #[TestDox('A precisão que não é número (texto, ausente) chega nula à linha')]
    public function testPrecisaoQueNaoENumero(): void
    {
        $precisoes = [];
        $recusas = $this->createMock(BatidaRecusadaRepository::class);
        $recusas->method('gravarEmTransacaoPropria')->willReturnCallback(static function (BatidaRecusada $recusa) use (&$precisoes): void {
            $precisoes[] = $recusa->getPrecisaoGps();
        });
        $useCase = new RegistrarBatidaRecusadaUseCase($recusas, $this->createStub(LoggerInterface::class), self::limitador());

        foreach (['abc', null, '', [], true, '12.5'] as $enviada) {
            $useCase->executar(RegistrarBatidaRecusadaInput::doPedido(new User(), new Tenant(), new \DateTimeImmutable(), MotivoDaRecusaDeGps::PosicaoInvalida, $enviada));
        }

        self::assertSame([null, null, null, null, null, '12.50'], $precisoes);
    }

    #[TestDox('R3: a falha na gravação vai para o log com o escritório, a pessoa e o motivo, e o UseCase não lança')]
    public function testFalhaVaiParaOLog(): void
    {
        $falha = new \RuntimeException('banco fora');
        $recusas = $this->createStub(BatidaRecusadaRepository::class);
        $recusas->method('gravarEmTransacaoPropria')->willThrowException($falha);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            self::stringContains('não foi gravada'),
            self::callback(static fn (array $contexto): bool => $contexto['motivo'] === 'fora_do_raio' && $contexto['exception'] === $falha
                && array_key_exists('escritorio', $contexto) && array_key_exists('pessoa', $contexto)),
        );

        (new RegistrarBatidaRecusadaUseCase($recusas, $logger, self::limitador()))
            ->executar(RegistrarBatidaRecusadaInput::doPedido(new User(), new Tenant(), new \DateTimeImmutable(), MotivoDaRecusaDeGps::ForaDoRaio, 10));
    }

    #[TestDox('R3: até um erro do PHP na gravação fica no log, sem subir')]
    public function testErroDoPhpTambemFicaNoLog(): void
    {
        $recusas = $this->createStub(BatidaRecusadaRepository::class);
        $recusas->method('gravarEmTransacaoPropria')->willThrowException(new \TypeError('tipo errado'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        (new RegistrarBatidaRecusadaUseCase($recusas, $logger, self::limitador()))
            ->executar(RegistrarBatidaRecusadaInput::doPedido(new User(), new Tenant(), new \DateTimeImmutable(), MotivoDaRecusaDeGps::SemPosicao, null));
    }

    #[TestDox('§10.3 F2/F3: a mesma pessoa grava 30 linhas; a 31ª não grava, sem erro e sem log; outra pessoa segue gravando')]
    public function testAcimaDoLimiteNaoGrava(): void
    {
        [$ana, $bia, $escritorio] = [self::pessoaComId(1), self::pessoaComId(2), new Tenant()];
        $gravadas = [];
        $recusas = $this->createMock(BatidaRecusadaRepository::class);
        $recusas->method('gravarEmTransacaoPropria')->willReturnCallback(static function (BatidaRecusada $recusa) use (&$gravadas): void {
            $gravadas[] = $recusa->getUser();
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::never())->method(self::anything());
        $useCase = new RegistrarBatidaRecusadaUseCase($recusas, $logger, self::limitador());

        for ($i = 0; $i < 31; ++$i) {
            $useCase->executar(RegistrarBatidaRecusadaInput::doPedido($ana, $escritorio, new \DateTimeImmutable(), MotivoDaRecusaDeGps::ForaDoRaio, 10));
        }
        $useCase->executar(RegistrarBatidaRecusadaInput::doPedido($bia, $escritorio, new \DateTimeImmutable(), MotivoDaRecusaDeGps::ForaDoRaio, 10));

        self::assertCount(31, $gravadas);
        self::assertSame(30, \count(array_filter($gravadas, static fn (User $u): bool => $u === $ana)));
        self::assertSame($bia, $gravadas[30]);
    }

    #[TestDox('§10.3 F5: o limitador falha (cache fora): não grava, a falha vai para o log e o UseCase não lança')]
    public function testFalhaDoLimitadorNaoGrava(): void
    {
        $recusas = $this->createMock(BatidaRecusadaRepository::class);
        $recusas->expects(self::never())->method('gravarEmTransacaoPropria');
        $limitador = $this->createStub(RateLimiterFactoryInterface::class);
        $limitador->method('create')->willThrowException(new \RuntimeException('cache fora'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('não foi gravada'));

        (new RegistrarBatidaRecusadaUseCase($recusas, $logger, $limitador))
            ->executar(RegistrarBatidaRecusadaInput::doPedido(self::pessoaComId(1), new Tenant(), new \DateTimeImmutable(), MotivoDaRecusaDeGps::SemSede, 10));
    }

    /** O limitador como está em config/packages/ponto_recusas.yaml, em memória. */
    private static function limitador(): RateLimiterFactory
    {
        return new RateLimiterFactory(
            ['id' => 'ponto_batida_recusada', 'policy' => 'sliding_window', 'limit' => 30, 'interval' => '10 minutes'],
            new InMemoryStorage(),
        );
    }

    private static function pessoaComId(int $id): User
    {
        $pessoa = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($pessoa, $id);

        return $pessoa;
    }
}
