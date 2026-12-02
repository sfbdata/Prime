<?php

declare(strict_types=1);

namespace App\Ponto\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\Entity\CadastroFacialDoPonto;
use App\Ponto\Exception\CadastroFacialRecusadoException;
use App\Service\PermissionChecker;

/**
 * A porta dos casos de uso do cadastro facial (M19.1): a pessoa precisa do módulo do ponto no escritório da sessão, e a
 * facial precisa valer nele (Global do Master E Escritório, {@see FuncoesDoPonto::vale()}). Quem chama passa sempre a
 * PRÓPRIA pessoa da sessão: não há caminho para mexer no cadastro de outra pessoa nem de outro escritório.
 */
final class AcessoAoCadastroFacial
{
    /** Falhas seguidas na conferência a partir das quais a tela oferece "Registrar sem facial" (P2). */
    public const FALHAS_PARA_REGISTRAR_SEM_FACIAL = 3;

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

    /**
     * PONTO ÚNICO de "o botão facial aparece na batida para esta pessoa?" (M19.1, spec seção 5), sem olhar o que vale
     * no escritório (isso é de {@see FacialNaTelaDoPonto}). A pessoa que recusou nunca vê o botão (P77).
     *
     * No PR 3 só a captura do cadastro existe: quem já tem o template NÃO vê o botão (a batida segue pelo sistema). O PR 4
     * traz a conferência do rosto na batida e troca ESTA regra para também oferecer o botão a quem tem o template.
     */
    public static function oferecerNaBatida(?CadastroFacialDoPonto $cadastro): bool
    {
        return $cadastro === null || ($cadastro->estaAutorizado() && !$cadastro->temTemplate());
    }

    /** "Registrar sem facial" (P2): depois de {@see self::FALHAS_PARA_REGISTRAR_SEM_FACIAL} falhas seguidas ou mais. */
    public static function podeRegistrarSemFacial(int $falhasSeguidas): bool
    {
        return $falhasSeguidas >= self::FALHAS_PARA_REGISTRAR_SEM_FACIAL;
    }
}
