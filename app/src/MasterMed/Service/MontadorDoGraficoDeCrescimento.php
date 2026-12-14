<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\Painel\GraficoDeCrescimento;

/**
 * Geometria do gráfico "Crescimento" da Visão geral, a mesma do desenho 21 (L274-295): viewBox 1200 x 190, margem 44,
 * três linhas-guia (0, metade e o máximo) e o máximo sendo o maior valor entre as duas séries. Pura: sem banco.
 */
final class MontadorDoGraficoDeCrescimento
{
    private const LARGURA = 1200;
    private const ALTURA = 190;
    private const MARGEM = 44;

    /**
     * @param list<string> $meses              `AAAA-MM`, do mais antigo ao mais novo (ao menos um)
     * @param list<int>    $contasAcumuladas   uma por mês
     * @param list<int>    $atendimentosDoMes  um por mês
     */
    public function montar(array $meses, array $contasAcumuladas, array $atendimentosDoMes): GraficoDeCrescimento
    {
        $maximo = max(1, ...$contasAcumuladas, ...$atendimentosDoMes);
        $total = \count($meses);

        $guias = [];
        foreach ([0, .5, 1] as $fracao) {
            $guias[] = ['y' => $this->y($maximo * $fracao, $maximo), 'rotulo' => (int) round($maximo * $fracao)];
        }

        $colunas = [];
        $pontosDeContas = [];
        $pontosDeAtendimentos = [];
        foreach ($meses as $i => $mes) {
            $x = $this->x($i, $total);
            $colunas[] = ['x' => $x, 'mes' => (int) substr($mes, 5, 2), 'ano' => substr($mes, 2, 2)];
            $pontosDeContas[] = [$x, $this->y($contasAcumuladas[$i], $maximo)];
            $pontosDeAtendimentos[] = [$x, $this->y($atendimentosDoMes[$i], $maximo)];
        }

        return new GraficoDeCrescimento(self::LARGURA, self::ALTURA, self::MARGEM, $guias, $colunas, $pontosDeContas, $pontosDeAtendimentos);
    }

    /** `px(i)` do desenho; com um mês só, o ponto fica no meio (o desenho divide por zero). */
    private function x(int $indice, int $total): float
    {
        if ($total < 2) {
            return self::LARGURA / 2;
        }

        return round(self::MARGEM + $indice * ((self::LARGURA - self::MARGEM * 2) / ($total - 1)), 1);
    }

    /** `py(v)` do desenho. */
    private function y(float|int $valor, int $maximo): float
    {
        return round(self::ALTURA - 24 - ($valor / $maximo) * (self::ALTURA - 54), 1);
    }
}
