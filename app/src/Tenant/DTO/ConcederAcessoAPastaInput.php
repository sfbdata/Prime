<?php

declare(strict_types=1);

namespace App\Tenant\DTO;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;

/**
 * Conceder acesso a uma pasta pela aba Acessos da edição do colaborador (spec editar-colaborador-desenho-20 §7, D5).
 * Quem pode conceder o controller já conferiu; aqui vão só o escritório, as duas pessoas, a pasta e as permissões.
 */
final readonly class ConcederAcessoAPastaInput
{
    public function __construct(
        public Tenant $tenant,
        public User $concedente,
        public User $colaborador,
        public int $pastaId,
        public bool $podeVer,
        public bool $podeEditar,
        public bool $podeExcluir,
    ) {
    }

    public function temAlgumaPermissao(): bool
    {
        return $this->podeVer || $this->podeEditar || $this->podeExcluir;
    }
}
