<?php

declare(strict_types=1);

namespace App\Tenant\Service;

use App\Entity\Audit\AuditLog;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Repository\AuditLogRepository;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * O que a ficha do colaborador grava à mão no `audit_log` do escritório da ficha: quem alterou, de quem, quando e quais
 * campos. Só o NOME do campo, no formato que as telas já leem (`diff.changes`): senha, CPF e CTPS nunca vão para lá.
 * A ação não é `update`, então a linha não se desfaz. Só persiste: o `flush` é de quem chama.
 */
final class HistoricoDaFicha
{
    /** Ações do `audit_log` (a coluna tem 10 caracteres). O rótulo de cada uma está em `auditoria.ficha`. */
    public const SENHA = 'senha';
    public const DADOS_PESSOAIS = 'dados';

    public function __construct(
        private readonly AuditLogRepository $auditoria,
        private readonly RequestStack $requestStack,
    ) {
    }

    /** @param non-empty-list<string> $campos */
    public function registrar(string $acao, User $ator, User $alvo, Tenant $tenant, array $campos): void
    {
        $requisicao = $this->requestStack->getCurrentRequest();
        $this->auditoria->registrar((new AuditLog())
            ->setAction($acao)
            ->setEntityClass(User::class)
            ->setEntityId((string) $alvo->getId())
            ->setTenantId($tenant->getId())
            ->setActorUserId($ator->getId())
            ->setActorEmail($ator->getEmail())
            ->setIpAddress($requisicao?->getClientIp())
            ->setRoute($requisicao?->attributes->getString('_route'))
            ->setChanges(['diff' => ['changes' => array_fill_keys($campos, [])]]));
    }
}
