<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Tenant\Tenant;
use Doctrine\ORM\EntityManagerInterface;

/**
 * O próximo número de protocolo de atendimento do escritório no ano (`2026-000123`).
 *
 * Mesmo padrão da `NumeracaoDeMetas`: `pg_advisory_xact_lock(6202, tenant_id)` só segura até o fim da TRANSAÇÃO, por
 * isso quem chama tem de abrir uma. O próximo é o MAX(sequencia) do ano + 1: atendimento não é excluído (só sai com o
 * escritório inteiro), então o número nunca volta. SQL cru não passa pelo TenantFilter: o `tenant_id = ?` é o
 * isolamento.
 */
final readonly class NumeracaoDeAtendimentos
{
    /** Espaço de nomes da trava consultiva (6201 é a corrente da trilha do WhatsApp). */
    public const CLASSE_TRAVA = 6202;

    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function proxima(Tenant $tenant, int $ano): int
    {
        $conexao = $this->em->getConnection();
        if (!$conexao->isTransactionActive()) {
            throw new \LogicException('A numeração de atendimentos exige uma transação aberta: a trava só segura até o commit.');
        }
        $conexao->executeStatement('SELECT pg_advisory_xact_lock(?, ?)', [self::CLASSE_TRAVA, $tenant->getId()]);

        return 1 + (int) $conexao->fetchOne(
            'SELECT COALESCE(MAX(sequencia), 0) FROM whatsapp_atendimento WHERE tenant_id = ? AND ano = ?',
            [$tenant->getId(), $ano],
        );
    }
}
