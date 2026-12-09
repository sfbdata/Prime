<?php

declare(strict_types=1);

namespace App\Voto\DTO;

/** O PDF do comprovante para baixar: nome do arquivo (o código BJV) e o conteúdo. */
final readonly class ArquivoDoComprovanteOutput
{
    public function __construct(
        public string $nome,
        public string $conteudo,
    ) {
    }
}
