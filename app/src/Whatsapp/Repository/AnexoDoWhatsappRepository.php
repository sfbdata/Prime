<?php

declare(strict_types=1);

namespace App\Whatsapp\Repository;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\SituacaoDoAnexo;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Consultas dos anexos para a exportação e o pacote (PR 2.6). Sempre pelo escritório E pela conversa: o id de anexo
 * que vem do pedido nunca alcança o arquivo de outra conversa.
 *
 * @extends ServiceEntityRepository<AnexoDoWhatsapp>
 */
class AnexoDoWhatsappRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AnexoDoWhatsapp::class);
    }

    /**
     * Os anexos das mensagens, agrupados pelo id da mensagem e em ordem de id.
     *
     * @param list<MensagemDoWhatsapp> $mensagens
     *
     * @return array<int, list<AnexoDoWhatsapp>>
     */
    public function dasMensagens(Tenant $tenant, array $mensagens): array
    {
        if ([] === $mensagens) {
            return [];
        }
        $anexos = $this->createQueryBuilder('a')
            ->andWhere('a.tenant = :tenant')
            ->andWhere('a.mensagem IN (:mensagens)')
            ->setParameter('tenant', $tenant)
            ->setParameter('mensagens', $mensagens)
            ->orderBy('a.id', 'ASC')
            ->getQuery()
            ->getResult();

        $porMensagem = [];
        foreach ($anexos as $anexo) {
            $porMensagem[(int) $anexo->getMensagem()->getId()][] = $anexo;
        }

        return $porMensagem;
    }

    /**
     * Os anexos `disponivel` entre os ids pedidos, só os da conversa e do escritório, em ordem de id.
     *
     * @param list<int> $ids
     *
     * @return list<AnexoDoWhatsapp>
     */
    public function disponiveisDaConversa(Tenant $tenant, ConversaDoWhatsapp $conversa, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        return $this->createQueryBuilder('a')
            ->innerJoin('a.mensagem', 'm')
            ->andWhere('a.tenant = :tenant')
            ->andWhere('m.tenant = :tenant')
            ->andWhere('m.conversa = :conversa')
            ->andWhere('a.id IN (:ids)')
            ->andWhere('a.situacao = :disponivel')
            ->setParameter('tenant', $tenant)
            ->setParameter('conversa', $conversa)
            ->setParameter('ids', $ids)
            ->setParameter('disponivel', SituacaoDoAnexo::Disponivel)
            ->orderBy('a.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
