<?php

declare(strict_types=1);

namespace App\Integracao\DTO;

use App\Integracao\Exception\ParametroDaApiInvalidoException;

/**
 * Os parâmetros de `GET /api/finblue/documentos/disponiveis`: `cursor` (o `proximo` da página anterior) e `limite`
 * (1 a 1000, padrão 500). A ordem é a do id; o cursor é opaco para o FinBlue: base64 de `{"i": <último id>}`.
 */
final class PedidoDeIdsDeDocumentosInput
{
    public const LIMITE_PADRAO = 500;
    public const LIMITE_MAXIMO = 1000;

    public function __construct(
        public readonly int $depoisDoId,
        public readonly int $limite,
    ) {
    }

    /**
     * @param array<string, mixed> $consulta a query string
     *
     * @throws ParametroDaApiInvalidoException
     */
    public static function daConsulta(array $consulta): self
    {
        $cursor = ParametroDaConsulta::texto($consulta, 'cursor');

        return new self(
            $cursor === null ? 0 : self::decodificarCursor($cursor),
            ParametroDaConsulta::limite($consulta, self::LIMITE_PADRAO, self::LIMITE_MAXIMO),
        );
    }

    public static function cursorDepoisDe(int $id): string
    {
        return base64_encode((string) json_encode(['i' => $id]));
    }

    private static function decodificarCursor(string $texto): int
    {
        $json = base64_decode($texto, true);
        $dados = is_string($json) ? json_decode($json, true) : null;
        $id = is_array($dados) && array_keys($dados) === ['i'] ? $dados['i'] : null;
        if (!is_int($id) || $id < 1 || $id > ParametroDaConsulta::ID_MAXIMO) {
            throw new ParametroDaApiInvalidoException('cursor');
        }

        return $id;
    }
}
