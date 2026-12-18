<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

/**
 * O que o primário preenche na aba Envios (desenho 22): o modelo aprovado, um valor para cada variável (`{nome}` vira
 * o nome de cada contato) e, se for agendar, quando. O público, por enquanto, é "Todos os contatos" (a etiqueta entra
 * com o PR 2.3).
 */
final readonly class CampanhaInput
{
    /** @param list<string> $valores um para cada variável `{{n}}` do corpo, na ordem */
    public function __construct(
        public int $modeloId,
        public array $valores = [],
        public ?\DateTimeImmutable $agendadaPara = null,
    ) {
    }
}
