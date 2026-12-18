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

    /**
     * A configuração de um escritório QUALQUER, para o Master (aba "WhatsApp" do painel). O TenantFilter do escritório
     * em que o Master está é suspenso só durante a consulta. Quem chama já exigiu o Master.
     */
    public function doEscritorioParaOMaster(Tenant $tenant): ?ConfiguracaoDoWhatsapp
    {
        $filtros = $this->getEntityManager()->getFilters();
        $estavaLigado = $filtros->isEnabled('tenant');
        if ($estavaLigado) {
            $filtros->suspend('tenant');
        }
        try {
            return $this->findOneBy(['tenant' => $tenant]);
        } finally {
            if ($estavaLigado) {
                $filtros->restore('tenant');
            }
        }
    }

    /**
     * Todos os escritórios ativos com a liberação de cada um, para a grade do Master. SQL direto: visão de plataforma
     * de propósito. Sai só o nome do escritório. Sem linha, o escritório aparece como não liberado.
     *
     * @return list<array{tenant_id: int, nome: string, liberado: bool}>
     */
    public function listarEscritoriosParaOMaster(): array
    {
        $linhas = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT t.id AS tenant_id, t.name AS nome, COALESCE(c.liberado_pelo_master, FALSE) AS liberado
               FROM tenant t
          LEFT JOIN whatsapp_configuracao c ON c.tenant_id = t.id
              WHERE t.is_active = TRUE AND t.excluido_em IS NULL
           ORDER BY LOWER(t.name), t.id',
        );

        return array_map(static fn (array $l): array => [
            'tenant_id' => (int) $l['tenant_id'],
            'nome' => (string) $l['nome'],
            'liberado' => (bool) $l['liberado'],
        ], $linhas);
    }

    public function salvar(ConfiguracaoDoWhatsapp $configuracao, bool $flush = false): void
    {
        $this->getEntityManager()->persist($configuracao);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }
}
