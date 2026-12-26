<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Whatsapp\Entity\EtiquetaDoWhatsapp;

/** Uma etiqueta do escritório, para o modal "Etiquetas da conversa" e o filtro da lista. */
final readonly class EtiquetaOutput
{
    public function __construct(
        public int $id,
        public string $nome,
    ) {
    }

    public static function daEtiqueta(EtiquetaDoWhatsapp $etiqueta): self
    {
        return new self((int) $etiqueta->getId(), $etiqueta->getNome());
    }

    /** @return array{id: int, nome: string} */
    public function paraJson(): array
    {
        return ['id' => $this->id, 'nome' => $this->nome];
    }
}
