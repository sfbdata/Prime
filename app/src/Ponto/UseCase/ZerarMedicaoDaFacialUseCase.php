<?php

declare(strict_types=1);

namespace App\Ponto\UseCase;

use App\Entity\Audit\AuditLog;
use App\Entity\Auth\User;
use App\Ponto\Entity\CadastroFacialDoPonto;
use App\Ponto\Repository\MedicaoDaFacialRepository;
use App\Repository\AuditLogRepository;

/**
 * Zera os contadores da facial para medir de novo (M19.1, spec facial-sem-fornecedor-m19-1, seção 7; PR 5), por exemplo
 * depois de mudar o limiar.
 *
 * Quem: só o Master, em Configurações globais (o controller exige ROLE_SUPER_ADMIN). Fluxo: zera as tentativas e as
 * falhas de todos os escritórios e grava UMA linha no `audit_log`, sem escritório (ato de plataforma), com quem zerou e
 * quantos cadastros, na mesma transação. Nada a zerar: nada grava, nem a trilha.
 * Não muda: o cadastro, o template, a autorização e as falhas seguidas (P2).
 */
final class ZerarMedicaoDaFacialUseCase
{
    /** A ação do `audit_log` (a coluna tem 10 caracteres). */
    public const ACAO = 'fac_zerar';

    public function __construct(
        private readonly MedicaoDaFacialRepository $medicao,
        private readonly AuditLogRepository $auditoria,
    ) {
    }

    /** @return int quantos cadastros foram zerados */
    public function executar(User $master): int
    {
        return $this->medicao->emTransacao(function () use ($master): int {
            $zerados = $this->medicao->zerar();
            if ($zerados > 0) {
                $this->auditoria->registrar((new AuditLog())
                    ->setAction(self::ACAO)
                    ->setEntityClass(CadastroFacialDoPonto::class)
                    ->setActorUserId($master->getId())
                    ->setActorEmail($master->getEmail())
                    ->setChanges(['cadastros' => $zerados]));
            }

            return $zerados;
        });
    }
}
