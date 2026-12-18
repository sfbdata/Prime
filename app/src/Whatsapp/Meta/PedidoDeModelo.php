<?php

declare(strict_types=1);

namespace App\Whatsapp\Meta;

/**
 * O que o BlueJus manda à Meta para criar ou editar um modelo (B8): só o corpo, com um exemplo para cada variável
 * `{{n}}` (a Meta recusa o modelo com variável sem exemplo).
 */
final readonly class PedidoDeModelo
{
    /** @param list<string> $exemplos */
    public function __construct(
        public string $nome,
        public string $idioma,
        public string $categoria,
        public string $corpo,
        public array $exemplos,
    ) {
    }

    /**
     * Os componentes no formato da Graph API.
     *
     * @return list<array<string, mixed>>
     */
    public function componentes(): array
    {
        $corpo = ['type' => 'BODY', 'text' => $this->corpo];
        if ([] !== $this->exemplos) {
            $corpo['example'] = ['body_text' => [$this->exemplos]];
        }

        return [$corpo];
    }
}
