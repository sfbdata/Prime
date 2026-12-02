<?php

declare(strict_types=1);

namespace App\Integracao\DTO;

use App\Integracao\Exception\ParametroDaApiInvalidoException;
use App\Integracao\Service\InstanteDaApi;

/**
 * Os parâmetros de `GET /api/finblue/pastas` (contrato §4.1, item 2): `desde` (data e hora ISO 8601 com fuso,
 * inclusivo), `cursor` (o `proximo` da página anterior) e `limite` (1 a 200, padrão 100). Todos opcionais; o valor fora
 * do formato dá `parametro_invalido` com o nome do campo. Parâmetro repetido (`?limite[]=`) também.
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
        $desde = self::texto($consulta, 'desde');
        $cursor = self::texto($consulta, 'cursor');
        $limite = self::texto($consulta, 'limite');

        return new self(
            $desde === null ? null : (InstanteDaApi::ler($desde) ?? throw new ParametroDaApiInvalidoException('desde')),
            $cursor === null ? null : CursorDasPastas::decodificar($cursor),
            $limite === null ? self::LIMITE_PADRAO : self::limite($limite),
        );
    }

    /** @param array<string, mixed> $consulta */
    private static function texto(array $consulta, string $campo): ?string
    {
        if (!array_key_exists($campo, $consulta)) {
            return null;
        }
        if (!is_string($consulta[$campo])) {
            throw new ParametroDaApiInvalidoException($campo);
        }

        return $consulta[$campo];
    }

    private static function limite(string $texto): int
    {
        if (preg_match('/^\d{1,3}$/', $texto) !== 1 || (int) $texto < 1 || (int) $texto > self::LIMITE_MAXIMO) {
            throw new ParametroDaApiInvalidoException('limite');
        }

        return (int) $texto;
    }
}
