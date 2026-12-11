<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

/**
 * A resposta da API 1 para um fato com assinatura válida (spec master-med 7.1): aceito, repetido ou recusado. Na
 * recusa leva o código do erro e o NOME do campo, nunca o valor.
 */
final class ResultadoDoRecebimento
{
    public const ACEITO = 'aceito';
    public const REPETIDO = 'repetido';
    public const RECUSADO = 'recusado';

    private function __construct(
        public readonly string $resultado,
        public readonly ?string $codigo = null,
        public readonly ?string $campo = null,
    ) {
    }

    public static function aceito(): self
    {
        return new self(self::ACEITO);
    }

    public static function repetido(): self
    {
        return new self(self::REPETIDO);
    }

    public static function recusado(string $codigo, string $campo): self
    {
        return new self(self::RECUSADO, $codigo, $campo);
    }

    public function foiRecusado(): bool
    {
        return $this->resultado === self::RECUSADO;
    }
}
