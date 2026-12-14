<?php

declare(strict_types=1);

namespace App\MasterMed\Repository;

use App\MasterMed\Entity\MedConta;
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

    /**
     * Inscrições das contas vivas (a conta vem junto, sem N+1), da mais antiga para a mais nova: a principal de menor
     * id vem primeiro dentro da conta.
     *
     * @return list<MedInscricao>
     */
    public function deContasVivas(): array
    {
        return array_values($this->createQueryBuilder('i')
            ->addSelect('c')
            ->join('i.conta', 'c')
            ->andWhere('c.situacao IN (:vivas)')
            ->setParameter('vivas', MedContaRepository::SITUACOES_VIVAS)
            ->orderBy('i.id', 'ASC')
            ->getQuery()
            ->getResult());
    }

    /**
     * Todas as inscrições de uma conta, da mais antiga para a mais nova (a conferência marca principal e secundárias).
     *
     * @return list<MedInscricao>
     */
    public function daConta(MedConta $conta): array
    {
        return array_values($this->createQueryBuilder('i')
            ->andWhere('i.conta = :conta')
            ->setParameter('conta', $conta)
            ->orderBy('i.id', 'ASC')
            ->getQuery()
            ->getResult());
    }

    /**
     * Inscrições conferidas desde `$desde` (conta e quem conferiu vêm junto, sem N+1), da conferência mais nova para a
     * mais velha. A trilha junta as do mesmo ato.
     *
     * @return list<MedInscricao>
     */
    public function conferidasDesde(\DateTimeImmutable $desde, int $limite): array
    {
        return array_values($this->createQueryBuilder('i')
            ->addSelect('c', 'u')
            ->join('i.conta', 'c')
            ->leftJoin('i.conferidaPor', 'u')
            ->andWhere('i.conferidaEm >= :desde')
            ->setParameter('desde', $desde)
            ->orderBy('i.conferidaEm', 'DESC')
            ->addOrderBy('i.id', 'ASC')
            ->setMaxResults($limite)
            ->getQuery()
            ->getResult());
    }
}
