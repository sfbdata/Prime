<?php

declare(strict_types=1);

namespace App\Expediente\DTO;

/**
 * Como a Nova Pasta liga o cliente da pasta nova: um cadastro que já existe (`clienteId`), um cadastro a criar pelo
 * documento (`documentoNovo`, só dígitos) ou nenhum (como sempre: só o nome digitado).
 */
final readonly class ClienteResolvidoDaNovaPasta
{
    public function __construct(
        public ?int $clienteId = null,
        public ?string $nomeCliente = null,
        public ?string $documentoNovo = null,
        public ?string $clienteNovo = null,
        public bool $vinculado = false,
    ) {
    }
}
