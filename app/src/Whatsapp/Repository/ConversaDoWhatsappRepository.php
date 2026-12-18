<?php

declare(strict_types=1);

namespace App\Whatsapp\Repository;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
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
}
