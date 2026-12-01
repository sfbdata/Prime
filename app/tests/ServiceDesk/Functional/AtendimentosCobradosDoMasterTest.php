<?php

declare(strict_types=1);

namespace App\Tests\ServiceDesk\Functional;

use App\Entity\Tenant\Tenant;
use App\ServiceDesk\Entity\MovimentoDeSaldo;
use App\ServiceDesk\Enum\FormaDeRecarga;
use App\ServiceDesk\Repository\MovimentoDeSaldoRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * "Atendimentos cobrados" e os KPIs da aba Service Desk do Master, lidos do razão do saldo no banco, de VÁRIOS
 * escritórios: débito pago, débito estornado (reembolso do mesmo chamado no mesmo escritório), recarga pendente,
 * recarga confirmada (fora), reembolso (sem linha própria) e débito do mês passado (fora do faturado, dentro da lista).
 */
#[CoversClass(MovimentoDeSaldoRepository::class)]
final class AtendimentosCobradosDoMasterTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private MovimentoDeSaldoRepository $repo;
    private \DateTimeImmutable $inicio;
    private \DateTimeImmutable $fim;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->repo = static::getContainer()->get(MovimentoDeSaldoRepository::class);
        $fuso = new \DateTimeZone(date_default_timezone_get());
        $primeiro = (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))->modify('first day of this month')->setTime(0, 0);
        $this->inicio = $primeiro->setTimezone($fuso);
        $this->fim = $primeiro->modify('+1 month')->setTimezone($fuso);
    }

    #[TestDox('lista e KPIs de 2 escritórios: pago, estornado, aguardando; confirmada e reembolso não viram linha; mês passado fora do faturado')]
    public function testDoisEscritorios(): void
    {
        $antes = $this->repo->atendimentosCobradosParaOMaster($this->inicio, $this->fim, 1000);

        $a = $this->tenant('Conta A');
        $b = $this->tenant('Conta B');
        // Mesmo número de chamado nos dois escritórios: o reembolso de A não estorna o de B.
        $pagoA = MovimentoDeSaldo::debitoDeChamado($a, 4_990, 101, 'Atendimento por chamado', null);
        $estornadoA = MovimentoDeSaldo::debitoDeChamado($a, 12_000, 102, 'Hora técnica', null);
        $reembolsoA = MovimentoDeSaldo::reembolsoDeChamado($a, 12_000, 102, 'Estorno', null);
        $mesmoNumeroB = MovimentoDeSaldo::debitoDeChamado($b, 3_000, 102, 'Treinamento da equipe', null);
        $antigoB = MovimentoDeSaldo::debitoDeChamado($b, 7_000, 103, 'Hora técnica', null);
        $pendenteB = MovimentoDeSaldo::recargaPendente($b, 5_000, 'ref-pendente-' . uniqid(), FormaDeRecarga::Cartao, 'Recarga', null);
        $confirmadaA = MovimentoDeSaldo::recargaPendente($a, 9_000, 'ref-confirmada-' . uniqid(), FormaDeRecarga::Pix, 'Recarga', null);
        $confirmadaA->confirmar(null, 'manual', null);
        foreach ([$pagoA, $estornadoA, $reembolsoA, $mesmoNumeroB, $antigoB, $pendenteB, $confirmadaA] as $m) {
            $this->em->persist($m);
        }
        $this->em->flush();
        $this->em->getConnection()->executeStatement("UPDATE service_desk_movimento SET criado_em = criado_em - INTERVAL '2 months' WHERE id = ?", [$antigoB->getId()]);
        $this->em->clear();

        $depois = $this->repo->atendimentosCobradosParaOMaster($this->inicio, $this->fim, 1000);

        self::assertSame(4_990 + 3_000, $depois['faturadoCentavos'] - $antes['faturadoCentavos'], 'estornado e mês passado ficam fora');
        self::assertSame(2, $depois['pagosNoMes'] - $antes['pagosNoMes']);
        self::assertSame(5_000, $depois['aReceberCentavos'] - $antes['aReceberCentavos'], 'só a recarga pendente');
        self::assertSame(1, $depois['aguardando'] - $antes['aguardando']);

        $minhas = array_values(array_filter($depois['atendimentos'], static fn (array $l): bool => \in_array($l['conta'], ['Conta A', 'Conta B'], true)));
        $linhas = array_map(static fn (array $l): array => [$l['conta'], $l['servico'], $l['forma'], $l['valorCentavos'], $l['situacao']], $minhas);
        sort($linhas);
        self::assertSame([
            ['Conta A', 'Atendimento por chamado', 'saldo', 4_990, 'pago'],
            ['Conta A', 'Hora técnica', 'saldo', 12_000, 'estornado'],
            ['Conta B', null, 'cartao', 5_000, 'aguardando'],
            ['Conta B', 'Hora técnica', 'saldo', 7_000, 'pago'],
            ['Conta B', 'Treinamento da equipe', 'saldo', 3_000, 'pago'],
        ], $linhas, 'sem a recarga confirmada nem o reembolso; o débito antigo aparece na lista');
    }

    #[TestDox('a lista é limitada e vem da mais recente para a mais antiga')]
    public function testLimiteEOrdem(): void
    {
        $t = $this->tenant('Conta Ordem');
        $ids = [];
        foreach ([201, 202, 203] as $chamado) {
            $m = MovimentoDeSaldo::debitoDeChamado($t, 1_000, $chamado, 'Serviço ' . $chamado, null);
            $this->em->persist($m);
            $this->em->flush();
            $ids[] = $m->getId();
        }
        $this->em->clear();

        $lista = $this->repo->atendimentosCobradosParaOMaster($this->inicio, $this->fim, 2)['atendimentos'];

        self::assertCount(2, $lista);
        self::assertSame([$ids[2], $ids[1]], [$lista[0]['id'], $lista[1]['id']]);
    }

    private function tenant(string $nome): Tenant
    {
        $t = (new Tenant())->setName($nome);
        $this->em->persist($t);
        $this->em->flush();

        return $t;
    }
}
