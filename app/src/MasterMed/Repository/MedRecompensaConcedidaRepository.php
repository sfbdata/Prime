<?php

declare(strict_types=1);

namespace App\MasterMed\Repository;

use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Entity\MedRecompensaConcedida;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * As recompensas de indicação já concedidas às contas. Global (sem tenant): só o Master Med chega aqui.
 *
 * @extends ServiceEntityRepository<MedRecompensaConcedida>
 */
class MedRecompensaConcedidaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MedRecompensaConcedida::class);
    }

    /**
     * Todas as concessões, com a conta e a última ordem na mesma consulta (sem N+1): a concessão nunca volta atrás, nem
     * se a conta depois sair da lista das vivas.
     *
     * @return list<MedRecompensaConcedida>
     */
    public function todas(): array
    {
        return array_values($this->createQueryBuilder('r')
            ->addSelect('c', 'o')
            ->innerJoin('r.conta', 'c')
            ->leftJoin('r.ultimaOrdem', 'o')
            ->orderBy('r.id', 'ASC')
            ->getQuery()
            ->getResult());
    }

    /** A concessão cuja última ordem é esta (o ponto único da confirmação). */
    public function daUltimaOrdem(MedOrdem $ordem): ?MedRecompensaConcedida
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.ultimaOrdem = :ordem')
            ->setParameter('ordem', $ordem)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * As concessões cuja última ordem está na lista, numa consulta só (a trilha de auditoria).
     *
     * @param list<MedOrdem> $ordens
     *
     * @return array<int, MedRecompensaConcedida> id da ordem => concessão
     */
    public function porUltimaOrdemDe(array $ordens): array
    {
        if ($ordens === []) {
            return [];
        }
        $concessoes = $this->createQueryBuilder('r')
            ->andWhere('r.ultimaOrdem IN (:ordens)')
            ->setParameter('ordens', $ordens)
            ->getQuery()
            ->getResult();

        $mapa = [];
        foreach ($concessoes as $concessao) {
            $mapa[(int) $concessao->getUltimaOrdem()?->getId()] = $concessao;
        }

        return $mapa;
    }
}
