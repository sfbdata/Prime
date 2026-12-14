<?php

declare(strict_types=1);

namespace App\MasterMed\Repository;

use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Enum\AcaoSobreAConta;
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

    /**
     * A ordem de suspender, reativar ou excluir ainda aberta da conta (pendente ou entregue, com o prazo por vencer).
     * Quem pede outra ordem para a conta confere isto antes, dentro da trava da conta.
     */
    public function abertaDeContaDaTela(MedConta $conta, \DateTimeImmutable $agora): ?MedOrdem
    {
        return $this->createQueryBuilder('o')
            ->andWhere('o.conta = :conta')
            ->andWhere('o.tipo IN (:tipos)')
            ->andWhere('o.estado IN (:abertas)')
            ->andWhere('o.expiraEm > :agora')
            ->setParameter('conta', $conta)
            ->setParameter('tipos', AcaoSobreAConta::TIPOS_DE_ORDEM)
            ->setParameter('abertas', [EstadoDaOrdem::Pendente, EstadoDaOrdem::Entregue])
            ->setParameter('agora', $agora)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * O último pedido de suspender, reativar ou excluir de cada conta viva, numa consulta só (sem N+1 no painel).
     *
     * @return array<int, MedOrdem> id interno da conta => ordem
     */
    public function ultimaDeContaDaTelaPorContaViva(): array
    {
        $maisRecente = $this->getEntityManager()->createQueryBuilder()
            ->select('MAX(o2.id)')
            ->from(MedOrdem::class, 'o2')
            ->andWhere('o2.conta = o.conta')
            ->andWhere('o2.tipo IN (:tipos)')
            ->getDQL();
        $ordens = $this->createQueryBuilder('o')
            ->join('o.conta', 'c')
            ->andWhere('c.situacao IN (:vivas)')
            ->andWhere('o.id = (' . $maisRecente . ')')
            ->setParameter('vivas', MedContaRepository::SITUACOES_VIVAS)
            ->setParameter('tipos', AcaoSobreAConta::TIPOS_DE_ORDEM)
            ->getQuery()
            ->getResult();

        $porConta = [];
        foreach ($ordens as $ordem) {
            $porConta[(int) $ordem->getConta()?->getId()] = $ordem;
        }

        return $porConta;
    }
}
