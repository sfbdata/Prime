<?php

declare(strict_types=1);

namespace App\MasterMed\Repository;

use App\MasterMed\Entity\MedIndicacao;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Espelho das indicações de médico por médico no Med. Global (sem tenant): só o Master Med chega aqui.
 *
 * @extends ServiceEntityRepository<MedIndicacao>
 */
class MedIndicacaoRepository extends ServiceEntityRepository
{
    private const MAIOR_ID_NO_MED = 2_147_483_647;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MedIndicacao::class);
    }

    /** Número acima do que a coluna guarda não é indicação nenhuma: devolve nulo em vez de erro do banco. */
    public function porIdNoMed(int $idNoMed): ?MedIndicacao
    {
        if ($idNoMed > self::MAIOR_ID_NO_MED) {
            return null;
        }

        return $this->findOneBy(['idNoMed' => $idNoMed]);
    }

    /**
     * Todas as indicações das contas do produto, já com a conta (a conferência diária compara com o retrato do Med).
     *
     * @return list<MedIndicacao>
     */
    public function todasDoProduto(string $produto): array
    {
        return array_values($this->createQueryBuilder('i')
            ->addSelect('c')
            ->innerJoin('i.conta', 'c')
            ->andWhere('c.produto = :produto')
            ->setParameter('produto', $produto)
            ->orderBy('i.idNoMed', 'ASC')
            ->getQuery()
            ->getResult());
    }

    /**
     * As indicações de conta viva (quem indicou), da mais nova para a mais velha, com a conta na mesma consulta.
     *
     * @return list<MedIndicacao>
     */
    public function deContasVivas(): array
    {
        return array_values($this->createQueryBuilder('i')
            ->addSelect('c')
            ->innerJoin('i.conta', 'c')
            ->andWhere('c.situacao IN (:vivas)')
            ->setParameter('vivas', MedContaRepository::SITUACOES_VIVAS)
            ->orderBy('i.data', 'DESC')
            ->addOrderBy('i.id', 'DESC')
            ->getQuery()
            ->getResult());
    }
}
