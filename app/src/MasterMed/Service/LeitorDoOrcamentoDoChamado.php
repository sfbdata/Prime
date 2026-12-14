<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\Exception\MudancaDoChamadoRecusada;

/**
 * Lê as horas e o valor da hora digitados na janela do orçamento (spec master-med 7.3, `chamado.orcar`). Aceita vírgula
 * ou ponto como separador decimal, com até duas casas ("4", "4,5", "4.25", "180,00"); com os dois sinais, o último é o
 * decimal e o outro separa milhares ("1.234,50"). Mais de duas casas recusa (um "1.000" não vira R$ 1,00 em silêncio).
 *
 * Horas: maior que 0 e até 1.000; viram minutos (horas x 60, arredondado, no mínimo 1). Valor da hora: maior que 0 e
 * até R$ 100.000,00; vira centavos. Fora disso recusa com {@see MudancaDoChamadoRecusada}: nada é gravado.
 */
final class LeitorDoOrcamentoDoChamado
{
    public const MAXIMO_DE_HORAS = 1000;
    public const MAXIMO_DO_VALOR_EM_CENTAVOS = 10_000_000;

    /** @return array{minutos: int, valorDaHoraCentavos: int} */
    public function ler(string $horas, string $valorDaHora): array
    {
        $centesimosDeHora = self::emCentesimos($horas) ?? throw new MudancaDoChamadoRecusada(MudancaDoChamadoRecusada::HORAS_INVALIDAS);
        if ($centesimosDeHora < 1 || $centesimosDeHora > self::MAXIMO_DE_HORAS * 100) {
            throw new MudancaDoChamadoRecusada(MudancaDoChamadoRecusada::HORAS_INVALIDAS);
        }
        $centavos = self::emCentesimos(preg_replace('/^R\$/iu', '', trim($valorDaHora)) ?? $valorDaHora) ?? throw new MudancaDoChamadoRecusada(MudancaDoChamadoRecusada::VALOR_INVALIDO);
        if ($centavos < 1 || $centavos > self::MAXIMO_DO_VALOR_EM_CENTAVOS) {
            throw new MudancaDoChamadoRecusada(MudancaDoChamadoRecusada::VALOR_INVALIDO);
        }

        return ['minutos' => max(1, intdiv($centesimosDeHora * 60 + 50, 100)), 'valorDaHoraCentavos' => $centavos];
    }

    /** O número em centésimos (4,5 vira 450), ou nulo quando não é um número com até duas casas. */
    private static function emCentesimos(string $texto): ?int
    {
        $limpo = (string) preg_replace('/[\s\x{00A0}\x{202F}]/u', '', $texto);
        $ultimaVirgula = strrpos($limpo, ',');
        $ultimoPonto = strrpos($limpo, '.');
        if ($ultimaVirgula !== false && $ultimoPonto !== false) {
            $decimal = $ultimaVirgula > $ultimoPonto ? ',' : '.';
            $milhar = $decimal === ',' ? '.' : ',';
            $limpo = str_replace($decimal, '#', str_replace($milhar, '', $limpo));
        } else {
            $limpo = str_replace([',', '.'], '#', $limpo);
        }
        if (preg_match('/^(\d{1,9})(?:#(\d{1,2}))?$/D', $limpo, $partes) !== 1) {
            return null;
        }

        return (int) $partes[1] * 100 + (int) str_pad($partes[2] ?? '', 2, '0');
    }
}
