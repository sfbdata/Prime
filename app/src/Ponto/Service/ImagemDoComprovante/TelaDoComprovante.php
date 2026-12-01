<?php

declare(strict_types=1);

namespace App\Ponto\Service\ImagemDoComprovante;

/**
 * A folha de desenho do comprovante em GD: as medidas são as do desenho (1000 x 1480, L551) e a escala as leva aos
 * pixels da imagem (2,48 no desenho: 2480 x 3670). Cores em hexadecimal com opacidade, como o `rgba` do desenho.
 *
 * A folha do mês em PDF (E16, desenho L634) usa a mesma tela com outra altura (1414) e outra qualidade de JPEG (92):
 * os dois vêm do construtor, e o padrão continua sendo o do comprovante.
 *
 * O GD mede a fonte em pontos a 96 dpi: o tamanho em pixels do desenho vira pontos com 0,75.
 */
final class TelaDoComprovante
{
    public const LARGURA = 1000;
    public const ALTURA = 1480;
    private const PONTOS_POR_PIXEL = 0.75;
    private const QUALIDADE_JPEG = 93;

    private \GdImage $imagem;

    /**
     * @param array<string, string> $fontes     nome da fonte => caminho do TTF
     * @param float                 $altura     nas medidas do desenho (a largura é sempre 1000)
     * @param int                   $qualidade  do JPEG, de 0 a 100
     */
    public function __construct(
        private readonly float $escala,
        private readonly array $fontes,
        private readonly float $altura = self::ALTURA,
        private readonly int $qualidade = self::QUALIDADE_JPEG,
    ) {
        $imagem = imagecreatetruecolor($this->px(self::LARGURA), $this->px($this->altura));
        if ($imagem === false) {
            throw new \RuntimeException('Não foi possível criar a imagem do comprovante.');
        }
        imagealphablending($imagem, true);
        $this->imagem = $imagem;
    }

    public function px(float $medida): int
    {
        return (int) round($medida * $this->escala);
    }

    /** Cor do GD a partir de `#rrggbb` e da opacidade do desenho (1 = opaca). */
    public function cor(string $hex, float $opacidade = 1.0): int
    {
        [$r, $g, $b] = self::rgb($hex);

        return $this->corRgb($r, $g, $b, $opacidade);
    }

    public function corRgb(int $r, int $g, int $b, float $opacidade = 1.0): int
    {
        $alfa = (int) round((1 - max(0.0, min(1.0, $opacidade))) * 127);

        return (int) imagecolorallocatealpha($this->imagem, $r, $g, $b, $alfa);
    }

    /** @return array{int, int, int} */
    public static function rgb(string $hex): array
    {
        $valor = (int) hexdec(ltrim($hex, '#'));

        return [($valor >> 16) & 0xFF, ($valor >> 8) & 0xFF, $valor & 0xFF];
    }

    public function retangulo(float $x, float $y, float $largura, float $altura, int $cor): void
    {
        imagefilledrectangle($this->imagem, $this->px($x), $this->px($y), max($this->px($x), $this->px($x + $largura) - 1), max($this->px($y), $this->px($y + $altura) - 1), $cor);
    }

    /**
     * Uma foto (JPEG ou PNG) esticada no retângulo, como o `drawImage(img, x, y, l, a)` do canvas (a miniatura da
     * selfie na folha, M16.1). False quando os bytes não são uma imagem que o GD abre: nada é desenhado.
     */
    public function imagem(string $bytes, float $x, float $y, float $largura, float $altura): bool
    {
        $foto = @imagecreatefromstring($bytes);
        if ($foto === false) {
            return false;
        }
        imagecopyresampled($this->imagem, $foto, $this->px($x), $this->px($y), 0, 0, max(1, $this->px($x + $largura) - $this->px($x)), max(1, $this->px($y + $altura) - $this->px($y)), imagesx($foto), imagesy($foto));

        return true;
    }

    /** Contorno de retângulo com a espessura centrada na linha, como o `strokeRect` do canvas. */
    public function contorno(float $x, float $y, float $largura, float $altura, float $espessura, int $cor): void
    {
        $meia = $espessura / 2;
        $this->retangulo($x - $meia, $y - $meia, $largura + $espessura, $espessura, $cor);
        $this->retangulo($x - $meia, $y + $altura - $meia, $largura + $espessura, $espessura, $cor);
        $this->retangulo($x - $meia, $y + $meia, $espessura, $altura - $espessura, $cor);
        $this->retangulo($x + $largura - $meia, $y + $meia, $espessura, $altura - $espessura, $cor);
    }

