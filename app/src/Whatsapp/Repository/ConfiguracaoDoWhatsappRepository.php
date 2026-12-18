<?php

declare(strict_types=1);

namespace App\Whatsapp\Repository;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ConfiguracaoDoWhatsapp> */
class ConfiguracaoDoWhatsappRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ConfiguracaoDoWhatsapp::class);
    }

    public function doEscritorio(Tenant $tenant): ?ConfiguracaoDoWhatsapp
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.tenant = :tenant')
            ->setParameter('tenant', $tenant)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function salvar(ConfiguracaoDoWhatsapp $configuracao, bool $flush = false): void
    {
        $this->getEntityManager()->persist($configuracao);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }
}
