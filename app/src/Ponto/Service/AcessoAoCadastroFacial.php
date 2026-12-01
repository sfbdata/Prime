<?php

declare(strict_types=1);

namespace App\Ponto\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\Exception\CadastroFacialRecusadoException;
use App\Service\PermissionChecker;

/**
 * A porta dos casos de uso do cadastro facial (M19.1): a pessoa precisa do módulo do ponto no escritório da sessão, e a
 * facial precisa valer nele (Global do Master E Escritório, {@see FuncoesDoPonto::vale()}). Quem chama passa sempre a
 * PRÓPRIA pessoa da sessão: não há caminho para mexer no cadastro de outra pessoa nem de outro escritório.
 */
final class AcessoAoCadastroFacial
{
    public function __construct(
        private readonly PermissionChecker $permissoes,
        private readonly FuncoesDoPonto $funcoes,
    ) {
    }

    /** @throws CadastroFacialRecusadoException sem o módulo do ponto, ou com a facial desligada */
    public function exigir(User $pessoa, Tenant $escritorio): void
    {
        if (!$this->permissoes->canAccessModule($pessoa, $escritorio, 'ponto')) {
            throw CadastroFacialRecusadoException::semModulo();
        }
        if (!$this->funcoes->vale(FuncoesDoPonto::FACIAL, $escritorio)) {
            throw CadastroFacialRecusadoException::desligada();
        }
    }
}
