<?php

declare(strict_types=1);

namespace App\MasterMed\DTO\Painel;

/**
 * Geometria do gráfico "Crescimento" (desenho 21, L274-295), já em coordenadas do SVG. Cada ponto é `[x, y]`.
 * Os meses vão como número e ano de dois dígitos; o texto do mês sai da tradução.
 */
final readonly class GraficoDeCrescimento
{
    /**
     * @param list<array{y: float, rotulo: int}>        $guias
     * @param list<array{x: float, mes: int, ano: string}> $meses
     * @param list<array{float, float}>                 $pontosDeContas
     * @param list<array{float, float}>                 $pontosDeAtendimentos
     */
    public function __construct(
        public int $largura,
        public int $altura,
        public int $margem,
        public array $guias,
        public array $meses,
        public array $pontosDeContas,
        public array $pontosDeAtendimentos,
    ) {
    }

    /** Pontos no formato do atributo `points` de `<polyline>`. */
    public function linhaDeContas(): string
    {
        return self::linha($this->pontosDeContas);
    }

    public function linhaDeAtendimentos(): string
    {
        return self::linha($this->pontosDeAtendimentos);
    }

    /** @param list<array{float, float}> $pontos */
    private static function linha(array $pontos): string
    {
        return implode(' ', array_map(static fn (array $p): string => $p[0] . ',' . $p[1], $pontos));
    }
}
