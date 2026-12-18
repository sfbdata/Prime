<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Whatsapp\Entity\RespostaRapidaDoWhatsapp;

/** Uma resposta rápida, para o modal "Respostas rápidas" e a lista do atalho `/` na caixa de texto. */
final readonly class RespostaRapidaOutput
{
    public function __construct(
        public int $id,
        public string $atalho,
        public string $titulo,
        public string $texto,
    ) {
    }

    public static function daResposta(RespostaRapidaDoWhatsapp $resposta): self
    {
        return new self((int) $resposta->getId(), $resposta->getAtalho(), $resposta->getTitulo(), $resposta->getTexto());
    }

    /** @return array{id: int, atalho: string, titulo: string, texto: string} */
    public function paraJson(): array
    {
        return ['id' => $this->id, 'atalho' => $this->atalho, 'titulo' => $this->titulo, 'texto' => $this->texto];
    }
}
