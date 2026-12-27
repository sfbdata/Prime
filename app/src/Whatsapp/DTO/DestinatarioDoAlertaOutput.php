<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

/**
 * Um cliente na lista "Escolher quem recebe o alerta" (F122). `telefone` nulo: contato só com o identificador da Meta
 * (BSUID), que recebe do mesmo jeito.
 */
final readonly class DestinatarioDoAlertaOutput
{
    public function __construct(
        public int $id,
        public string $nome,
        public ?string $telefone,
    ) {
    }

    /** @return array{id: int, nome: string, telefone: ?string} */
    public function paraJson(): array
    {
        return ['id' => $this->id, 'nome' => $this->nome, 'telefone' => $this->telefone];
    }
}
