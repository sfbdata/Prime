<?php

declare(strict_types=1);

namespace App\MasterMed\Repository;

use App\MasterMed\Entity\MedArtigo;
use App\MasterMed\Enum\SituacaoDoArtigo;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Espelho dos artigos das contas do Med. Global (sem tenant): só o Master Med chega aqui.
 *
 * @extends ServiceEntityRepository<MedArtigo>
 */
class MedArtigoRepository extends ServiceEntityRepository
{
    private const MAIOR_ID_NO_MED = 2_147_483_647;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MedArtigo::class);
    }

    /** Número acima do que a coluna guarda não é artigo nenhum: devolve nulo em vez de erro do banco. */
    public function porIdNoMed(int $idNoMed): ?MedArtigo
    {
        if ($idNoMed > self::MAIOR_ID_NO_MED) {
            return null;
        }

        return $this->findOneBy(['idNoMed' => $idNoMed]);
    }

    /**
     * Todos os artigos das contas do produto, já com a conta (a conferência diária compara com o retrato do Med).
     *
     * @return list<MedArtigo>
     */
    public function todosDoProduto(string $produto): array
    {
        return array_values($this->createQueryBuilder('a')
            ->addSelect('c')
            ->innerJoin('a.conta', 'c')
            ->andWhere('c.produto = :produto')
            ->setParameter('produto', $produto)
            ->orderBy('a.idNoMed', 'ASC')
            ->getQuery()
            ->getResult());
    }

    /**
     * Os artigos de conta viva que aparecem na tela (sem os rascunhos), do mais novo para o mais antigo, com a conta e o
     * último pedido do Master na mesma consulta (sem N+1).
     *
     * @return list<MedArtigo>
     */
    public function deContasVivasNaTela(): array
    {
        return array_values($this->createQueryBuilder('a')
            ->addSelect('c', 'o')
            ->innerJoin('a.conta', 'c')
            ->leftJoin('a.ultimaOrdem', 'o')
            ->andWhere('c.situacao IN (:vivas)')
            ->andWhere('a.situacao <> :rascunho')
            ->setParameter('vivas', MedContaRepository::SITUACOES_VIVAS)
            ->setParameter('rascunho', SituacaoDoArtigo::Rascunho)
            ->orderBy('a.data', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->getQuery()
            ->getResult());
    }
}
