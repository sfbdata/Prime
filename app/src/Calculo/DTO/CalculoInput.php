<?php

declare(strict_types=1);

namespace App\Calculo\DTO;

use App\AtualizacaoMonetaria\Enum\SerieIndice;

/**
 * Entrada do cálculo, no formato que o formulário da tela guarda (desenho 14).
 *
 * `indice`: oficial | inpc | ipca | ipca_e | igp_m | igp_di | incc | nenhum. `projecao`: media | nao. `juros`: legal | 1 | 05 | nenhum.
 * `incidencia`: valores | citacao | fixa.
 */
final readonly class CalculoInput
{
    /** Opções do campo "Índice de correção". As três primeiras são as de sempre; a Selic nunca entra (já embute juros). */
    public const INDICES = ['oficial', 'inpc', 'nenhum', 'ipca', 'ipca_e', 'igp_m', 'igp_di', 'incc'];

    /**
     * @param list<ValorDoCalculo> $valores
     * @param list<ValorDoCalculo> $abatimentos
     */
    public function __construct(
        public string $processo,
        public string $credor,
        public string $devedor,
        public string $ate,
        public string $indice,
        public string $projecao,
        public string $juros,
        public string $incidencia,
        public string $dataJuros,
        public string $multa,
        public string $honorarios,
        public bool $multa523,
        public bool $honorarios523,
        public array $valores,
        public array $abatimentos,
    ) {
    }

    /** @param array<string, mixed> $f */
    public static function fromArray(array $f): self
    {
        $lista = static fn (mixed $itens): array => array_values(array_map(
            static fn (mixed $i): ValorDoCalculo => ValorDoCalculo::fromArray(\is_array($i) ? $i : []),
            \is_array($itens) ? $itens : [],
        ));
        $texto = static fn (string $k, string $padrao = ''): string => trim((string) ($f[$k] ?? $padrao));
        $opcao = static fn (string $k, array $validas, string $padrao): string => \in_array($texto($k), $validas, true) ? $texto($k) : $padrao;

        return new self(
            $texto('proc'),
            $texto('credor'),
            $texto('devedor'),
            $texto('ate'),
            $opcao('idx', self::INDICES, 'oficial'),
            $opcao('proj', ['media', 'nao'], 'media'),
            $opcao('jur', ['legal', '1', '05', 'nenhum'], 'legal'),
            $opcao('ini', ['valores', 'citacao', 'fixa'], 'valores'),
            $texto('dJur'),
            $texto('multa'),
            $texto('hon'),
            (bool) ($f['m523'] ?? false),
            (bool) ($f['h523'] ?? false),
            $lista($f['vals'] ?? []),
            $lista($f['abats'] ?? []),
        );
    }

    /** A série única que corrige todo o período, ou null em `oficial` (INPC e IPCA pela data) e `nenhum`. */
    public function serieEscolhida(): ?SerieIndice
    {
        return match ($this->indice) {
            'inpc' => SerieIndice::INPC,
            'ipca' => SerieIndice::IPCA,
            'ipca_e' => SerieIndice::IPCA_E,
            'igp_m' => SerieIndice::IGP_M,
            'igp_di' => SerieIndice::IGP_DI,
            'incc' => SerieIndice::INCC,
            default => null,
        };
    }

    /** Opção que veio depois das três de sempre: só ela ganha a recusa de data anterior ao início da série. */
    public function ehIndiceNovo(): bool
    {
        return $this->indice !== 'oficial' && $this->indice !== 'inpc' && $this->indice !== 'nenhum';
    }

    /**
     * As séries que ESTE cálculo lê: as do índice escolhido mais as dos juros escolhidos. Só estas
     * precisam ter dados; qualquer outra, ainda não importada, não impede o cálculo.
     *
     * @return list<SerieIndice>
     */
    public function seriesNecessarias(): array
    {
        $series = match ($this->indice) {
            'nenhum' => [],
            'oficial' => [SerieIndice::INPC, SerieIndice::IPCA],
            default => [$this->serieEscolhida()],
        };
        if ($this->juros === 'legal') {
            $series = [...$series, SerieIndice::SELIC, SerieIndice::IPCA];
        }

        $unicas = [];
        foreach ($series as $serie) {
            if ($serie !== null) {
                $unicas[$serie->value] = $serie;
            }
        }

        return array_values($unicas);
    }

    public function multaPct(): float
    {
        return self::percentual($this->multa);
    }

    public function honorariosPct(): float
    {
        return self::percentual($this->honorarios);
    }

    private static function percentual(string $texto): float
    {
        $limpo = str_replace(['.', ','], ['', '.'], $texto);

        // só dígitos com até 12 inteiros e 6 decimais: sem expoente, sinal nem INF
        return preg_match('/^\d{1,12}(\.\d{1,6})?$/', $limpo) === 1 ? (float) $limpo : 0.0;
    }
}
