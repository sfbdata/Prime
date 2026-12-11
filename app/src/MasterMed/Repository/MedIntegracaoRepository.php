<?php

declare(strict_types=1);

namespace App\MasterMed\Repository;

use App\MasterMed\Entity\MedIntegracao;
use App\MasterMed\Enum\SentidoDaIntegracao;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Estado da ligação com o Med. Global (sem tenant): só o Master Med chega aqui.
 *
 * @extends ServiceEntityRepository<MedIntegracao>
 */
class MedIntegracaoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MedIntegracao::class);
    }

    public function daChaveENoSentido(string $idDaChave, SentidoDaIntegracao $sentido): ?MedIntegracao
    {
        return $this->findOneBy(['idDaChave' => $idDaChave, 'sentido' => $sentido]);
    }

    /**
     * Todas as ligações (são poucas: uma por chave e sentido).
     *
     * @return list<MedIntegracao>
     */
    public function todasPorChave(): array
    {
        return $this->findBy([], ['idDaChave' => 'ASC', 'sentido' => 'ASC'], 20);
    }
}
