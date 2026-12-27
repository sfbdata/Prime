<?php

declare(strict_types=1);

namespace App\Whatsapp\Repository;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ModeloDeAlerta;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ModeloDeAlerta> */
class ModeloDeAlertaRepository extends ServiceEntityRepository
{
    /** Classe de trava do pg_advisory_xact_lock (62xx: WhatsApp) (segundo argumento: o escritório), para o teto de 30 valer com dois cliques. */
    private const CLASSE_TRAVA = 6205;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ModeloDeAlerta::class);
    }

    /**
     * Os modelos do escritório, o criado por último primeiro (o desenho põe o novo no topo e troca o texto no lugar).
     *
     * @return list<ModeloDeAlerta>
     */
    public function doEscritorio(Tenant $tenant): array
    {
        /** @var list<ModeloDeAlerta> */
        return $this->createQueryBuilder('m')
            ->andWhere('m.tenant = :tenant')
            ->setParameter('tenant', $tenant)
            ->orderBy('m.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function doEscritorioPorId(Tenant $tenant, int $id): ?ModeloDeAlerta
    {
        return $this->findOneBy(['tenant' => $tenant, 'id' => $id]);
    }

    public function doEscritorioPorNome(Tenant $tenant, string $nome): ?ModeloDeAlerta
    {
        return $this->findOneBy(['tenant' => $tenant, 'nome' => $nome]);
    }

    /** O que sai quando o escritório passa de 30: o primeiro criado (trocar o texto não muda a vez, como no desenho). */
    public function maisAntigo(Tenant $tenant): ?ModeloDeAlerta
    {
        return $this->findOneBy(['tenant' => $tenant], ['id' => 'ASC']);
    }

    public function contar(Tenant $tenant): int
    {
        return $this->count(['tenant' => $tenant]);
    }

    /** Segura os modelos do escritório até o fim da transação. Chame dentro dela. */
    public function travarDoEscritorio(Tenant $tenant): void
    {
        $this->getEntityManager()->getConnection()->executeStatement('SELECT pg_advisory_xact_lock(?, ?)', [self::CLASSE_TRAVA, $tenant->getId()]);
    }

    public function salvar(ModeloDeAlerta $modelo): void
    {
        $this->getEntityManager()->persist($modelo);
        $this->getEntityManager()->flush();
    }

    public function remover(ModeloDeAlerta $modelo): void
    {
        $this->getEntityManager()->remove($modelo);
        $this->getEntityManager()->flush();
    }
}
