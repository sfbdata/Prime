<?php

declare(strict_types=1);

namespace App\Whatsapp\Meta;

/** A resposta da Meta ao criar um modelo: o id e a primeira situação (quase sempre `PENDING`). */
final readonly class ModeloCriadoNaMeta
{
    public function __construct(
        public string $metaId,
        public string $situacao,
    ) {
    }
}
