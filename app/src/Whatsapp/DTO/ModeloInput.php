<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Whatsapp\Enum\CategoriaDoModelo;

/** O que o primário preenche para criar ou editar um modelo (B8). Na edição, o nome e o idioma não mudam. */
final readonly class ModeloInput
{
    /** @param list<string> $exemplos um para cada variável `{{n}}`, na ordem */
    public function __construct(
        public string $nome,
        public string $idioma,
        public CategoriaDoModelo $categoria,
        public string $corpo,
        public array $exemplos = [],
    ) {
    }
}
