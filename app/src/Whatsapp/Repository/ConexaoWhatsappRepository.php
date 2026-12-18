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

    public function salvar(ConexaoWhatsapp $conexao, bool $flush = false): void
    {
        $this->getEntityManager()->persist($conexao);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }
}
