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
    /** A trava da fila de envio do escritório (`pg_advisory_xact_lock(classe, tenant)`). */
    public const CLASSE_TRAVA = 6203;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CampanhaDoWhatsapp::class);
    }

    public function doEscritorioPorId(Tenant $tenant, int $id): ?CampanhaDoWhatsapp
    {
        return $this->findOneBy(['tenant' => $tenant, 'id' => $id]);
    }

    /**
     * Trava a fila de envio do escritório até o fim da transação: criar e iniciar campanha passam por aqui, para o
     * escritório ter um envio por vez mesmo com duas requisições ao mesmo tempo. Exige transação aberta.
     */
    public function travarAFilaDoEscritorio(Tenant $tenant): void
    {
        $conexao = $this->getEntityManager()->getConnection();
        if (!$conexao->isTransactionActive()) {
            throw new \LogicException('A fila de envio do WhatsApp só é travada dentro de uma transação.');
        }
        $conexao->executeStatement('SELECT pg_advisory_xact_lock(?, ?)', [self::CLASSE_TRAVA, $tenant->getId()]);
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

    /**
     * A que ainda não terminou: agendada, enviando ou pausada. O escritório tem uma por vez (criar recusa outra), e a
     * aba Envios mostra esta na barra da fila, com Cancelar.
     */
    public function pendenteDoEscritorio(Tenant $tenant): ?CampanhaDoWhatsapp
    {
        return $this->findOneBy(
            ['tenant' => $tenant, 'situacao' => [SituacaoDaCampanha::Agendada, SituacaoDaCampanha::Enviando, SituacaoDaCampanha::Pausada]],
            ['id' => 'ASC'],
        );
    }

    /** @return list<CampanhaDoWhatsapp> as mais recentes primeiro */
    public function doEscritorio(Tenant $tenant, int $limite = 50): array
    {
        return $this->findBy(['tenant' => $tenant], ['criadaEm' => 'DESC', 'id' => 'DESC'], $limite);
    }
}
