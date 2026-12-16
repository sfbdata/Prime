<?php

declare(strict_types=1);

namespace App\Tests\Voto\Unit;

use App\Entity\Audit\AuditLog;
use App\Entity\Tenant\Tenant;
use App\Voto\Entity\Assembleia;
use App\Voto\Enum\EstadoDaAssembleia;
use App\Voto\Enum\PesoDoVoto;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Message\EnviarLinkDaUnidade;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\HistoricoDoEnvioDeLinks;
use App\Voto\Service\SituacaoDoEnvioPorUnidade;
use App\Voto\UseCase\EnfileirarEnvioDosLinksUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

#[CoversClass(EnfileirarEnvioDosLinksUseCase::class)]
#[Group('voto')]
final class EnfileirarEnvioDosLinksUseCaseTest extends TestCase
{
    private Tenant $tenant;
    private Assembleia $assembleia;

    protected function setUp(): void
    {
        $this->tenant = new Tenant();
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($this->tenant, 5);
        $this->assembleia = new Assembleia($this->tenant, 'AGO', PesoDoVoto::Unidade, 'Mesa');
        (new \ReflectionProperty(Assembleia::class, 'id'))->setValue($this->assembleia, 9);
    }

    #[TestDox('Publicada: grava o pedido (total) antes e despacha uma mensagem por unidade, só com ids')]
    public function testEnfileiraUmaPorUnidade(): void
    {
        $this->publicar();
        $ordem = [];
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('persist')->willReturnCallback(static function (object $log) use (&$ordem): void {
            self::assertInstanceOf(AuditLog::class, $log);
            self::assertSame('voto_envlk', $log->getAction());
            self::assertSame(['evento' => HistoricoDoEnvioDeLinks::EVENTO, 'assembleia_id' => 9, 'modo' => 'todos', 'resultado' => 'solicitado', 'total' => 3, 'unidades' => [11, 12, 13]], $log->getChanges());
            $ordem[] = 'pedido';
        });
        $em->expects(self::once())->method('flush')->willReturnCallback(static function () use (&$ordem): void {
            $ordem[] = 'flush';
        });
        $despachadas = [];
        $atrasos = [];
        $barramento = $this->createMock(MessageBusInterface::class);
        $barramento->method('dispatch')->willReturnCallback(static function (object $m, array $selos = []) use (&$despachadas, &$ordem, &$atrasos): Envelope {
            $despachadas[] = $m;
            $atrasos[] = array_map(static fn (object $s): int => $s->getDelay(), $selos);
            $ordem[] = 'fila';

            return new Envelope($m);
        });

        $total = $this->caso($em, $barramento, [11, 12, 13])->executar($this->tenant, 9);

        self::assertSame(3, $total);
        self::assertSame(['pedido', 'flush', 'fila', 'fila', 'fila'], $ordem, 'o pedido é gravado antes de qualquer mensagem');
        self::assertSame([[0], [2000], [4000]], $atrasos, 'cada link espera 2 s a mais que o anterior');
        self::assertEquals([new EnviarLinkDaUnidade(11, 5, 9), new EnviarLinkDaUnidade(12, 5, 9), new EnviarLinkDaUnidade(13, 5, 9)], $despachadas);
    }

    #[TestDox('Dispatch que falha no meio: a rodada fecha com o total que de fato entrou na fila e o erro sobe')]
    public function testDispatchFalhaNoMeio(): void
    {
        $this->publicar();
        $log = null;
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(static function (object $l) use (&$log): void {
            $log = $l;
        });
        $chamadas = 0;
        $barramento = $this->createMock(MessageBusInterface::class);
        $barramento->method('dispatch')->willReturnCallback(static function (object $m) use (&$chamadas): Envelope {
            if (2 === ++$chamadas) {
                throw new \RuntimeException('fila fora');
            }

            return new Envelope($m);
        });

        try {
            $this->caso($em, $barramento, [11, 12, 13])->executar($this->tenant, 9);
            self::fail('o erro do transporte da fila sobe');
        } catch (\RuntimeException) {
            self::assertInstanceOf(AuditLog::class, $log);
            self::assertSame(1, $log->getChanges()['total'], 'só uma unidade entrou na fila');
            self::assertSame([11], $log->getChanges()['unidades']);
        }
    }

    #[TestDox('Sem ninguém pendente: recusa e não despacha nada')]
    public function testSemNinguem(): void
    {
        $this->publicar();
        $barramento = $this->createMock(MessageBusInterface::class);
        $barramento->expects(self::never())->method('dispatch');

        $this->expectException(OperacaoInvalidaNaAssembleiaException::class);
        $this->caso($this->createMock(EntityManagerInterface::class), $barramento, [])->executar($this->tenant, 9);
    }

    #[TestDox('Rascunho recusa; assembleia de outro escritório não é encontrada')]
    public function testRascunhoEOutroEscritorio(): void
    {
        $barramento = $this->createMock(MessageBusInterface::class);
        $barramento->expects(self::never())->method('dispatch');
        $caso = $this->caso($this->createMock(EntityManagerInterface::class), $barramento, [1]);
        try {
            $caso->executar($this->tenant, 9);
            self::fail('rascunho não envia');
        } catch (OperacaoInvalidaNaAssembleiaException) {
            self::assertSame(EstadoDaAssembleia::Rascunho, $this->assembleia->getEstado());
        }

        $this->expectException(AssembleiaNaoEncontradaException::class);
        $this->caso($this->createMock(EntityManagerInterface::class), $barramento, [1], achada: false)->executar($this->tenant, 9);
    }

    private function publicar(): void
    {
        (new \ReflectionProperty(Assembleia::class, 'estado'))->setValue($this->assembleia, EstadoDaAssembleia::Publicada);
    }

    /** @param list<int> $ids */
    private function caso(EntityManagerInterface $em, MessageBusInterface $barramento, array $ids, bool $achada = true): EnfileirarEnvioDosLinksUseCase
    {
        $assembleias = $this->createMock(AssembleiaRepository::class);
        $assembleias->method('buscarDoEscritorio')->willReturn($achada ? $this->assembleia : null);
        $unidades = $this->createMock(UnidadeDaAssembleiaRepository::class);
        $unidades->method('idsParaEnvioDoLink')->willReturn($ids);

        return new EnfileirarEnvioDosLinksUseCase($assembleias, $unidades, $historico = new HistoricoDoEnvioDeLinks($em), $em, $barramento, new SituacaoDoEnvioPorUnidade($historico, new MockClock()));
    }
}
