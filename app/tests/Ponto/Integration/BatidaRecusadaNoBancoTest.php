<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Integration;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\DTO\RegistrarBatidaRecusadaInput;
use App\Ponto\Entity\BatidaRecusada;
use App\Ponto\Enum\MotivoDaRecusaDeGps;
use App\Ponto\Repository\BatidaRecusadaRepository;
use App\Ponto\UseCase\RegistrarBatidaRecusadaUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A batida recusada por GPS no banco (spec `ponto-recusas-de-gps.md`): a gravação por DBAL, em transação própria e fora
 * do EntityManager; a consulta sempre do escritório (R5); e a falha do banco que não fecha o EntityManager nem quebra
 * a conexão de quem chama (R3, R4).
 */
#[Group('ponto')]
#[CoversClass(BatidaRecusadaRepository::class)]
#[CoversClass(RegistrarBatidaRecusadaUseCase::class)]
#[CoversClass(BatidaRecusada::class)]
final class BatidaRecusadaNoBancoTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private BatidaRecusadaRepository $recusas;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->recusas = static::getContainer()->get(BatidaRecusadaRepository::class);
    }

    #[TestDox('Grava a linha com os campos aprovados e sem passar pelo EntityManager (nada fica na unidade de trabalho)')]
    public function testGravaALinha(): void
    {
        [$escritorio, $pessoa] = [$this->escritorio(), $this->pessoa()];
        $recusa = new BatidaRecusada($escritorio, $pessoa, new \DateTimeImmutable('2026-12-07 08:01:02'), MotivoDaRecusaDeGps::GpsImpreciso, 60.0);

        $this->recusas->gravarEmTransacaoPropria($recusa);

        self::assertFalse($this->em->contains($recusa), 'a entidade não entra no EntityManager');
        self::assertSame(
            [['tenant_id' => $escritorio->getId(), 'user_id' => $pessoa->getId(), 'ocorrida_em' => '2026-12-07 08:01:02', 'motivo' => 'gps_impreciso', 'precisao_gps' => '60.00']],
            $this->linhasDoEscritorio($escritorio),
        );
    }

    #[TestDox('R5: a consulta traz só as recusas do escritório pedido, da mais nova para a mais antiga')]
    public function testConsultaSoDoEscritorio(): void
    {
        [$a, $b, $pessoa] = [$this->escritorio(), $this->escritorio(), $this->pessoa()];
        $this->recusas->gravarEmTransacaoPropria(new BatidaRecusada($a, $pessoa, new \DateTimeImmutable('2026-12-07 08:00:00'), MotivoDaRecusaDeGps::SemPosicao, null));
        $this->recusas->gravarEmTransacaoPropria(new BatidaRecusada($a, $pessoa, new \DateTimeImmutable('2026-12-07 09:00:00'), MotivoDaRecusaDeGps::ForaDoRaio, 15.0));
        $this->recusas->gravarEmTransacaoPropria(new BatidaRecusada($b, $pessoa, new \DateTimeImmutable('2026-12-07 10:00:00'), MotivoDaRecusaDeGps::PosicaoInvalida, null));
        $this->em->clear();

        $doA = $this->recusas->recentesDoEscritorio($this->em->getReference(Tenant::class, $a->getId()), 10);
        $doB = $this->recusas->recentesDoEscritorio($this->em->getReference(Tenant::class, $b->getId()), 10);

        self::assertSame([MotivoDaRecusaDeGps::ForaDoRaio, MotivoDaRecusaDeGps::SemPosicao], array_map(static fn (BatidaRecusada $r): MotivoDaRecusaDeGps => $r->getMotivo(), $doA));
        self::assertSame(['15.00', null], array_map(static fn (BatidaRecusada $r): ?string => $r->getPrecisaoGps(), $doA));
        self::assertSame([MotivoDaRecusaDeGps::PosicaoInvalida], array_map(static fn (BatidaRecusada $r): MotivoDaRecusaDeGps => $r->getMotivo(), $doB));
        self::assertCount(1, $this->recusas->recentesDoEscritorio($this->em->getReference(Tenant::class, $a->getId()), 1), 'o limite vale');
    }

    #[TestDox('R3/R4: o banco recusa a linha (escritório que não existe): o UseCase não lança, nada grava, o EntityManager segue aberto e a conexão segue servindo')]
    public function testFalhaDoBancoNaoFechaOEntityManager(): void
    {
        $pessoa = $this->pessoa();
        $fantasma = new Tenant();
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($fantasma, 2147483000);
        $useCase = static::getContainer()->get(RegistrarBatidaRecusadaUseCase::class);

        $useCase->executar(RegistrarBatidaRecusadaInput::doPedido($pessoa, $fantasma, new \DateTimeImmutable(), MotivoDaRecusaDeGps::ForaDoRaio, 10));

        self::assertTrue($this->em->isOpen(), 'o EntityManager não fecha');
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM ponto_batida_recusada WHERE user_id = ?', [$pessoa->getId()]));
        $outro = $this->escritorio();
        self::assertNotNull($outro->getId(), 'o EntityManager ainda grava depois da falha');
        $useCase->executar(RegistrarBatidaRecusadaInput::doPedido($pessoa, $outro, new \DateTimeImmutable(), MotivoDaRecusaDeGps::SemPosicao, null));
        self::assertCount(1, $this->linhasDoEscritorio($outro), 'a próxima recusa grava normalmente');
    }

    /** @return list<array<string, mixed>> */
    private function linhasDoEscritorio(Tenant $escritorio): array
    {
        /** @var list<array<string, mixed>> $linhas */
        $linhas = $this->em->getConnection()->fetchAllAssociative(
            'SELECT tenant_id, user_id, ocorrida_em, motivo, precisao_gps FROM ponto_batida_recusada WHERE tenant_id = ? ORDER BY id',
            [$escritorio->getId()],
        );

        return $linhas;
    }

    private function escritorio(): Tenant
    {
        $tenant = new Tenant();
        $tenant->setName('Escritório recusas ' . uniqid());
        $this->em->persist($tenant);
        $this->em->flush();

        return $tenant;
    }

    private function pessoa(): User
    {
        $pessoa = new User();
        $pessoa->setEmail('recusa_' . uniqid('', true) . '@test.com');
        $pessoa->setFullName('Pessoa recusa');
        $pessoa->setRoles(['ROLE_USER']);
        $pessoa->setIsActive(true);
        $pessoa->setPassword('x');
        $this->em->persist($pessoa);
        $this->em->flush();

        return $pessoa;
    }
}
