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

    /**
     * Os ids das conversas não lidas do escritório (alias `$c`), para quem chama restringir à visibilidade da pessoa
     * ({@see \App\Whatsapp\Service\VisibilidadeDasConversas::restringir()}) antes de executar (PR 2.3).
     */
    public function consultaDasNaoLidas(Tenant $tenant, string $c): QueryBuilder
    {
        return $this->createQueryBuilder($c)
            ->select($c . '.id')
            ->andWhere($c . '.tenant = :tenant')
            ->andWhere($c . '.lida = false')
            ->setParameter('tenant', $tenant);
    }

    /**
     * Marca como lidas as conversas da lista, só se forem do escritório. Devolve quantas mudaram.
     *
     * @param list<int> $ids
     */
    public function marcarLidas(Tenant $tenant, array $ids): int
    {
        if ([] === $ids) {
            return 0;
        }

        return (int) $this->getEntityManager()->createQueryBuilder()
            ->update(ConversaDoWhatsapp::class, 'c')
            ->set('c.lida', 'true')
            ->andWhere('c.tenant = :tenant')
            ->andWhere('c.id IN (:ids)')
            ->andWhere('c.lida = false')
            ->setParameter('tenant', $tenant)
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute();
    }

    /** A conversa pelo id, só se for do escritório (o filtro de tenant não basta no worker). */
    public function doEscritorio(Tenant $tenant, int $id): ?ConversaDoWhatsapp
    {
        return $this->findOneBy(['id' => $id, 'tenant' => $tenant]);
    }

    /**
     * A consulta da lista da central: conversas do escritório, com o contato, o responsável e as etiquetas, fixadas
     * primeiro e depois a última mensagem mais recente. As arquivadas só entram com `$comArquivadas` ("Mostrar
     * arquivadas" da engrenagem, PR 2.3). Quem chama aplica a visibilidade (B4) antes de executar.
     */
    public function consultaDaCentral(Tenant $tenant, bool $comArquivadas = false): QueryBuilder
    {
        $qb = $this->createQueryBuilder('c')
            ->join('c.contato', 'contato')->addSelect('contato')
            ->leftJoin('c.responsavel', 'responsavel')->addSelect('responsavel')
            ->leftJoin('c.etiquetas', 'etiqueta')->addSelect('etiqueta')
            ->andWhere('c.tenant = :tenant')
            ->setParameter('tenant', $tenant)
            ->orderBy('c.fixada', 'DESC')
            ->addOrderBy('c.ultimaMensagemEm', 'DESC')
            ->addOrderBy('c.id', 'DESC');
        if (!$comArquivadas) {
            $qb->andWhere('c.arquivada = false');
        }

        return $qb;
    }
}
