<?php

declare(strict_types=1);

namespace App\Voto\DTO;

/**
 * O cartão "Canal com a mesa" da aba Acompanhar (desenho 18 de 09/12/26): as votações em que a pessoa pode escrever
 * (id da pauta => "pauta · assembleia"), as mensagens que ela vê (mais recentes primeiro) e quantas esperam resposta.
 */
final class CanalDaMesa
{
    /**
     * @param array<int, string>    $votacoes
     * @param list<MensagemNoCanal> $mensagens
     */
    public function __construct(
        public readonly array $votacoes,
        public readonly array $mensagens,
        public readonly int $aguardando,
        public readonly int $maximoDoTexto,
    ) {
    }
}
