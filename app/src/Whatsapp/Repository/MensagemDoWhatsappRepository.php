<?php

declare(strict_types=1);

namespace App\Whatsapp\Repository;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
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
     * A mensagem pelo id da Meta, só se for do escritório: o `wamid` é único no banco, mas um aviso forjado de um
     * escritório não pode carimbar a mensagem de outro.
     */
    public function porWamid(Tenant $tenant, string $wamid): ?MensagemDoWhatsapp
    {
        return $this->findOneBy(['tenant' => $tenant, 'wamid' => $wamid]);
    }
}
