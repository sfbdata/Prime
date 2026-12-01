<?php

declare(strict_types=1);

namespace App\Ponto\Service\ImagemDaFolha;

/**
 * O código de barras Code 128, conjunto B, do código de validação da folha (spec ponto-folha-code128-e-selfie, M14.1;
 * desenho 16, `c128` L654 a L662), escrito à mão, sem biblioteca. Só codifica: devolve as larguras, em módulos, de
 * barra, espaço, barra... e quem desenha ({@see PeDaFolha}) as leva aos pixels.
 *
 * Os símbolos são o início B (104), um por caractere (o código ASCII menos 32), o verificador (a soma do início com
 * cada caractere vezes a posição dele, módulo 103) e a parada (106, que já traz a barra final de 2 módulos). Cada
 * símbolo tem 11 módulos e a parada 13: com n caracteres, 11 × (n + 3) + 2 módulos de barras, mais a zona de
 * silêncio de 10 módulos de cada lado.
 */
final class CodigoDeBarras128
{
    public const ZONA_DE_SILENCIO = 10;
    public const INICIO_B = 104;
    public const PARADA = 106;

    /** As larguras de cada símbolo, de 0 a 106, começando pela barra (a tabela `C128` do desenho, L656). */
    public const PADROES = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312',
        '132212', '221213', '221312', '231212', '112232', '122132', '122231', '113222',
        '123122', '123221', '223211', '221132', '221231', '213212', '223112', '312131',
        '311222', '321122', '321221', '312212', '322112', '322211', '212123', '212321',
        '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121',
        '313121', '211331', '231131', '213113', '213311', '213131', '311123', '311321',
        '331121', '312113', '312311', '332111', '314111', '221411', '431111', '111224',
        '111422', '121124', '121421', '141122', '141221', '112214', '112412', '122114',
        '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112',
        '421211', '212141', '214121', '412121', '111143', '111341', '131141', '114113',
        '114311', '411113', '411311', '113141', '114131', '311141', '411131', '211412',
        '211214', '211232', '2331112',
    ];

    /** @var list<int> início, caracteres, verificador e parada */
    private readonly array $simbolos;

    /**
     * @throws \InvalidArgumentException se o texto tiver caractere fora do conjunto B (ASCII de 32 a 126)
     */
    public function __construct(string $texto)
    {
        if (preg_match('/^[\x20-\x7E]*$/D', $texto) !== 1) {
            throw new \InvalidArgumentException('O Code 128 B só aceita caracteres ASCII de 32 a 126.');
        }
        $caracteres = array_map(static fn (string $letra): int => ord($letra) - 32, $texto === '' ? [] : str_split($texto));
        $soma = self::INICIO_B;
        foreach ($caracteres as $i => $valor) {
            $soma += ($i + 1) * $valor;
        }
        $this->simbolos = [self::INICIO_B, ...$caracteres, $soma % 103, self::PARADA];
    }

    /** @return list<int> */
    public function simbolos(): array
    {
        return $this->simbolos;
    }

    public function verificador(): int
    {
        return $this->simbolos[count($this->simbolos) - 2];
    }

    /**
     * As larguras em módulos, da primeira barra à barra final, sem a zona de silêncio: nas posições pares, barra; nas
     * ímpares, espaço.
     *
     * @return list<int>
     */
    public function larguras(): array
    {
        $larguras = [];
        foreach ($this->simbolos as $simbolo) {
            foreach (str_split(self::PADROES[$simbolo]) as $largura) {
                $larguras[] = (int) $largura;
            }
        }

        return $larguras;
    }

    /** Os módulos do código inteiro, com a zona de silêncio dos dois lados: 11 × (n + 3) + 2 + 20. */
    public function totalDeModulos(): int
    {
        return array_sum($this->larguras()) + 2 * self::ZONA_DE_SILENCIO;
    }
}
