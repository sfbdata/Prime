<?php

declare(strict_types=1);

namespace App\ServiceDesk\Repository;

use App\Entity\Tenant\Tenant;
use App\ServiceDesk\Entity\MovimentoDeSaldo;
use App\ServiceDesk\Enum\TipoDeMovimento;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MovimentoDeSaldo>
 */
class MovimentoDeSaldoRepository extends ServiceEntityRepository
{
    use SemFiltroDeTenant;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MovimentoDeSaldo::class);
    }

    public function salvar(MovimentoDeSaldo $movimento, bool $flush = false): void
    {
        $this->getEntityManager()->persist($movimento);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remover(MovimentoDeSaldo $movimento, bool $flush = false): void
    {
        $this->getEntityManager()->remove($movimento);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Busca pela referência da recarga, travando a linha (use dentro de `TransacaoDoRazao::emTransacao`).
     * Atravessa os escritórios de propósito: o webhook do gateway não tem tenant, e o Master pode ter um
     * em contexto sem que a recarga seja dele. Por isso desliga o TenantFilter só durante a consulta.
     */
    public function recargaPorReferenciaTravando(string $referencia): ?MovimentoDeSaldo
    {
        return $this->semFiltroDeTenant(fn (): ?MovimentoDeSaldo => $this->createQueryBuilder('m')
            ->andWhere('m.referencia = :referencia')
            ->setParameter('referencia', $referencia)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult());
    }

    public function existeComIdExterno(string $idExterno): bool
    {
        return $this->semFiltroDeTenant(fn (): bool => null !== $this->findOneBy(['idExterno' => $idExterno]));
    }

    public function quantasRecargasPendentesDoEscritorio(Tenant $tenant): int
    {
        return (int) $this->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->andWhere('m.tenant = :tenant')
            ->andWhere('m.confirmadoEm IS NULL')
            ->setParameter('tenant', $tenant)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** @return list<MovimentoDeSaldo> mais recentes primeiro */
    public function recentesDoEscritorio(Tenant $tenant, int $limite): array
    {
        return $this->createQueryBuilder('m')
            ->andWhere('m.tenant = :tenant')
            ->setParameter('tenant', $tenant)
            ->orderBy('m.criadoEm', 'DESC')
            ->addOrderBy('m.id', 'DESC')
            ->setMaxResults($limite)
            ->getQuery()
            ->getResult();
    }

    public function somaPendentesDoEscritorio(Tenant $tenant): int
    {
        return (int) $this->createQueryBuilder('m')
            ->select('COALESCE(SUM(m.valorCentavos), 0)')
            ->andWhere('m.tenant = :tenant')
            ->andWhere('m.confirmadoEm IS NULL')
            ->setParameter('tenant', $tenant)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Os números da aba Service Desk do Financeiro do Master, de TODOS os escritórios (só o Master chega aqui; o filtro de
     * tenant fica desligado só durante a consulta).
     *  - Pago: débito de chamado (forma "saldo"). Estornado: há reembolso do mesmo chamado no mesmo escritório.
     *  - Aguardando: recarga de saldo (crédito) ainda não confirmada, com a forma pedida (pix ou cartão).
     *  - Faturado: soma dos débitos NÃO estornados criados em [$inicioDoMes, $fimDoMes); A receber: soma das recargas pendentes.
     *  - Lista: as `$limite` linhas mais recentes (débitos e recargas pendentes), a mais recente primeiro. Recarga confirmada
     *    e reembolso não viram linha.
     *
     * @return array{faturadoCentavos: int, pagosNoMes: int, aReceberCentavos: int, aguardando: int, atendimentos: list<array{id: int, criadoEm: \DateTimeImmutable, conta: string, servico: ?string, forma: string, valorCentavos: int, situacao: string}>}
     */
    public function atendimentosCobradosParaOMaster(\DateTimeImmutable $inicioDoMes, \DateTimeImmutable $fimDoMes, int $limite): array
    {
        return $this->semFiltroDeTenant(function () use ($inicioDoMes, $fimDoMes, $limite): array {
            $mes = $this->debitosNaoEstornadosDoMes($inicioDoMes, $fimDoMes);
            $pendentes = $this->recargasPendentes();
            $movimentos = $this->movimentosDaLista($limite);
            $estornados = $this->chamadosEstornados($movimentos);

            return [
                'faturadoCentavos' => (int) $mes['soma'],
                'pagosNoMes' => (int) $mes['n'],
                'aReceberCentavos' => (int) $pendentes['soma'],
                'aguardando' => (int) $pendentes['n'],
                'atendimentos' => array_map(fn (MovimentoDeSaldo $m): array => $this->linhaDoAtendimento($m, $estornados), $movimentos),
            ];
        });
    }

    /** @return array{n: int|string, soma: int|string} */
    private function debitosNaoEstornadosDoMes(\DateTimeImmutable $inicioDoMes, \DateTimeImmutable $fimDoMes): array
    {
        $semReembolso = 'NOT EXISTS (SELECT 1 FROM ' . MovimentoDeSaldo::class . ' r WHERE r.tipo = :reembolso AND r.tenant = m.tenant AND r.chamadoId = m.chamadoId)';

        /** @var array{n: int|string, soma: int|string} */
        return $this->getEntityManager()->createQuery('SELECT COUNT(m.id) AS n, COALESCE(SUM(m.valorCentavos), 0) AS soma FROM ' . MovimentoDeSaldo::class . ' m
            WHERE m.tipo = :debito AND m.criadoEm >= :inicio AND m.criadoEm < :fim AND ' . $semReembolso)
            ->setParameter('debito', TipoDeMovimento::Debito)->setParameter('reembolso', TipoDeMovimento::Reembolso)
            ->setParameter('inicio', $inicioDoMes, 'datetime_immutable')->setParameter('fim', $fimDoMes, 'datetime_immutable')
            ->getSingleResult();
    }

    /** @return array{n: int|string, soma: int|string} */
    private function recargasPendentes(): array
    {
        /** @var array{n: int|string, soma: int|string} */
        return $this->getEntityManager()->createQuery('SELECT COUNT(m.id) AS n, COALESCE(SUM(m.valorCentavos), 0) AS soma FROM ' . MovimentoDeSaldo::class . ' m
            WHERE m.tipo = :credito AND m.confirmadoEm IS NULL')
            ->setParameter('credito', TipoDeMovimento::Credito)
            ->getSingleResult();
    }

    /** @return list<MovimentoDeSaldo> débitos e recargas pendentes, o mais recente primeiro */
    private function movimentosDaLista(int $limite): array
    {
        /** @var list<MovimentoDeSaldo> */
        return $this->getEntityManager()->createQuery('SELECT m, t FROM ' . MovimentoDeSaldo::class . ' m JOIN m.tenant t
            WHERE m.tipo = :debito OR (m.tipo = :credito AND m.confirmadoEm IS NULL)
            ORDER BY m.criadoEm DESC, m.id DESC')
            ->setParameter('debito', TipoDeMovimento::Debito)->setParameter('credito', TipoDeMovimento::Credito)
            ->setMaxResults($limite)
            ->getResult();
    }

    /**
     * Chaves "tenantId:chamadoId" dos débitos da lista que têm reembolso do mesmo chamado no mesmo escritório.
     *
     * @param list<MovimentoDeSaldo> $movimentos
     *
     * @return array<string, true>
     */
    private function chamadosEstornados(array $movimentos): array
    {
        $chamados = array_values(array_unique(array_filter(array_map(static fn (MovimentoDeSaldo $m): ?int => TipoDeMovimento::Debito === $m->getTipo() ? $m->getChamadoId() : null, $movimentos))));
        if ([] === $chamados) {
            return [];
        }

        /** @var list<array{tenantId: int|string, chamadoId: int|string}> $reembolsos */
        $reembolsos = $this->getEntityManager()->createQuery('SELECT IDENTITY(r.tenant) AS tenantId, r.chamadoId AS chamadoId FROM ' . MovimentoDeSaldo::class . ' r
            WHERE r.tipo = :reembolso AND r.chamadoId IN (:chamados)')
            ->setParameter('reembolso', TipoDeMovimento::Reembolso)->setParameter('chamados', $chamados)
            ->getResult();
        $estornados = [];
        foreach ($reembolsos as $r) {
            $estornados[(int) $r['tenantId'] . ':' . (int) $r['chamadoId']] = true;
        }

        return $estornados;
    }

    /**
     * @param array<string, true> $estornados
     *
     * @return array{id: int, criadoEm: \DateTimeImmutable, conta: string, servico: ?string, forma: string, valorCentavos: int, situacao: string}
     */
    private function linhaDoAtendimento(MovimentoDeSaldo $m, array $estornados): array
    {
        $debito = TipoDeMovimento::Debito === $m->getTipo();
        $estornado = isset($estornados[(int) $m->getTenant()->getId() . ':' . (int) $m->getChamadoId()]);

        return [
            'id' => (int) $m->getId(),
            'criadoEm' => $m->getCriadoEm(),
            'conta' => $m->getTenant()->getName(),
            'servico' => $debito ? $m->getMotivo() : null,
            'forma' => $debito ? 'saldo' : ($m->getForma()->value ?? 'pix'),
            'valorCentavos' => $m->getValorCentavos(),
            'situacao' => !$debito ? 'aguardando' : ($estornado ? 'estornado' : 'pago'),
        ];
    }
}
