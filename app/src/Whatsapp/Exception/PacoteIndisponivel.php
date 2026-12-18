<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/**
 * O link do pacote não leva a nada: não existe (404) ou expirou, ou nenhum arquivo do pacote continua disponível (410).
 * A página pública não diz mais que isso.
 */
final class PacoteIndisponivel extends \RuntimeException
{
    private function __construct(public readonly bool $expirado)
    {
        parent::__construct($expirado ? 'Pacote expirado.' : 'Pacote não encontrado.');
    }

    public static function naoEncontrado(): self
    {
        return new self(false);
    }

    public static function expirado(): self
    {
        return new self(true);
    }
}
