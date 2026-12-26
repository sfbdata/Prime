<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

/** Uma planilha CSV pronta para baixar: o nome do arquivo, o texto (com BOM, separador `;`) e quantas linhas de dados. */
final readonly class PlanilhaExportada
{
    public function __construct(
        public string $nomeDoArquivo,
        public string $conteudo,
        public int $linhas,
    ) {
    }
}
