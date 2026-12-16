<?php

declare(strict_types=1);

namespace App\Integracao\DTO;

use App\Shared\Armazenamento\ChaveDeArquivo;

/** O arquivo já liberado para o FinBlue: a chave no armazenamento, o nome do download e os ids que vão à auditoria. */
final class ArquivoParaOFinblue
{
    public function __construct(
        public readonly ChaveDeArquivo $chave,
        public readonly string $nome,
        public readonly int $documentoId,
        public readonly int $pastaId,
    ) {
    }
}
