<?php

declare(strict_types=1);

namespace App\MasterMed\Repository;

use App\MasterMed\Entity\MedConferenciaDiaria;
use App\MasterMed\Enum\EstadoDaConferencia;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Execuções da conferência diária com o Med. Global (sem tenant): só o Master Med chega aqui.
 *
 * @extends ServiceEntityRepository<MedConferenciaDiaria>
 */
class MedConferenciaDiariaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MedConferenciaDiaria::class);
    }

    public function ultimaBoa(): ?MedConferenciaDiaria
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.estado = :estado')
            ->setParameter('estado', EstadoDaConferencia::Boa)
            ->orderBy('c.dia', 'DESC')
            ->addOrderBy('c.iniciadaEm', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Apaga as conferências de dias anteriores ao corte (retenção de 180 dias); as correções vão junto
     * (ON DELETE CASCADE). Devolve quantas conferências apagou.
     */
    public function apagarAnterioresA(\DateTimeImmutable $diaDeCorte): int
    {
        return (int) $this->createQueryBuilder('c')
            ->delete()
            ->andWhere('c.dia < :corte')
            ->setParameter('corte', $diaDeCorte, 'date_immutable')
            ->getQuery()
            ->execute();
    }
}
