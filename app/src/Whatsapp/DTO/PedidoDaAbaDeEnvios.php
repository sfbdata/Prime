<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;

/**
 * Lê o corpo JSON que a aba Envios manda (js/whatsapp/envios.js): `{modelo, valores, agendadaPara}`. O modelo é o id;
 * `valores`, um texto para cada variável do modelo, na ordem; `agendadaPara`, a data e hora em ISO 8601 com o fuso
 * (o navegador manda em UTC). O que vem torto vira recusa em texto simples; as regras ficam nos casos de uso.
 */
final readonly class PedidoDaAbaDeEnvios
{
    public const DATA_INVALIDA = 'Escolha uma data e hora válidas para agendar.';
    private const ISO = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:\d{2})$/';

    private function __construct()
    {
    }

    /** @param array<mixed> $corpo */
    public static function campanha(array $corpo, bool $agendar): CampanhaInput
    {
        return new CampanhaInput(self::modelo($corpo), self::valores($corpo), $agendar ? self::agendadaPara($corpo) : null);
    }

    /** @param array<mixed> $corpo */
    public static function modelo(array $corpo): int
    {
        $modelo = $corpo['modelo'] ?? null;

        return \is_int($modelo) || (\is_string($modelo) && ctype_digit($modelo)) ? (int) $modelo : 0;
    }

    /**
     * @param array<mixed> $corpo
     *
     * @return list<string>
     */
    public static function valores(array $corpo): array
    {
        $valores = $corpo['valores'] ?? [];

        return \is_array($valores) ? array_values(array_map(static fn (mixed $v): string => \is_scalar($v) ? (string) $v : '', $valores)) : [];
    }

    /** @param array<mixed> $corpo */
    private static function agendadaPara(array $corpo): \DateTimeImmutable
    {
        $texto = $corpo['agendadaPara'] ?? null;
        if (!\is_string($texto) || 1 !== preg_match(self::ISO, $texto)) {
            throw new PedidoRecusadoNoWhatsapp(self::DATA_INVALIDA);
        }
        try {
            return new \DateTimeImmutable($texto);
        } catch (\Exception) {
            throw new PedidoRecusadoNoWhatsapp(self::DATA_INVALIDA);
        }
    }
}
