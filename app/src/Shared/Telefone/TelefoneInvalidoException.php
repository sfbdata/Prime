<?php

declare(strict_types=1);

namespace App\Shared\Telefone;

/**
 * O texto não vira um telefone com certeza. O `motivo` é um código estável (para teste, log e tradução); a mensagem é
 * só para o log, nunca para a tela.
 */
final class TelefoneInvalidoException extends \InvalidArgumentException
{
    public const VAZIO = 'vazio';
    public const QUANTIDADE_DE_DIGITOS = 'quantidade_de_digitos';
    public const SEM_DDD = 'sem_ddd';
    public const DDD_INEXISTENTE = 'ddd_inexistente';
    public const NUMERO_INEXISTENTE = 'numero_inexistente';
    public const INTERNACIONAL_INVALIDO = 'internacional_invalido';
    public const MAIS_DE_UM_NUMERO = 'mais_de_um_numero';
    public const NUMERO_DE_SERVICO = 'numero_de_servico';

    private function __construct(public readonly string $motivo, string $mensagem)
    {
        parent::__construct($mensagem);
    }

    public static function por(string $motivo, string $mensagem): self
    {
        return new self($motivo, $mensagem);
    }
}