    /** @param list<array{float, float}> $pontos linha aberta que passa pelos pontos */
    public function linhas(array $pontos, float $espessura, int $cor): void
    {
        imagesetthickness($this->imagem, max(1, $this->px($espessura)));
        for ($i = 1, $total = count($pontos); $i < $total; ++$i) {
            imageline($this->imagem, $this->px($pontos[$i - 1][0]), $this->px($pontos[$i - 1][1]), $this->px($pontos[$i][0]), $this->px($pontos[$i][1]), $cor);
        }
        imagesetthickness($this->imagem, 1);
    }

    /** @param list<array{float, float}> $pontos polígono preenchido (três pontos ou mais) */
    public function poligono(array $pontos, int $cor): void
    {
        $plano = [];
        foreach ($pontos as [$x, $y]) {
            $plano[] = $this->px($x);
            $plano[] = $this->px($y);
        }
        imagefilledpolygon($this->imagem, $plano, $cor);
    }

    public function circulo(float $cx, float $cy, float $raio, int $cor): void
    {
        imagefilledellipse($this->imagem, $this->px($cx), $this->px($cy), $this->px($raio * 2), $this->px($raio * 2), $cor);
    }

    /**
     * Texto com a linha de base em (x, y). O ângulo é o do GD (graus, anti-horário). `centro` centraliza em x.
     */
    public function texto(string $texto, string $fonte, float $tamanho, float $x, float $y, int $cor, float $angulo = 0.0, bool $centro = false): void
    {
        if ($centro) {
            $x -= $this->largura($texto, $fonte, $tamanho) / 2;
        }
        imagettftext($this->imagem, $tamanho * $this->escala * self::PONTOS_POR_PIXEL, $angulo, $this->px($x), $this->px($y), $cor, $this->fontes[$fonte], $texto);
    }

    /** Texto com a linha de base em (x, y), de cor em degradê de cima para baixo entre `topo` e `base` (L572). */
    public function textoEmDegrade(string $texto, string $fonte, float $tamanho, float $x, float $y, float $altura, string $topo, string $base): void
    {
        $faixas = 24;
        [$r0, $g0, $b0] = self::rgb($topo);
        [$r1, $g1, $b1] = self::rgb($base);
        for ($i = 0; $i < $faixas; ++$i) {
            $t = $i / ($faixas - 1);
            imagesetclip($this->imagem, 0, $this->px($y - $altura + $altura * $i / $faixas), $this->px(self::LARGURA), $this->px($y - $altura + $altura * ($i + 1) / $faixas + 2));
            $cor = $this->corRgb((int) round($r0 + ($r1 - $r0) * $t), (int) round($g0 + ($g1 - $g0) * $t), (int) round($b0 + ($b1 - $b0) * $t));
            $this->texto($texto, $fonte, $tamanho, $x, $y, $cor);
        }
        imagesetclip($this->imagem, 0, 0, $this->px(self::LARGURA) - 1, $this->px($this->altura) - 1);
    }

    /** Largura do texto nas medidas do desenho. */
    public function largura(string $texto, string $fonte, float $tamanho): float
    {
        $caixa = imagettfbbox($tamanho * $this->escala * self::PONTOS_POR_PIXEL, 0, $this->fontes[$fonte], $texto);

        return $caixa === false ? 0.0 : ($caixa[2] - $caixa[0]) / $this->escala;
    }

    /**
     * Retângulo em degradê, de faixa em faixa de pixel: na horizontal (da esquerda para a direita) ou na vertical.
     *
     * @param list<string> $paradas cores igualmente espaçadas, como o `addColorStop(i / n)` do desenho
     */
    public function degrade(float $x, float $y, float $largura, float $altura, array $paradas, bool $horizontal): void
    {
        $passos = max(1, $this->px($horizontal ? $largura : $altura));
        for ($i = 0; $i < $passos; ++$i) {
            [$r, $g, $b] = Degrade::cor($paradas, $i / max(1, $passos - 1));
            $cor = $this->corRgb($r, $g, $b);
            if ($horizontal) {
                imageline($this->imagem, $this->px($x) + $i, $this->px($y), $this->px($x) + $i, $this->px($y + $altura) - 1, $cor);
                continue;
            }
            imageline($this->imagem, $this->px($x), $this->px($y) + $i, $this->px($x + $largura) - 1, $this->px($y) + $i, $cor);
        }
    }

