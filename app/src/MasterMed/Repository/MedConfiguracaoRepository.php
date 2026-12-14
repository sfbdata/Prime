<?php

declare(strict_types=1);

namespace App\MasterMed\Repository;

use App\MasterMed\Entity\MedConfiguracao;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Histórico das configurações globais do Med; a vigente é a última por (salva_em, id). Global (sem tenant).
 *
 * @extends ServiceEntityRepository<MedConfiguracao>
 */
class MedConfiguracaoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MedConfiguracao::class);
    }

    public function vigente(): ?MedConfiguracao
    {
        return $this->createQueryBuilder('c')
            ->orderBy('c.salvaEm', 'DESC')
            ->addOrderBy('c.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Os salvamentos desde o instante, do mais novo para o mais velho, até o teto.
     *
     * @return list<MedConfiguracao>
     */
    public function salvasDesde(\DateTimeImmutable $desde, int $limite): array
    {
        return array_values($this->createQueryBuilder('c')
            ->andWhere('c.salvaEm >= :desde')
            ->setParameter('desde', $desde)
            ->orderBy('c.salvaEm', 'DESC')
            ->addOrderBy('c.id', 'DESC')
            ->setMaxResults($limite)
            ->getQuery()
            ->getResult());
    }

    /** O salvamento imediatamente anterior ao dado, na ordem (salva_em, id), ou `null` se ele é o primeiro de todos. */
    public function anteriorA(MedConfiguracao $configuracao): ?MedConfiguracao
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.salvaEm < :em OR (c.salvaEm = :em AND c.id < :id)')
            ->setParameter('em', $configuracao->getSalvaEm())
            ->setParameter('id', $configuracao->getId())
            ->orderBy('c.salvaEm', 'DESC')
            ->addOrderBy('c.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
