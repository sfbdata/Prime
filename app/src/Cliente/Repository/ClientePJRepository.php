<?php

namespace App\Cliente\Repository;

use App\Cliente\Entity\Cliente;
use App\Cliente\Entity\ClientePJ;
use App\Entity\Tenant\Tenant;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ClientePJ>
 */
class ClientePJRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ClientePJ::class);
    }

    /**
     * Como o {@see ClientePFRepository::findOneByCpfDoTenant}: aceita CNPJ com máscara e sem, tenant explícito, pela chave
     * normalizada `cliente.documento`. O CNPJ com letras (formato novo) é procurado em maiúsculas, como vai gravado.
     */
    public function findOneByCnpjDoTenant(string $digitos, Tenant $tenant): ?ClientePJ
    {
        $documento = Cliente::documentoDoCnpj($digitos);
        if ($documento === null) {
            return null;
        }

        return $this->createQueryBuilder('c')
            ->andWhere('c.tenant = :tenant')
            ->andWhere('c.documento = :documento')
            ->setParameter('tenant', $tenant)
            ->setParameter('documento', $documento)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function save(ClientePJ $entity, bool $flush = false): void
    {
        $this->getEntityManager()->persist($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remove(ClientePJ $entity, bool $flush = false): void
    {
        $this->getEntityManager()->remove($entity);

        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }
}
