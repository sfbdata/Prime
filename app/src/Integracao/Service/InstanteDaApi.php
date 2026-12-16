<?php

declare(strict_types=1);

namespace App\Integracao\Service;

/**
 * Datas e horas da API do FinBlue (contrato §4.1): ISO 8601 com fuso. Na saída, sempre o fuso do sistema
 * (`2026-12-02T10:15:00-03:00`). Na entrada, qualquer fuso, com ou sem fração de segundo: o FinBlue devolve no `desde`
 * o maior `alterada_em` recebido, passado por `toISOString()` (`2026-12-01T19:40:12.000Z`).
 *
 * As colunas do banco guardam a hora local sem fuso e sem fração; por isso a entrada volta convertida para o fuso do
 * sistema e sem a fração (o `desde` é inclusivo: cortar a fração só pode repetir pasta, nunca perder).
 *
 * O ano, já no fuso do sistema, vai de 1 a 9999: o PostgreSQL não tem o ano 0, e fora dessa faixa a consulta quebraria
 * (ou o instante não caberia de volta neste formato, no cursor).
 */
final class InstanteDaApi
{
    private const FORMATO = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-]\d{2}:\d{2})$/';

    public static function ler(string $texto): ?\DateTimeImmutable
    {
        if (preg_match(self::FORMATO, $texto) !== 1) {
            return null;
        }
        $semFracao = (string) preg_replace('/\.\d+/', '', $texto);
        $instante = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:sP', str_ends_with($semFracao, 'Z') ? substr($semFracao, 0, -1) . '+00:00' : $semFracao);
        $erros = \DateTimeImmutable::getLastErrors();
        if ($instante === false || ($erros !== false && ($erros['warning_count'] > 0 || $erros['error_count'] > 0))) {
            return null;
        }

        $local = $instante->setTimezone(self::fuso());
        $ano = (int) $local->format('Y');

        return $ano >= 1 && $ano <= 9999 ? $local : null;
    }

    public static function escrever(\DateTimeImmutable $instante): string
    {
        return $instante->setTimezone(self::fuso())->format(DATE_ATOM);
    }

    private static function fuso(): \DateTimeZone
    {
        return new \DateTimeZone(date_default_timezone_get());
    }
}
