<?php

declare(strict_types=1);

namespace App\Master\Repository;

use App\Master\Entity\LancamentoDeCusto;
use App\Master\Enum\CategoriaDeCusto;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Custos lançados pelo Master. GLOBAL, sem tenant (ver {@see LancamentoDeCusto}).
 *
 * @extends ServiceEntityRepository<LancamentoDeCusto>
 */
class LancamentoDeCustoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, LancamentoDeCusto::class);
    }

    public function salvar(LancamentoDeCusto $lancamento, bool $flush = false): void
    {
        $this->getEntityManager()->persist($lancamento);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /** @param list<LancamentoDeCusto> $lancamentos persiste todos e grava numa só transação */
    public function salvarVarios(array $lancamentos): void
    {
        foreach ($lancamentos as $lancamento) {
            $this->getEntityManager()->persist($lancamento);
        }
        $this->getEntityManager()->flush();
    }

    public function remover(LancamentoDeCusto $lancamento, bool $flush = false): void
    {
        $this->getEntityManager()->remove($lancamento);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /** @return list<LancamentoDeCusto> os mais recentes primeiro */
    public function doMes(string $mes): array
    {
        return $this->createQueryBuilder('l')
            ->where('l.mes = :mes')
            ->setParameter('mes', $mes)
            ->orderBy('l.lancadoEm', 'DESC')
            ->addOrderBy('l.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /** @return list<LancamentoDeCusto> todos os meses, do mais recente ao mais antigo (exportação) */
    public function todos(): array
    {
        return $this->createQueryBuilder('l')
            ->orderBy('l.mes', 'DESC')
            ->addOrderBy('l.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /** Soma (centavos) dos lançamentos de uma categoria num mês `AAAA-MM`, numa consulta agregada. */
    public function totalDoMesDaCategoria(string $mes, CategoriaDeCusto $categoria): int
    {
        return (int) $this->createQueryBuilder('l')
            ->select('COALESCE(SUM(l.valorCentavos), 0)')
            ->where('l.mes = :mes')
            ->andWhere('l.categoria = :categoria')
            ->setParameter('mes', $mes)
            ->setParameter('categoria', $categoria)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
