<?php

declare(strict_types=1);

namespace App\MasterMed\Repository;

use App\MasterMed\Entity\MedInscricao;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Espelho das inscrições (CRM e RQE) das contas do Med. Global (sem tenant): só o Master Med chega aqui.
 *
 * @extends ServiceEntityRepository<MedInscricao>
 */
class MedInscricaoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MedInscricao::class);
    }

    /**
     * Fila de revisão de CRM: as ainda não conferidas primeiro, depois as mais antigas.
     *
     * @return list<MedInscricao>
     */
    public function filaDeRevisao(int $limite = 50): array
    {
        return array_values($this->createQueryBuilder('i')
            ->orderBy('CASE WHEN i.conferidaEm IS NULL THEN 0 ELSE 1 END', 'ASC')
            ->addOrderBy('i.conferidaEm', 'ASC')
            ->addOrderBy('i.id', 'ASC')
            ->setMaxResults($limite)
            ->getQuery()
            ->getResult());
    }

    /**
     * Localiza um CRM pela UF e pelo número.
     *
     * @return list<MedInscricao>
     */
    public function porUfENumero(string $uf, string $numero): array
    {
        return $this->findBy(['uf' => $uf, 'numero' => $numero], ['id' => 'ASC'], 20);
    }
}
