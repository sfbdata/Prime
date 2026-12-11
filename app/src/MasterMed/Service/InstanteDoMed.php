<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

/**
 * Os formatos de data trocados com o Med (spec master-med 7.0 e 8): o instante `AAAA-MM-DDTHH:MM:SSZ` em UTC, a data
 * `AAAA-MM-DD` e o mês `AAAA-MM`. Só aceita data real (31/02 recusa): o texto lido tem de voltar idêntico.
 */
final class InstanteDoMed
{
    public const FORMATO_DO_INSTANTE = 'Y-m-d\TH:i:s\Z';

    /** O instante em UTC; nulo quando o texto não está no formato ou não é uma data real. */
    public static function instante(string $texto): ?\DateTimeImmutable
    {
        return self::ler($texto, '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', self::FORMATO_DO_INSTANTE);
    }

    /** A data (meia-noite em UTC); nula fora do formato `AAAA-MM-DD` ou com data que não existe. */
    public static function data(string $texto): ?\DateTimeImmutable
    {
        return self::ler($texto, '/^\d{4}-\d{2}-\d{2}$/D', 'Y-m-d');
    }

    /** Verdadeiro para um mês `AAAA-MM` de 01 a 12. */
    public static function mesValido(string $texto): bool
    {
        return self::ler($texto . '-01', '/^\d{4}-\d{2}-01$/D', 'Y-m-d') !== null;
    }

    /** O instante no fuso do sistema, como as colunas `datetime_immutable` (sem fuso) são gravadas e lidas. */
    public static function noFusoDoSistema(\DateTimeImmutable $instante): \DateTimeImmutable
    {
        return $instante->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    private static function ler(string $texto, string $padrao, string $formato): ?\DateTimeImmutable
    {
        if (preg_match($padrao, $texto) !== 1) {
            return null;
        }
        $lido = \DateTimeImmutable::createFromFormat('!' . $formato, $texto, new \DateTimeZone('UTC'));

        return $lido !== false && $lido->format($formato) === $texto ? $lido : null;
    }
}
