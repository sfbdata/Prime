<?php

declare(strict_types=1);

namespace App\Expediente\DTO;

/**
 * O painel do cliente escolhido na Nova Pasta (M1): documento sem o final, quantas pastas a pessoa vê e os NUPs das mais
 * recentes, o texto da qualificação do cadastro (com o documento também sem o final) e os campos que ainda faltam.
 */
final class PainelDoClienteDaNovaPastaOutput
{
    public const MAXIMO_DE_NUPS = 8;

    /**
     * @param list<string> $nups os até {@see MAXIMO_DE_NUPS} mais recentes
     * @param list<string> $faltam rótulos dos campos da qualificação que faltam
     */
    public function __construct(
        public readonly int $id,
        public readonly string $nome,
        public readonly string $tipo,
        public readonly string $documento,
        public readonly int $pastas,
        public readonly array $nups,
        public readonly string $qualificacao,
        public readonly array $faltam,
    ) {
    }

    /** @return array{id: int, nome: string, tipo: string, documento: string, pastas: int, nups: list<string>, outras: bool, qualificacao: string, faltam: list<string>} */
    public function paraJson(): array
    {
        return [
            'id'           => $this->id,
            'nome'         => $this->nome,
            'tipo'         => $this->tipo,
            'documento'    => $this->documento,
            'pastas'       => $this->pastas,
            'nups'         => $this->nups,
            'outras'       => $this->pastas > self::MAXIMO_DE_NUPS,
            'qualificacao' => $this->qualificacao,
            'faltam'       => $this->faltam,
        ];
    }
}
