<?php

declare(strict_types=1);

namespace App\Whatsapp\Repository;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Enum\SituacaoDaConexao;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ConexaoWhatsapp> */
class ConexaoWhatsappRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ConexaoWhatsapp::class);
    }

    public function doEscritorio(Tenant $tenant): ?ConexaoWhatsapp
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.tenant = :tenant')
            ->setParameter('tenant', $tenant)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * A conexão do número que a Meta citou no aviso (`entry.changes.value.metadata.phone_number_id`), de qualquer
     * escritório: o webhook não tem sessão nem filtro de tenant, e é este número que diz de quem é o aviso. Quem chama
     * confere o `waba_id` ({@see ConexaoWhatsapp::getWabaId()}) e se ela está conectada; desconhecida devolve null. A
     * linha desconectada, ou que recomeçou e guarda o número antigo, fica fora: o mesmo número pode ter ficado num
     * escritório e estar conectado em outro.
     */
    public function buscarPorPhoneNumberId(string $phoneNumberId): ?ConexaoWhatsapp
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.phoneNumberId = :id')
            ->andWhere('c.situacao IN (:ocupam)')
            ->setParameter('id', $phoneNumberId)
            ->setParameter('ocupam', [SituacaoDaConexao::Conectada->value, SituacaoDaConexao::Suspensa->value])
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * As conexões da conta da Meta (`waba_id`) que o aviso da conta citou (`entry.id`), de qualquer escritório: os
     * avisos de conta, limite e modelos não trazem o `phone_number_id`. Mesma razão do {@see self::buscarPorPhoneNumberId()}:
     * o webhook não tem sessão nem filtro de tenant, e o escritório sai da própria conexão.
     *
     * @return list<ConexaoWhatsapp>
     */
    public function daContaNaMeta(string $wabaId): array
    {
        /** @var list<ConexaoWhatsapp> $conexoes */
        $conexoes = $this->createQueryBuilder('c')
            ->andWhere('c.wabaId = :waba')
            ->setParameter('waba', $wabaId)
            ->orderBy('c.id')
            ->getQuery()
            ->getResult();

        return $conexoes;
    }

    /**
     * O número já é de OUTRO escritório? SQL direto, de propósito: o filtro de tenant da sessão esconderia a linha do
     * outro escritório, e a recusa só apareceria no flush, como violação do índice único. Sai só o sim ou não.
     * Só conexão conectada ou suspensa prende o número: a mesma condição do índice único parcial da M1.
     */
    public function phoneNumberIdEmUsoPorOutroEscritorio(string $phoneNumberId, Tenant $tenant): bool
    {
        return false !== $this->getEntityManager()->getConnection()->fetchOne(
            "SELECT 1 FROM whatsapp_conexao WHERE phone_number_id = ? AND tenant_id <> ? AND situacao IN ('conectada', 'suspensa')",
            [$phoneNumberId, (int) $tenant->getId()],
        );
    }

    /** A conta (WABA) já está ligada a OUTRO escritório? Mesmo motivo e mesma regra da consulta do número. */
    public function wabaIdEmUsoPorOutroEscritorio(string $wabaId, Tenant $tenant): bool
    {
        return false !== $this->getEntityManager()->getConnection()->fetchOne(
            "SELECT 1 FROM whatsapp_conexao WHERE waba_id = ? AND tenant_id <> ? AND situacao IN ('conectada', 'suspensa')",
            [$wabaId, (int) $tenant->getId()],
        );
    }

    /**
     * A conexão de um escritório QUALQUER, para o Master (plano B, spec whatsapp-api-oficial-1812, §2.2). O TenantFilter
     * do escritório em que o Master está é suspenso só durante a consulta. Quem chama já exigiu o Master.
     */
    public function doEscritorioParaOMaster(Tenant $tenant): ?ConexaoWhatsapp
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

    public function salvar(ConexaoWhatsapp $conexao, bool $flush = false): void
    {
        $this->getEntityManager()->persist($conexao);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }
}
