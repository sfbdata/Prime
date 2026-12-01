<?php

declare(strict_types=1);

namespace App\Recompensa\Service;

use App\Entity\Audit\AuditLog;
use App\Entity\Auth\User;
use App\Recompensa\Entity\LancamentoDeRecompensa;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A linha no `audit_log` de cada aviso que o Master manda pelo extrato de recompensas (F7): um aviso em massa vira UMA
 * linha com a contagem (nunca um e-mail por linha de trilha). Sai no escopo de plataforma (sem escritório). Sem `final`
 * para os testes de UseCase a dublarem.
 */
class AuditoriaDeAvisosDeRecompensa
{
    /** Ações do `audit_log` (a coluna tem 10 caracteres). */
    public const AVISO_EM_MASSA = 'rcp_aviso';
    public const EXTRATO_POR_EMAIL = 'rcp_extr';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly EscopoDeAuditoriaDePlataforma $escopoDePlataforma,
    ) {
    }

    /** @param array<string, mixed> $mudancas */
    public function registrar(string $acao, ?string $entidadeId, array $mudancas, ?User $master): void
    {
        $this->escopoDePlataforma->executar(function () use ($acao, $entidadeId, $mudancas, $master): void {
            $this->em->persist((new AuditLog())
                ->setAction($acao)
                ->setEntityClass(LancamentoDeRecompensa::class)
                ->setEntityId($entidadeId)
                ->setActorUserId($master?->getId())
                ->setActorEmail($master?->getEmail())
                ->setChanges($mudancas));
            $this->em->flush();
        });
    }
}
