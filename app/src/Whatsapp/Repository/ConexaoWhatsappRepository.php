<?php

declare(strict_types=1);

namespace App\Whatsapp\Repository;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ConexaoWhatsapp;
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
     * confere o `waba_id` ({@see ConexaoWhatsapp::getWabaId()}) e se ela está conectada; desconhecida devolve null.
     */
    public function buscarPorPhoneNumberId(string $phoneNumberId): ?ConexaoWhatsapp
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.phoneNumberId = :id')
            ->setParameter('id', $phoneNumberId)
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

    public function salvar(ConexaoWhatsapp $conexao, bool $flush = false): void
    {
        $this->getEntityManager()->persist($conexao);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }
}
