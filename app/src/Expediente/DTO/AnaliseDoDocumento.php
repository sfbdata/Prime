<?php

declare(strict_types=1);

namespace App\Expediente\DTO;

use App\Cliente\Entity\Cliente;

/**
 * O que a Nova Pasta sabe de um CPF ou CNPJ digitado (M1, cliente novo pelo documento): o tipo, se os dígitos conferem e o
 * cadastro do escritório que já tem esse documento (e se a pessoa o vê). Vive só no servidor: o documento inteiro nunca volta
 * ao navegador.
 */
final readonly class AnaliseDoDocumento
{
    public function __construct(
        public string $tipo,
        public string $digitos,
        public bool $valido,
        public ?Cliente $existente = null,
        public bool $existenteVisivel = false,
    ) {
    }

    /** "CPF 000.000.000-00" ou "CNPJ 00.000.000/0000-00" (vazio quando o documento não é válido). */
    public function rotulo(): string
    {
        if (!$this->valido) {
            return '';
        }
        $d = $this->digitos;

        return $this->tipo . ' ' . ($this->tipo === 'CPF'
            ? substr($d, 0, 3) . '.' . substr($d, 3, 3) . '.' . substr($d, 6, 3) . '-' . substr($d, 9, 2)
            : substr($d, 0, 2) . '.' . substr($d, 2, 3) . '.' . substr($d, 5, 3) . '/' . substr($d, 8, 4) . '-' . substr($d, 12, 2));
    }
}
