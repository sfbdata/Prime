<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Integration;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\Command\LimparBatidasRecusadasCommand;
use App\Ponto\Entity\BatidaRecusada;
use App\Ponto\Enum\MotivoDaRecusaDeGps;
use App\Ponto\Repository\BatidaRecusadaRepository;
use App\Ponto\UseCase\LimparBatidasRecusadasUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A limpeza de 12 meses no banco (spec `ponto-recusas-de-gps.md` §10.1): uma instrução só, de todos os escritórios
 * (G5), que apaga só o que passou do corte (G1, G2), devolve a contagem e pode rodar de novo (G4).
 */
#[Group('ponto')]
#[CoversClass(BatidaRecusadaRepository::class)]
#[CoversClass(LimparBatidasRecusadasUseCase::class)]
#[CoversClass(LimparBatidasRecusadasCommand::class)]
final class LimpezaDasBatidasRecusadasTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private BatidaRecusadaRepository $recusas;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->recusas = static::getContainer()->get(BatidaRecusadaRepository::class);
        $this->recusas->apagarAnterioresA(new \DateTimeImmutable('+1 day'));   // o banco de teste começa sem recusas
    }

    #[TestDox('G1/G2/G5: apaga, nos dois escritórios, só o que é anterior a 12 meses; a linha de 12 meses exatos fica')]
    public function testApagaSoOQuePassouDe12Meses(): void
    {
        [$a, $b, $pessoa] = [$this->escritorio(), $this->escritorio(), $this->pessoa()];
        $this->gravar($a, $pessoa, '2025-12-07 08:59:59');   // 1 s antes do corte: sai
        $this->gravar($b, $pessoa, '2025-06-01 10:00:00');   // de outro escritório, bem antiga: sai
        $this->gravar($a, $pessoa, '2025-12-07 09:00:00');   // exatamente 12 meses: fica
        $this->gravar($b, $pessoa, '2026-12-07 08:00:00');   // recente: fica
        $useCase = new LimparBatidasRecusadasUseCase($this->recusas, new MockClock('2026-12-07 09:00:00.500000'), new NullLogger());

        self::assertSame(2, $useCase->executar());
        self::assertSame(['2025-12-07 09:00:00', '2026-12-07 08:00:00'], $this->horasGuardadas());
        self::assertSame(0, $useCase->executar(), 'G4: rodar de novo apaga 0');
    }

    #[TestDox('G4: o comando agendado apaga, diz quantas apagou e, rodado de novo, apaga 0 sem falhar')]
    public function testComando(): void
    {
        $pessoa = $this->pessoa();
        $escritorio = $this->escritorio();
        $this->gravar($escritorio, $pessoa, (new \DateTimeImmutable('-13 months'))->format('Y-m-d H:i:s'));
        $this->gravar($escritorio, $pessoa, (new \DateTimeImmutable('-11 months'))->format('Y-m-d H:i:s'));
        $comando = new CommandTester((new Application(self::$kernel))->find('app:ponto:limpar-recusas'));

        self::assertSame(0, $comando->execute([]));
        self::assertStringContainsString('1 batida(s) recusada(s) por GPS apagada(s).', $comando->getDisplay());
        self::assertSame(0, $comando->execute([]));
        self::assertStringContainsString('0 batida(s) recusada(s) por GPS apagada(s).', $comando->getDisplay());
        self::assertCount(1, $this->horasGuardadas());
    }

    private function gravar(Tenant $escritorio, User $pessoa, string $quando): void
    {
        $this->recusas->gravarEmTransacaoPropria(new BatidaRecusada($escritorio, $pessoa, new \DateTimeImmutable($quando), MotivoDaRecusaDeGps::ForaDoRaio, 10.0));
    }

    /** @return list<string> as horas das linhas que sobraram, em ordem */
    private function horasGuardadas(): array
    {
        /** @var list<string> $horas */
        $horas = $this->em->getConnection()->fetchFirstColumn('SELECT ocorrida_em FROM ponto_batida_recusada ORDER BY ocorrida_em');

        return $horas;
    }

    private function escritorio(): Tenant
    {
        $tenant = new Tenant();
        $tenant->setName('Escritório limpeza ' . uniqid());
        $this->em->persist($tenant);
        $this->em->flush();

        return $tenant;
    }

    private function pessoa(): User
    {
        $pessoa = new User();
        $pessoa->setEmail('limpeza_' . uniqid('', true) . '@test.com');
        $pessoa->setFullName('Pessoa limpeza');
        $pessoa->setRoles(['ROLE_USER']);
        $pessoa->setIsActive(true);
        $pessoa->setPassword('x');
        $this->em->persist($pessoa);
        $this->em->flush();

        return $pessoa;
    }
}
