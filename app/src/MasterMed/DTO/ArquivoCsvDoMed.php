<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

/** Um CSV pronto para baixar: o nome do arquivo e o conteúdo (UTF-8 com BOM, `;`). */
final readonly class ArquivoCsvDoMed
{
    public function __construct(public string $nomeDoArquivo, public string $conteudo)
    {
    }
}
