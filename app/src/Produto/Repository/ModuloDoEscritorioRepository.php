<?php

declare(strict_types=1);

namespace App\Produto\Repository;

use App\Entity\Tenant\Tenant;
use App\Produto\Entity\ModuloDoEscritorio;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ModuloDoEscritorio> */
class ModuloDoEscritorioRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ModuloDoEscritorio::class);
    }

    public function doEscritorio(Tenant $tenant, string $modulo): ?ModuloDoEscritorio
    {
        return $this->findOneBy(['tenant' => $tenant, 'modulo' => $modulo]);
    }

    /**
     * As linhas do escritório, indexadas pelo módulo. Lista curta, limitada pelo catálogo.
     *
     * @return array<string, ModuloDoEscritorio>
     */
    public function todosDoEscritorio(Tenant $tenant): array
    {
        $porModulo = [];
        foreach ($this->findBy(['tenant' => $tenant]) as $linha) {
            $porModulo[$linha->getModulo()] = $linha;
        }

        return $porModulo;
    }

    /** @return list<string> os módulos desligados no escritório */
    public function desligadosDoEscritorio(int $tenantId): array
    {
        /** @var list<string> */
        return $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT modulo FROM modulo_do_escritorio WHERE tenant_id = :t AND ligado = false ORDER BY modulo',
            ['t' => $tenantId],
        );
    }

    public function salvar(ModuloDoEscritorio $modulo): void
    {
        $this->getEntityManager()->persist($modulo);
        $this->getEntityManager()->flush();
    }
}
