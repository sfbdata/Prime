<?php

declare(strict_types=1);

namespace App\Profile\DTO;

/**
 * Admissão, início do contrato e CNPJ vindos da ficha do colaborador. Cada campo traz a marca de "foi enviado":
 * o que não está na tela (não cabe ao tipo de vínculo) ou não veio na requisição não é gravado nem apagado.
 */
final class ContratoPelaFichaInput
{
    public function __construct(
        public readonly bool $enviouAdmissao = false,
        public readonly ?\DateTimeImmutable $dataAdmissao = null,
        public readonly bool $enviouContratoInicio = false,
        public readonly ?\DateTimeImmutable $contratoInicio = null,
        public readonly bool $enviouCnpj = false,
        public readonly ?string $cnpj = null,
    ) {
    }
}
