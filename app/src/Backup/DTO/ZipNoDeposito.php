<?php

declare(strict_types=1);

namespace App\Backup\DTO;

/** Um ZIP de backup que está no depósito remoto (R2), com o que a entrega precisa para responder sem perguntar de novo. */
final readonly class ZipNoDeposito
{
    public function __construct(
        public string $chave,
        public int $tamanhoBytes,
        public string $sha256,
    ) {
    }
}
