<?php

declare(strict_types=1);

namespace App\Legal\DTO;

/** O que o cookies.js manda ao gravar a escolha. Vem do navegador: o UseCase confere tudo. */
final class RegistrarConsentimentoInput
{
    public function __construct(
        public readonly mixed $escolha,
        public readonly mixed $funcionalidade,
        public readonly mixed $desempenho,
        public readonly mixed $publicidade,
        public readonly mixed $versao = null,
    ) {
    }

    /** @param array<mixed> $corpo */
    public static function doCorpo(array $corpo): self
    {
        return new self($corpo['escolha'] ?? null, $corpo['funcionalidade'] ?? null, $corpo['desempenho'] ?? null, $corpo['publicidade'] ?? null, $corpo['versao'] ?? null);
    }
}
