<?php

declare(strict_types=1);

namespace App\Ponto\Repository;

use App\Entity\Tenant\Tenant;
use App\Ponto\Entity\BatidaRecusada;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * As batidas recusadas por GPS (`ponto_batida_recusada`, spec `ponto-recusas-de-gps.md`). A gravação é por DBAL, em
 * transação própria: não dá `flush()` na unidade de trabalho de quem chama, e um erro do banco desfaz só esta linha,
 * sem fechar o EntityManager. Toda consulta filtra pelo escritório.
 *
 * Não é `final`: o teste do UseCase mocka o repositório do domínio (skill criar-repository).
 *
 * @extends ServiceEntityRepository<BatidaRecusada>
 */
class BatidaRecusadaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BatidaRecusada::class);
    }

    /**
     * Grava a linha numa transação curta, só dela (dentro de uma transação já aberta, vira um ponto de salvamento). A
     * entidade não entra no EntityManager.
     */
    public function gravarEmTransacaoPropria(BatidaRecusada $recusa): void
    {
        $this->getEntityManager()->getConnection()->transactional(static function (Connection $conexao) use ($recusa): void {
            $conexao->insert('ponto_batida_recusada', [
                'tenant_id'    => $recusa->getTenant()->getId(),
                'user_id'      => $recusa->getUser()->getId(),
                'ocorrida_em'  => $recusa->getOcorridaEm(),
                'motivo'       => $recusa->getMotivo()->value,
                'precisao_gps' => $recusa->getPrecisaoGps(),
            ], [
                'tenant_id'    => ParameterType::INTEGER,
                'user_id'      => ParameterType::INTEGER,
                'ocorrida_em'  => Types::DATETIME_IMMUTABLE,
                'motivo'       => ParameterType::STRING,
                'precisao_gps' => $recusa->getPrecisaoGps() === null ? ParameterType::NULL : ParameterType::STRING,
            ]);
        });
    }

    /**
     * As recusas mais recentes do escritório, da mais nova para a mais antiga. Só leitura.
     *
     * @return list<BatidaRecusada>
     */
    public function recentesDoEscritorio(Tenant $escritorio, int $limite): array
    {
        /** @var list<BatidaRecusada> $recusas */
        $recusas = $this->createQueryBuilder('r')
            ->andWhere('r.tenant = :escritorio')
            ->setParameter('escritorio', $escritorio)
            ->orderBy('r.ocorridaEm', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->setMaxResults($limite)
            ->getQuery()
            ->getResult();

        return $recusas;
    }
}
