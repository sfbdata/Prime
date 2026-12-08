<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Integration;

use App\Entity\Auth\User;
use App\Entity\Tenant\Sede;
use App\Entity\Tenant\Tenant;
use App\Ponto\Command\LimparRedesDaSedeCommand;
use App\Ponto\Entity\RedeDaSede;
use App\Ponto\Repository\RedeDaSedeRepository;
use App\Ponto\UseCase\LimparRedesDaSedeUseCase;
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
 * As redes vistas nas sedes no banco (spec `ponto-sem-gps-rede-do-escritorio.md` §3.2 a §3.4): uma linha por sede,
 * rede, pessoa e dia; a limpeza de 14 dias, de todos os escritórios; as linhas saem com a sede.
 */
#[Group('ponto')]
#[CoversClass(RedeDaSedeRepository::class)]
#[CoversClass(LimparRedesDaSedeUseCase::class)]
#[CoversClass(LimparRedesDaSedeCommand::class)]
final class RedesDaSedeNoBancoTest extends KernelTestCase
{
    private const REDE_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const REDE_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private EntityManagerInterface $em;
    private RedeDaSedeRepository $redes;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->redes = static::getContainer()->get(RedeDaSedeRepository::class);
        $this->redes->apagarAnterioresA(new \DateTimeImmutable('+2 days'));   // o banco de teste começa sem redes
    }

    #[TestDox('A3: a mesma pessoa, sede e rede no mesmo dia é uma linha só, com a última hora; outro dia, outra pessoa, outra rede ou outra sede é outra linha')]
    public function testUmaLinhaPorSedeRedePessoaEDia(): void
    {
        $escritorio = $this->escritorio();
        [$sede, $outraSede] = [$this->sede($escritorio), $this->sede($escritorio)];
        [$ana, $bia] = [$this->pessoa(), $this->pessoa()];

        $this->anotar($sede, $ana, self::REDE_A, '2026-12-08 08:00:00');
        $this->anotar($sede, $ana, self::REDE_A, '2026-12-08 18:05:00');
        self::assertSame([['2026-12-08', '2026-12-08 18:05:00']], $this->linhas());

        $this->anotar($sede, $ana, self::REDE_A, '2026-12-09 08:00:00');
        $this->anotar($sede, $bia, self::REDE_A, '2026-12-08 08:10:00');
        $this->anotar($sede, $ana, self::REDE_B, '2026-12-08 08:20:00');
        $this->anotar($outraSede, $ana, self::REDE_A, '2026-12-08 08:30:00');

        self::assertCount(5, $this->linhas());
    }

    #[TestDox('Cada escritório tem as próprias linhas: a mesma rede vista em dois escritórios fica uma em cada um')]
    public function testCadaEscritorioComAsSuasLinhas(): void
    {
        [$a, $b, $pessoa] = [$this->escritorio(), $this->escritorio(), $this->pessoa()];
        $this->anotar($this->sede($a), $pessoa, self::REDE_A, '2026-12-08 08:00:00');
        $this->anotar($this->sede($b), $pessoa, self::REDE_A, '2026-12-08 08:00:00');

        $porEscritorio = $this->em->getConnection()->fetchAllKeyValue('SELECT tenant_id, COUNT(*) FROM ponto_rede_da_sede GROUP BY tenant_id');

        self::assertEquals([$a->getId() => 1, $b->getId() => 1], $porEscritorio);
    }

    #[TestDox('A4: o banco recusa a linha (sede que não existe), a falha sobe só daqui e a conexão segue boa para a próxima gravação')]
    public function testLinhaRecusadaNaoEstragaAConexao(): void
    {
        $escritorio = $this->escritorio();
        [$sede, $pessoa] = [$this->sede($escritorio), $this->pessoa()];
        $semSede = new Sede();
        $semSede->setTenant($escritorio);   // nunca gravada: sem id, o banco recusa a linha

        try {
            $this->redes->anotarEmTransacaoPropria(new RedeDaSede($escritorio, $semSede, $pessoa, self::REDE_A, new \DateTimeImmutable('2026-12-08 08:00:00')));
            self::fail('O banco devia recusar a linha sem sede.');
        } catch (\Doctrine\DBAL\Exception $falha) {
            self::assertStringNotContainsString('200.160', $falha->getMessage());
        }

        self::assertTrue($this->em->isOpen(), 'o EntityManager continua aberto');
        $this->anotar($sede, $pessoa, self::REDE_A, '2026-12-08 08:05:00');
        $this->em->flush();
        self::assertCount(1, $this->linhas());
    }

    #[TestDox('L1/L2/L3: apaga, nos dois escritórios, só o que é de mais de 14 dias; a linha de 14 dias exatos fica; rodar de novo apaga 0')]
    public function testLimpeza(): void
    {
        [$a, $b, $pessoa] = [$this->escritorio(), $this->escritorio(), $this->pessoa()];
        [$sedeA, $sedeB] = [$this->sede($a), $this->sede($b)];
        $this->anotar($sedeA, $pessoa, self::REDE_A, '2026-11-23 23:59:59');   // 15 dias: sai
        $this->anotar($sedeB, $pessoa, self::REDE_A, '2026-10-01 10:00:00');   // de outro escritório, antiga: sai
        $this->anotar($sedeA, $pessoa, self::REDE_A, '2026-11-24 00:00:00');   // 14 dias exatos: fica
        $this->anotar($sedeB, $pessoa, self::REDE_A, '2026-12-08 08:00:00');   // de hoje: fica
        $useCase = new LimparRedesDaSedeUseCase($this->redes, new MockClock('2026-12-08 01:40:00'), new NullLogger());

        self::assertSame(2, $useCase->executar());
        self::assertSame(['2026-11-24', '2026-12-08'], array_column($this->linhas(), 0));
        self::assertSame(0, $useCase->executar());
    }

    #[TestDox('O comando agendado apaga, diz quantas apagou e, rodado de novo, apaga 0 sem falhar')]
    public function testComando(): void
    {
        $escritorio = $this->escritorio();
        [$sede, $pessoa] = [$this->sede($escritorio), $this->pessoa()];
        $this->anotar($sede, $pessoa, self::REDE_A, (new \DateTimeImmutable('-20 days'))->format('Y-m-d H:i:s'));
        $this->anotar($sede, $pessoa, self::REDE_A, (new \DateTimeImmutable('-3 days'))->format('Y-m-d H:i:s'));
        $comando = new CommandTester((new Application(self::$kernel))->find('app:ponto:limpar-redes'));

        self::assertSame(0, $comando->execute([]));
        self::assertStringContainsString('1 observação(ões) de rede de sede apagada(s).', $comando->getDisplay());
        self::assertSame(0, $comando->execute([]));
        self::assertStringContainsString('0 observação(ões) de rede de sede apagada(s).', $comando->getDisplay());
        self::assertCount(1, $this->linhas());
    }

    #[TestDox('L4: as linhas saem com a sede (cascata)')]
    public function testSaiComASede(): void
    {
        $escritorio = $this->escritorio();
        [$sede, $outraSede, $pessoa] = [$this->sede($escritorio), $this->sede($escritorio), $this->pessoa()];
        $this->anotar($sede, $pessoa, self::REDE_A, '2026-12-08 08:00:00');
        $this->anotar($outraSede, $pessoa, self::REDE_A, '2026-12-08 08:00:00');

        $this->em->getConnection()->executeStatement('DELETE FROM sede WHERE id = ?', [$sede->getId()]);

        self::assertCount(1, $this->linhas());
    }

    private function anotar(Sede $sede, User $pessoa, string $rede, string $quando): void
    {
        $this->redes->anotarEmTransacaoPropria(new RedeDaSede($sede->getTenant(), $sede, $pessoa, $rede, new \DateTimeImmutable($quando)));
    }

    /** @return list<array{string, string}> o dia e a hora de cada linha, em ordem */
    private function linhas(): array
    {
        /** @var list<array{string, string}> $linhas */
        $linhas = $this->em->getConnection()->fetchAllNumeric('SELECT dia, vista_em FROM ponto_rede_da_sede ORDER BY dia, vista_em, id');

        return $linhas;
    }

    private function escritorio(): Tenant
    {
        $tenant = new Tenant();
        $tenant->setName('Escritório redes ' . uniqid());
        $this->em->persist($tenant);
        $this->em->flush();

        return $tenant;
    }

    private function sede(Tenant $tenant): Sede
    {
        $sede = new Sede();
        $sede->setNome('Sede ' . uniqid());
        $sede->setLatitude('-23.55');
        $sede->setLongitude('-46.63');
        $sede->setRaioPermitido(100);
        $sede->setTimezone('America/Sao_Paulo');
        $sede->setTenant($tenant);
        $this->em->persist($sede);
        $this->em->flush();

        return $sede;
    }

    private function pessoa(): User
    {
        $pessoa = new User();
        $pessoa->setEmail('redes_' . uniqid('', true) . '@test.com');
        $pessoa->setFullName('Pessoa redes');
        $pessoa->setRoles(['ROLE_USER']);
        $pessoa->setIsActive(true);
        $pessoa->setPassword('x');
        $this->em->persist($pessoa);
        $this->em->flush();

        return $pessoa;
    }
}
