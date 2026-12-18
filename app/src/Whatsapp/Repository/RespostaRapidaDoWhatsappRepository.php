<?php

declare(strict_types=1);

namespace App\Whatsapp\Repository;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\RespostaRapidaDoWhatsapp;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RespostaRapidaDoWhatsapp>
 */
class RespostaRapidaDoWhatsappRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RespostaRapidaDoWhatsapp::class);
    }

    /** A resposta pelo id, só se for do escritório. */
    public function doEscritorio(Tenant $tenant, int $id): ?RespostaRapidaDoWhatsapp
    {
        return $this->findOneBy(['id' => $id, 'tenant' => $tenant]);
    }

    public function peloAtalho(Tenant $tenant, string $atalho): ?RespostaRapidaDoWhatsapp
    {
        return $this->findOneBy(['tenant' => $tenant, 'atalho' => $atalho]);
    }

    /**
     * As respostas do escritório na ordem em que nasceram (as cinco padrão primeiro, na ordem do desenho). Sem
     * paginação: a lista do modal e do atalho `/` mostra todas.
     *
     * @return list<RespostaRapidaDoWhatsapp>
     */
    public function doEscritorioEmOrdem(Tenant $tenant): array
    {
        return $this->findBy(['tenant' => $tenant], ['id' => 'ASC']);
    }

    public function salvar(RespostaRapidaDoWhatsapp $resposta, bool $flush = false): void
    {
        $this->getEntityManager()->persist($resposta);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }

    public function remover(RespostaRapidaDoWhatsapp $resposta, bool $flush = false): void
    {
        $this->getEntityManager()->remove($resposta);
        if ($flush) {
            $this->getEntityManager()->flush();
        }
    }
}
