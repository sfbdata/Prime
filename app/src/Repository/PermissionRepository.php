<?php

namespace App\Repository;

use App\Entity\Permission\Permission;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Permission>
 */
class PermissionRepository extends ServiceEntityRepository
{
    /**
     * Códigos que continuam no banco mas não são oferecidos na tela de Perfis, porque nenhuma função os consulta
     * (decisão do dono, 04/12/2026).
     *
     * @var list<string>
     */
    public const FORA_DA_TELA_DE_PERFIS = ['admin.tarefas.manage'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Permission::class);
    }

    /**
     * Retorna as permissões oferecidas na tela de Perfis, agrupadas por group (modules, resources, admin).
     *
     * @return array<string, Permission[]>
     */
    public function findAllGrouped(): array
    {
        $permissions = $this->createQueryBuilder('p')
            ->andWhere('p.code NOT IN (:foraDaTela)')
            ->setParameter('foraDaTela', self::FORA_DA_TELA_DE_PERFIS)
            ->orderBy('p.group', 'ASC')
            ->addOrderBy('p.code', 'ASC')
            ->getQuery()
            ->getResult();

        $grouped = [];
        foreach ($permissions as $permission) {
            $grouped[$permission->getGroup()][] = $permission;
        }

        return $grouped;
    }
}
