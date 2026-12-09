<?php

declare(strict_types=1);

namespace App\Voto\DTO;

/**
 * "Falar com a mesa" do morador, pelo link da unidade: a qualificação (só leitura), as votações da unidade (id da pauta
 * => título), as mensagens DELA (nunca as de outra unidade), quantas ainda pode mandar, o tamanho máximo do texto e se a assembleia ainda recebe mensagens (publicada e não arquivada).
 */
final class CanalDoEleitor
{
    /**
     * @param array<int, string>    $pautas
     * @param list<MensagemNoCanal> $mensagens
     */
    public function __construct(
        public readonly string $assembleia,
        public readonly string $nome,
        public readonly string $unidade,
        public readonly array $pautas,
        public readonly array $mensagens,
        public readonly int $restantes,
        public readonly int $maximoDoTexto,
        public readonly int $maximoPorUnidade,
        public readonly bool $aberto = true,
    ) {
    }
}
