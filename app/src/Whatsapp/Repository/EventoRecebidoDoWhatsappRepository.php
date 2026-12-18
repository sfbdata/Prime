<?php

declare(strict_types=1);

namespace App\Whatsapp\Repository;

use App\Whatsapp\Entity\EventoRecebidoDoWhatsapp;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<EventoRecebidoDoWhatsapp>
 */
class EventoRecebidoDoWhatsappRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EventoRecebidoDoWhatsapp::class);
    }

    /**
     * Grava o id do aviso se ele ainda não foi visto e diz se foi agora: falso = reenvio, não faça nada. A unicidade
     * é do banco (`ON CONFLICT DO NOTHING`), então dois workers com o mesmo aviso não passam os dois.
     */
    public function registrarSeNovo(string $idEvento, ?int $tenantId, \DateTimeImmutable $agora): bool
    {
        $gravadas = $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO whatsapp_evento_recebido (tenant_id, id_evento, recebido_em) VALUES (?, ?, ?)
             ON CONFLICT (id_evento) DO NOTHING',
            [$tenantId, mb_substr($idEvento, 0, 160), $agora->format('Y-m-d H:i:s')],
        );

        return 1 === $gravadas;
    }

    /** Apaga os ids com mais de `$dias` dias: a Meta só reenvia por 7. Devolve quantos saíram. */
    public function limparAntigos(\DateTimeImmutable $agora, int $dias = 30): int
    {
        return $this->getEntityManager()->getConnection()->executeStatement(
            'DELETE FROM whatsapp_evento_recebido WHERE recebido_em < ?',
            [$agora->modify(\sprintf('-%d days', $dias))->format('Y-m-d H:i:s')],
        );
    }
}
