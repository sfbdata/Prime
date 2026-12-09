<?php

declare(strict_types=1);

namespace App\Voto\DTO;

/**
 * O selo de integridade da assembleia no instante da exclusão do histórico (spec voto-excluir-historico-0912, seção 4):
 * o JSON canônico que foi selado, o SHA-256 dele (hex, 64) e, por pauta, os totais que vão à trilha `voto_exclh` (sem os
 * códigos BJV, que entram só no hash).
 */
final readonly class SeloDeIntegridade
{
    /**
     * @param list<array{id: int, participacoes: int, nulos: array{unidades: int, peso: string}, opcoes: list<array{id: int, rotulo: string, unidades: int, peso: string}>}> $pautas
     */
    public function __construct(
        public string $json,
        public string $selo,
        public array $pautas,
    ) {
    }
}
