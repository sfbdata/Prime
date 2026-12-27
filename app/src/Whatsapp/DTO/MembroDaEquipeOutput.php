<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Entity\Auth\User;

/** Quem pode receber a conversa no modal "Transferir atendimento": só o id e o nome. */
final readonly class MembroDaEquipeOutput
{
    public function __construct(
        public int $id,
        public string $nome,
    ) {
    }

    public static function doUsuario(User $usuario): self
    {
        return new self((int) $usuario->getId(), (string) ($usuario->getFullName() ?? $usuario->getEmail()));
    }

    /** @return array{id: int, nome: string} */
    public function paraJson(): array
    {
        return ['id' => $this->id, 'nome' => $this->nome];
    }
}
