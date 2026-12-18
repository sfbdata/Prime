<?php

declare(strict_types=1);

namespace App\Whatsapp\Repository;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\DirecaoDaMensagem;
use App\Whatsapp\Enum\TipoDeMensagem;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MensagemDoWhatsapp>
 */
class MensagemDoWhatsappRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MensagemDoWhatsapp::class);
    }

    /**
     * As mensagens da conversa na ordem da transcrição (momento, depois id), só do escritório. Sem notas, as de direção
     * `nota` ficam de fora (exportação "Documento sem notas internas").
     *
     * @return list<MensagemDoWhatsapp>
     */
    public function daConversaEmOrdem(Tenant $tenant, ConversaDoWhatsapp $conversa, bool $comNotas): array
    {
        $qb = $this->createQueryBuilder('m')
            ->andWhere('m.tenant = :tenant')
            ->andWhere('m.conversa = :conversa')
            ->setParameter('tenant', $tenant)
            ->setParameter('conversa', $conversa)
            ->orderBy('m.momento', 'ASC')
            ->addOrderBy('m.id', 'ASC');
        if (!$comNotas) {
            $qb->andWhere('m.direcao <> :nota')->setParameter('nota', DirecaoDaMensagem::Nota);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * A mensagem pelo id da Meta, só se for do escritório: o `wamid` é único no banco, mas um aviso forjado de um
     * escritório não pode carimbar a mensagem de outro.
     */
    public function porWamid(Tenant $tenant, string $wamid): ?MensagemDoWhatsapp
    {
        return $this->findOneBy(['tenant' => $tenant, 'wamid' => $wamid]);
    }

    /**
     * Quantas conversas do escritório receberam modelo desde `$desde` (cada pessoa conta uma vez). É a conta do limite
     * de destinatários em 24 horas da Meta, que vale para a conversa aberta pelo escritório (§9 O2).
     */
    public function conversasComModeloDesde(Tenant $tenant, \DateTimeImmutable $desde): int
    {
        return (int) $this->createQueryBuilder('m')
            ->select('COUNT(DISTINCT IDENTITY(m.conversa))')
            ->andWhere('m.tenant = :tenant')
            ->andWhere('m.direcao = :saida')
            ->andWhere('m.tipo = :modelo')
            ->andWhere('m.momento >= :desde')
            ->setParameter('tenant', $tenant)
            ->setParameter('saida', DirecaoDaMensagem::Saida)
            ->setParameter('modelo', TipoDeMensagem::Modelo)
            ->setParameter('desde', $desde)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** Se a conversa já recebeu modelo desde `$desde`: um modelo a mais para ela não ocupa vaga nova no limite. */
    public function conversaRecebeuModeloDesde(ConversaDoWhatsapp $conversa, \DateTimeImmutable $desde): bool
    {
        return null !== $this->createQueryBuilder('m')
            ->select('m.id')
            ->andWhere('m.conversa = :conversa')
            ->andWhere('m.direcao = :saida')
            ->andWhere('m.tipo = :modelo')
            ->andWhere('m.momento >= :desde')
            ->setParameter('conversa', $conversa)
            ->setParameter('saida', DirecaoDaMensagem::Saida)
            ->setParameter('modelo', TipoDeMensagem::Modelo)
            ->setParameter('desde', $desde)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
