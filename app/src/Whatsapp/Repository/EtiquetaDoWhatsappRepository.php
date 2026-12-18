<?php

declare(strict_types=1);

namespace App\Whatsapp\Repository;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\EtiquetaDoWhatsapp;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<EtiquetaDoWhatsapp>
 */
class EtiquetaDoWhatsappRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EtiquetaDoWhatsapp::class);
    }

    /** A etiqueta pelo id, só se for do escritório. */
    public function doEscritorio(Tenant $tenant, int $id): ?EtiquetaDoWhatsapp
    {
        return $this->findOneBy(['id' => $id, 'tenant' => $tenant]);
    }

    /** A etiqueta com o mesmo nome, sem diferença de maiúscula (o mesmo critério do índice único funcional). */
    public function peloNome(Tenant $tenant, string $nome): ?EtiquetaDoWhatsapp
    {
        return $this->createQueryBuilder('e')
            ->andWhere('e.tenant = :tenant')
            ->andWhere('LOWER(e.nome) = LOWER(:nome)')
            ->setParameter('tenant', $tenant)
            ->setParameter('nome', $nome)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * As etiquetas do escritório em ordem alfabética. Sem paginação: são poucas (o filtro e o modal mostram todas).
     *
     * @return list<EtiquetaDoWhatsapp>
     */
    public function doEscritorioEmOrdem(Tenant $tenant): array
    {
        return $this->createQueryBuilder('e')
            ->addSelect('LOWER(e.nome) AS HIDDEN nome_em_minusculas')
            ->andWhere('e.tenant = :tenant')
            ->setParameter('tenant', $tenant)
            ->orderBy('nome_em_minusculas', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function salvar(EtiquetaDoWhatsapp $etiqueta, bool $flush = false): void
    {
        $this->getEntityManager()->persist($etiqueta);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }
}