    /**
     * Degradê entre dois pontos, como o `createLinearGradient(x0, y0, x1, y1)` do canvas, pintado só no retângulo do
     * `fillRect`: cada ponto do retângulo leva a cor da sua projeção na reta do degradê, presa entre 0 e 1 (antes do
     * começo, a primeira cor; depois do fim, a última). Pixel a pixel: serve para áreas pequenas, como a faixa vertical.
     * Custo medido: as 12 faixas da faixa vertical levam uns 300 ms (contra uns 12 ms do degradê antigo), cerca de 15%
     * da imagem inteira (1,9 a 2,1 s). Aceitável com o limite de 10 imagens por minuto por pessoa.
     *
     * @param array{float, float, float, float} $reta      x0, y0, x1, y1
     * @param array{float, float, float, float} $retangulo x, y, largura, altura
     * @param list<string>                      $paradas   cores igualmente espaçadas (`addColorStop(i / n)`)
     */
    public function degradeEntrePontos(array $reta, array $retangulo, array $paradas): void
    {
        [$x0, $y0, $x1, $y1] = $reta;
        [$x, $y, $largura, $altura] = $retangulo;
        [$dx, $dy] = [$x1 - $x0, $y1 - $y0];
        $norma = max(1e-9, $dx ** 2 + $dy ** 2);
        for ($py = $this->px($y); $py < $this->px($y + $altura); ++$py) {
            for ($px = $this->px($x); $px < $this->px($x + $largura); ++$px) {
                $t = ((($px + 0.5) / $this->escala - $x0) * $dx + (($py + 0.5) / $this->escala - $y0) * $dy) / $norma;
                [$r, $g, $b] = Degrade::cor($paradas, max(0.0, min(1.0, $t)));
                imagesetpixel($this->imagem, $px, $py, $this->corRgb($r, $g, $b));
            }
        }
    }

    /**
     * Fundo inteiro em degradê na diagonal (do canto de cima à esquerda ao de baixo à direita, L555): desenhado numa
     * imagem pequena (50 de largura, a altura na proporção da tela: 74 no comprovante) e ampliado com suavização, o
     * que no GD sai bem mais barato que pixel a pixel.
     *
     * @param list<string> $paradas
     */
    public function fundoDiagonal(array $paradas): void
    {
        [$largura, $altura] = [50, (int) round(50 * $this->altura / self::LARGURA)];
        $pequena = imagecreatetruecolor($largura, $altura);
        if ($pequena === false) {
            throw new \RuntimeException('Não foi possível criar o fundo do comprovante.');
        }
        $norma = self::LARGURA ** 2 + $this->altura ** 2;
        for ($y = 0; $y < $altura; ++$y) {
            for ($x = 0; $x < $largura; ++$x) {
                $t = (($x / ($largura - 1)) * self::LARGURA ** 2 + ($y / ($altura - 1)) * $this->altura ** 2) / $norma;
                [$r, $g, $b] = Degrade::cor($paradas, $t);
                imagesetpixel($pequena, $x, $y, (int) imagecolorallocate($pequena, $r, $g, $b));
            }
        }
        imagecopyresampled($this->imagem, $pequena, 0, 0, 0, 0, imagesx($this->imagem), imagesy($this->imagem), $largura, $altura);
    }

    /**
     * JPEG com a qualidade do construtor: 93 no comprovante, como o `toDataURL('image/jpeg', .93)` do desenho (L589), e
     * 92 na folha (L723). O codificador do GD escreve linha a linha; o de PNG montaria uma cópia inteira da imagem
     * (uns 30 MB a mais nesta escala).
     */
    public function jpeg(): string
    {
        ob_start();
        imagejpeg($this->imagem, null, $this->qualidade);

        return (string) ob_get_clean();
    }
}
