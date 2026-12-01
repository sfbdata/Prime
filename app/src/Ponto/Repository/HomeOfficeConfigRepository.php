<?php

declare(strict_types=1);

namespace App\Ponto\Repository;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\Entity\HomeOfficeConfig;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<HomeOfficeConfig>
 */
final class HomeOfficeConfigRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HomeOfficeConfig::class);
    }

    public function salvar(HomeOfficeConfig $config, bool $flush = false): void
    {
        $this->getEntityManager()->persist($config);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remover(HomeOfficeConfig $config, bool $flush = false): void
    {
        $this->getEntityManager()->remove($config);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    /**
     * Config de home office de um colaborador em um tenant. Filtro de tenant EXPLÍCITO — o
     * TenantFilter fica desligado em CLI/teste, então nunca confiar só nele (é bypass de geofencing).
     */
    public function findByUserETenant(User $user, Tenant $tenant): ?HomeOfficeConfig
    {
        return $this->createQueryBuilder('h')
            ->andWhere('h.user = :user')
            ->andWhere('h.tenant = :tenant')
            ->setParameter('user', $user)
            ->setParameter('tenant', $tenant)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Quem do escritório está com o home office ligado e vigente em `$hoje` (sem datas, vale sempre), para o contador
     * "EM HOME OFFICE" da tela Colaboradores (desenho 20 VS 30.11.26). Só leitura; a regra do dia a dia da batida
     * continua no HomeOfficeResolver. Filtro de tenant explícito.
     *
     * @return list<int> ids dos usuários
     */
    public function usuariosComHomeOfficeVigente(Tenant $tenant, \DateTimeImmutable $hoje): array
    {
        return array_map('intval', $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT h.user_id FROM home_office_config h
             WHERE h.tenant_id = :tenant AND h.ativo = true
               AND (h.vigencia_inicio IS NULL OR h.vigencia_inicio <= :hoje)
               AND (h.vigencia_fim IS NULL OR h.vigencia_fim >= :hoje)',
            ['tenant' => $tenant->getId(), 'hoje' => $hoje->format('Y-m-d')],
        ));
    }
}
