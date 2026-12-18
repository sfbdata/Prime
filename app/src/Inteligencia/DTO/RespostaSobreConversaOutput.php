<?php

declare(strict_types=1);

namespace App\Inteligencia\DTO;

/** A resposta do "Perguntar ao Claude" no WhatsApp (PR 2.7), do jeito que a tela mostra. */
final readonly class RespostaSobreConversaOutput implements \JsonSerializable
{
    /**
     * @param list<array{tipo: string, texto: string}> $pontos
     */
    public function __construct(
        public int $analiseId,
        public string $resposta,
        public array $pontos,
        public int $mensagensLidas,
    ) {
    }

    /** @return array{analiseId: int, resposta: string, pontos: list<array{tipo: string, texto: string}>, mensagensLidas: int} */
    public function jsonSerialize(): array
    {
        return ['analiseId' => $this->analiseId, 'resposta' => $this->resposta, 'pontos' => $this->pontos, 'mensagensLidas' => $this->mensagensLidas];
    }
}
