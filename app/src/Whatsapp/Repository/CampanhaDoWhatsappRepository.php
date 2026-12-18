<?php

declare(strict_types=1);

namespace App\Whatsapp\Repository;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\CampanhaDoWhatsapp;
use App\Whatsapp\Enum\SituacaoDaCampanha;
use Doctrine\DBAL\LockMode;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * As campanhas de envio em massa. O escritório vai explícito em toda consulta; o worker da fila busca só por id e
 * confere o escritório pela própria campanha.
 *
 * @extends ServiceEntityRepository<CampanhaDoWhatsapp>
 */
class CampanhaDoWhatsappRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CampanhaDoWhatsapp::class);
    }

    public function doEscritorioPorId(Tenant $tenant, int $id): ?CampanhaDoWhatsapp
    {
        return $this->findOneBy(['tenant' => $tenant, 'id' => $id]);
    }

    /** Para o worker: a campanha travada até o fim da transação (o agendamento pode chegar duas vezes). */
    public function travada(int $id): ?CampanhaDoWhatsapp
    {
        return $this->find($id, LockMode::PESSIMISTIC_WRITE);
    }

    /** A que está enviando ou pausada: o escritório tem uma fila por vez. */
    public function ativaDoEscritorio(Tenant $tenant): ?CampanhaDoWhatsapp
    {
        return $this->findOneBy(['tenant' => $tenant, 'situacao' => [SituacaoDaCampanha::Enviando, SituacaoDaCampanha::Pausada]]);
    }

    /** @return list<CampanhaDoWhatsapp> as mais recentes primeiro */
    public function doEscritorio(Tenant $tenant, int $limite = 50): array
    {
        return $this->findBy(['tenant' => $tenant], ['criadaEm' => 'DESC', 'id' => 'DESC'], $limite);
    }
}
