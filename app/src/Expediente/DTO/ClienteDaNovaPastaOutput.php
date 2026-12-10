<?php

declare(strict_types=1);

namespace App\Expediente\DTO;

/**
 * Uma linha da lista de clientes da Nova Pasta (desenho 03 VS 09.12.26, `buscar` do bj-clientes.js): nome, documento
 * sem o final (`123.456.7**-**`), quantas pastas a pessoa vê e a última delas, quantos campos da qualificação faltam e se
 * há outro cliente com o mesmo nome no resultado.
 */
final class ClienteDaNovaPastaOutput
{
    public function __construct(
        public readonly int $id,
        public readonly string $nome,
        public readonly string $tipo,
        public readonly string $documento,
        public readonly int $pastas,
        public readonly ?string $ultima,
        public readonly int $faltam,
        public readonly bool $homonimo,
    ) {
    }

    /** @return array{id: int, nome: string, tipo: string, documento: string, pastas: int, ultima: ?string, faltam: int, homonimo: bool} */
    public function paraJson(): array
    {
        return [
            'id'        => $this->id,
            'nome'      => $this->nome,
            'tipo'      => $this->tipo,
            'documento' => $this->documento,
            'pastas'    => $this->pastas,
            'ultima'    => $this->ultima,
            'faltam'    => $this->faltam,
            'homonimo'  => $this->homonimo,
        ];
    }
}
