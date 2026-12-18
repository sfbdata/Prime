<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

/**
 * Uma linha útil da planilha de contatos, como veio (o telefone ainda sem normalizar). `numero` é a linha no arquivo,
 * contando o cabeçalho, para a tela dizer "linha 7: telefone inválido".
 */
final readonly class LinhaDaPlanilhaDeContatos
{
    public function __construct(
        public int $numero,
        public ?string $nome,
        public string $telefone,
        public bool $temEtiqueta,
        public bool $consentimento,
        public ?string $origem,
    ) {
    }
}
