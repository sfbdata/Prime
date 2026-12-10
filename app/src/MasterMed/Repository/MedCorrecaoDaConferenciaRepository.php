<?php

declare(strict_types=1);

namespace App\MasterMed\Repository;

use App\MasterMed\Entity\MedConferenciaDiaria;
use App\MasterMed\Entity\MedCorrecaoDaConferencia;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Correções feitas pela conferência diária. Global (sem tenant): só o Master Med chega aqui.
 *
 * @extends ServiceEntityRepository<MedCorrecaoDaConferencia>
 */
class MedCorrecaoDaConferenciaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MedCorrecaoDaConferencia::class);
    }

    /**
     * As correções de uma conferência, na ordem em que foram feitas.
     *
     * @return list<MedCorrecaoDaConferencia>
     */
    public function daConferencia(MedConferenciaDiaria $conferencia, int $limite = 500): array
    {
        return array_values($this->createQueryBuilder('c')
            ->andWhere('c.conferencia = :conferencia')
            ->setParameter('conferencia', $conferencia)
            ->orderBy('c.id', 'ASC')
            ->setMaxResults($limite)
            ->getQuery()
            ->getResult());
    }
}
