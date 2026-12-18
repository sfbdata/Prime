<?php

declare(strict_types=1);

namespace App\Whatsapp\Repository;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ConversaDoWhatsapp>
 */
class ConversaDoWhatsappRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ConversaDoWhatsapp::class);
    }

    /** A conversa do contato (uma só por contato; o contato já é do escritório certo). */
    public function doContato(ContatoDoWhatsapp $contato): ?ConversaDoWhatsapp
    {
        return $this->findOneBy(['contato' => $contato, 'tenant' => $contato->getTenant()]);
    }

    /** A conversa pelo id, só se for do escritório (o filtro de tenant não basta no worker). */
    public function doEscritorio(Tenant $tenant, int $id): ?ConversaDoWhatsapp
    {
        return $this->findOneBy(['id' => $id, 'tenant' => $tenant]);
    }

    /**
     * A consulta da lista da central: conversas do escritório não arquivadas, com o contato e o responsável, fixadas
     * primeiro e depois a última mensagem mais recente. Quem chama aplica a visibilidade (B4) antes de executar.
     */
    public function consultaDaCentral(Tenant $tenant): QueryBuilder
    {
        return $this->createQueryBuilder('c')
            ->join('c.contato', 'contato')->addSelect('contato')
            ->leftJoin('c.responsavel', 'responsavel')->addSelect('responsavel')
            ->andWhere('c.tenant = :tenant')
            ->andWhere('c.arquivada = false')
            ->setParameter('tenant', $tenant)
            ->orderBy('c.fixada', 'DESC')
            ->addOrderBy('c.ultimaMensagemEm', 'DESC')
            ->addOrderBy('c.id', 'DESC');
    }
}
