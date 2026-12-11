<?php

declare(strict_types=1);

namespace App\MasterMed\Repository;

use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Entity\MedConta;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Fila de ordens do Master para o Med. Global (sem tenant): só o Master Med chega aqui.
 *
 * @extends ServiceEntityRepository<MedOrdem>
 */
class MedOrdemRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MedOrdem::class);
    }

    public function porIdDaOrdem(string $idDaOrdem): ?MedOrdem
    {
        return $this->findOneBy(['idDaOrdem' => $idDaOrdem]);
    }

    /**
     * Ordens pendentes com a próxima tentativa vencida e o prazo ainda aberto (tarefa de reenvio), as mais atrasadas
     * primeiro. A de prazo vencido não ocupa vaga: é a expiração que a encerra.
     *
     * @return list<MedOrdem>
     */
    public function pendentesParaReenviar(\DateTimeImmutable $agora, int $limite = 50): array
    {
        return array_values($this->createQueryBuilder('o')
            ->andWhere('o.estado = :estado')
            ->andWhere('o.proximaTentativaEm <= :agora')
            ->andWhere('o.expiraEm > :agora')
            ->setParameter('estado', EstadoDaOrdem::Pendente)
            ->setParameter('agora', $agora)
            ->orderBy('o.proximaTentativaEm', 'ASC')
            ->setMaxResults($limite)
            ->getQuery()
            ->getResult());
    }

    /**
     * Ordens ainda abertas (pendente ou entregue) cujo prazo venceu (tarefa de expiração).
     *
     * @return list<MedOrdem>
     */
    public function abertasVencidas(\DateTimeImmutable $agora, int $limite = 50): array
    {
        return array_values($this->createQueryBuilder('o')
            ->andWhere('o.estado IN (:abertas)')
            ->andWhere('o.expiraEm <= :agora')
            ->setParameter('abertas', [EstadoDaOrdem::Pendente, EstadoDaOrdem::Entregue])
            ->setParameter('agora', $agora)
            ->orderBy('o.expiraEm', 'ASC')
            ->setMaxResults($limite)
            ->getQuery()
            ->getResult());
    }

    /**
     * Ordens ainda abertas de uma conta ("aguardando o Med"), mais recentes primeiro.
     *
     * @return list<MedOrdem>
     */
    public function abertasDaConta(MedConta $conta, int $limite = 50): array
    {
        return array_values($this->createQueryBuilder('o')
            ->andWhere('o.conta = :conta')
            ->andWhere('o.estado IN (:abertas)')
            ->setParameter('conta', $conta)
            ->setParameter('abertas', [EstadoDaOrdem::Pendente, EstadoDaOrdem::Entregue])
            ->orderBy('o.pedidaEm', 'DESC')
            ->setMaxResults($limite)
            ->getQuery()
            ->getResult());
    }
}
