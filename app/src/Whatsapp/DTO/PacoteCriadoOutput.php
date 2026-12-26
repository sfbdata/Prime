<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

/** O pacote criado: o link enviado ao contato, até quando vale e a mensagem que o levou (na fila de envio). */
final readonly class PacoteCriadoOutput
{
    public function __construct(
        public string $url,
        public \DateTimeImmutable $expiraEm,
        public int $mensagemId,
    ) {
    }
}
