<?php

declare(strict_types=1);

namespace App\MasterMed\Repository;

use App\MasterMed\Entity\MedUsuario;
use App\MasterMed\Enum\SituacaoDoUsuario;
use App\MasterMed\Entity\MedConta;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Espelho dos usuários de cada conta do Med. Global (sem tenant): só o Master Med chega aqui.
 *
 * @extends ServiceEntityRepository<MedUsuario>
 */
class MedUsuarioRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MedUsuario::class);
    }

    public function daContaPeloIdNoMed(MedConta $conta, int $idNoMed): ?MedUsuario
    {
        return $this->findOneBy(['conta' => $conta, 'idNoMed' => $idNoMed]);
    }

    /**
     * Todos os usuários das contas do produto, já com a conta (a conferência diária compara com o retrato do Med).
     *
     * @return list<MedUsuario>
     */
    public function todosDoProduto(string $produto): array
    {
        return array_values($this->createQueryBuilder('u')
            ->addSelect('c')
            ->innerJoin('u.conta', 'c')
            ->andWhere('c.produto = :produto')
            ->setParameter('produto', $produto)
            ->orderBy('c.idNoMed', 'ASC')
            ->addOrderBy('u.idNoMed', 'ASC')
            ->getQuery()
            ->getResult());
    }

    public function contarAtivosDaConta(MedConta $conta): int
    {
        return (int) $this->createQueryBuilder('u')
            ->select('COUNT(u.id)')
            ->andWhere('u.conta = :conta')
            ->andWhere('u.situacao = :situacao')
            ->setParameter('conta', $conta)
            ->setParameter('situacao', SituacaoDoUsuario::Ativo)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Usuários da conta, por nome.
     *
     * @return list<MedUsuario>
     */
    public function daConta(MedConta $conta, int $limite = 100): array
    {
        return array_values($this->createQueryBuilder('u')
            ->andWhere('u.conta = :conta')
            ->setParameter('conta', $conta)
            ->orderBy('u.nome', 'ASC')
            ->setMaxResults($limite)
            ->getQuery()
            ->getResult());
    }

    /**
     * Usuários listados no painel: os de conta viva que não foram removidos. Titular antes da secretária dentro de
     * cada conta. A conta vem junto na mesma consulta (sem N+1).
     *
     * @return list<MedUsuario>
     */
    public function listadosDeContasVivas(): array
    {
        return array_values($this->createQueryBuilder('u')
            ->addSelect('c')
            ->join('u.conta', 'c')
            ->andWhere('c.situacao IN (:vivas)')
            ->andWhere('u.situacao <> :removido')
            ->setParameter('vivas', MedContaRepository::SITUACOES_VIVAS)
            ->setParameter('removido', SituacaoDoUsuario::Removido->value)
            ->orderBy('c.nomeDoMedico', 'ASC')
            ->addOrderBy('c.id', 'ASC')
            ->addOrderBy('u.papel', 'DESC')
            ->addOrderBy('u.nome', 'ASC')
            ->getQuery()
            ->getResult());
    }
}
