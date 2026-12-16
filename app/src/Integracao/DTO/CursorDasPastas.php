<?php

declare(strict_types=1);

namespace App\Integracao\DTO;

use App\Integracao\Exception\ParametroDaApiInvalidoException;
use App\Integracao\Service\InstanteDaApi;

/**
 * A posição na leitura das pastas (contrato §4.1, item 2): a última pasta entregue, pela ordem fixa `alterada_em` e,
 * no empate, `id`. Opaco para o FinBlue: base64 de `{"t": "<alterada_em>", "i": <id>}`. A leitura dos documentos
 * (item 4) tem a mesma ordem e usa o mesmo cursor.
 */
final class CursorDasPastas
{
    public function __construct(
        public readonly \DateTimeImmutable $alteradaEm,
        public readonly int $id,
    ) {
    }

    public function codificar(): string
    {
        return base64_encode((string) json_encode(['t' => InstanteDaApi::escrever($this->alteradaEm), 'i' => $this->id]));
    }

    /** @throws ParametroDaApiInvalidoException com o campo `cursor` */
    public static function decodificar(string $texto): self
    {
        $json = base64_decode($texto, true);
        $dados = is_string($json) ? json_decode($json, true) : null;
        $instante = is_array($dados) && is_string($dados['t'] ?? null) ? InstanteDaApi::ler($dados['t']) : null;
        $id = is_array($dados) ? ($dados['i'] ?? null) : null;
        if ($instante === null || !is_int($id) || $id < 1 || $id > ParametroDaConsulta::ID_MAXIMO) {
            throw new ParametroDaApiInvalidoException('cursor');
        }

        return new self($instante, $id);
    }
}
