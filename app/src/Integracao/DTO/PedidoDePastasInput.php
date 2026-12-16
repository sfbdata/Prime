<?php

declare(strict_types=1);

namespace App\Integracao\DTO;

use App\Integracao\Exception\ParametroDaApiInvalidoException;
use App\Integracao\Service\InstanteDaApi;

/**
 * Os parâmetros de `GET /api/finblue/pastas` (contrato §4.1, item 2): `desde` (data e hora ISO 8601 com fuso,
 * inclusivo), `cursor` (o `proximo` da página anterior) e `limite` (1 a 200, padrão 100). Todos opcionais; o valor fora
 * do formato dá `parametro_invalido` com o nome do campo. Parâmetro repetido (`?limite[]=`) também.
 *
 * `GET /api/finblue/documentos` tem os mesmos três parâmetros, com as mesmas regras, e usa este mesmo pedido.
 */
final class PedidoDePastasInput
{
    public const LIMITE_PADRAO = 100;
    public const LIMITE_MAXIMO = 200;

    public function __construct(
        public readonly ?\DateTimeImmutable $desde,
        public readonly ?CursorDasPastas $cursor,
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
        $desde = ParametroDaConsulta::texto($consulta, 'desde');
        $cursor = ParametroDaConsulta::texto($consulta, 'cursor');

        return new self(
            $desde === null ? null : (InstanteDaApi::ler($desde) ?? throw new ParametroDaApiInvalidoException('desde')),
            $cursor === null ? null : CursorDasPastas::decodificar($cursor),
            ParametroDaConsulta::limite($consulta, self::LIMITE_PADRAO, self::LIMITE_MAXIMO),
        );
    }
}
