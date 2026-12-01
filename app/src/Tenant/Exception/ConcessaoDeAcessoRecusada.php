<?php

declare(strict_types=1);

namespace App\Tenant\Exception;

/**
 * Recusa do "Conceder acesso a uma pasta" (spec editar-colaborador-desenho-20 §7): nenhuma permissão marcada, ou a
 * pasta fora do alcance de quem concede (outro escritório, excluída, fora do cadeado ou do escopo).
 */
final class ConcessaoDeAcessoRecusada extends \DomainException
{
    private function __construct(string $mensagem, public readonly bool $pastaForaDoAlcance)
    {
        parent::__construct($mensagem);
    }

    public static function semPermissao(): self
    {
        return new self('Nenhuma permissão marcada.', false);
    }

    public static function pastaForaDoAlcance(): self
    {
        return new self('Pasta fora do alcance.', true);
    }
}
