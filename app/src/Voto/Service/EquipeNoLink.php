<?php

declare(strict_types=1);

namespace App\Voto\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Repository\UserTenantRepository;

/**
 * Quem abre o link pessoal de uma unidade já logado no sistema (spec docs/specs/voto-presenca-1612.md, 6.4): pessoa com
 * vínculo ativo no escritório da assembleia, ou o Master, está conferindo o link, e não grava abertura nem presença.
 * Logado em outro escritório é um morador como outro qualquer. Fora do login o sistema não tem como saber.
 */
// Não-final: os testes de UseCase do Voto o substituem por mock.
class EquipeNoLink
{
    public function __construct(private readonly UserTenantRepository $vinculos)
    {
    }

    public function estaConferindo(?User $logado, Tenant $escritorio): bool
    {
        if (null === $logado) {
            return false;
        }

        return \in_array('ROLE_SUPER_ADMIN', $logado->getRoles(), true) || $this->vinculos->existeVinculoAtivo($logado, $escritorio);
    }
}
