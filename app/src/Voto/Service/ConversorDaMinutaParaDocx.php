<?php

declare(strict_types=1);

namespace App\Voto\Service;

/**
 * O corpo HTML da minuta (vocabulário de _minuta_ata_corpo.html.twig) em WordprocessingML, o `<w:body>` do .docx.
 * Mesmas medidas do desenho (bj-voto-ata.js): Arial 11 pt, justificado, título centralizado em 13 pt, tabela com borda
 * cinza, `<mark>` como destaque amarelo e linha de assinatura centralizada. A lista de presença usa mais três coisas:
 * `p.faixa` (texto branco sobre preto), `table.assinar` (linha alta, à esquerda, que não se parte entre páginas) e `thead` (cabeçalho
 * cinza, repetido em cada página). `section` agrupa blocos que ficam na mesma página e `p.qr` é a imagem que o
 * {@see DocxDaMinuta} põe no pacote: o `src` do `<img>` serve só ao PDF, nada é lido dele aqui.
 */
final class ConversorDaMinutaParaDocx
{
    public function converter(string $html): string
    {
        $dom = new \DOMDocument();
        if (!@$dom->loadXML('<minuta>' . $html . '</minuta>', \LIBXML_NONET) || null === $dom->documentElement) {
            throw new \InvalidArgumentException('O corpo da minuta não é um HTML bem formado.');
        }

        return $this->blocos($dom->documentElement);
    }

    private function blocos(\DOMElement $pai): string
    {
        $xml = '';
        foreach ($pai->childNodes as $bloco) {
            if ($bloco instanceof \DOMElement) {
                $xml .= $this->bloco($bloco);
            }
        }

        return $xml;
    }

    private function bloco(\DOMElement $e): string
    {
        $classes = ' ' . $e->getAttribute('class') . ' ';

        return match ($e->tagName) {
            'h1' => $this->paragrafoDe($e, ['b' => true, 'c' => true, 'tam' => 26, 'apos' => 240]),
            'h2' => $this->paragrafoDe($e, ['b' => true, 'apos' => 100]),
            'table' => $this->tabela($e, str_contains($classes, ' assinar ')),
            'div' => $this->assinaturas($e),
            // Todo parágrafo da seção leva keepNext (prende o seguinte). No fim do documento, o do último não tem efeito.
            'section' => str_replace('<w:pPr>', '<w:pPr><w:keepNext/>', $this->blocos($e)),
            default => str_contains($classes, ' qr ') ? self::qr() : $this->paragrafoDe($e, [
                'b' => str_contains($classes, ' negrito ') || str_contains($classes, ' faixa '),
                'faixa' => str_contains($classes, ' faixa '),
                'tam' => str_contains($classes, ' pequeno ') ? 18 : 22,
                'apos' => str_contains($classes, ' negrito ') ? 60 : 140,
            ]),
        };
    }

    /**
     * @param list<array{0: string, 1: bool}>                $segmentos texto e destaque, na ordem
     * @param array{b?: bool, c?: bool, tam?: int, apos?: int, faixa?: bool, e?: bool} $o
     */
    private function paragrafo(array $segmentos, array $o = []): string
    {
        $alinhamento = match (true) {
            $o['c'] ?? false => 'center',
            $o['e'] ?? false => 'left',
            default => 'both',
        };
        $runs = '';
        foreach ($segmentos as [$texto, $destaque]) {
            $runs .= $this->run($texto, $o['b'] ?? false, $o['tam'] ?? 22, $destaque, $o['faixa'] ?? false);
        }
        $faixa = ($o['faixa'] ?? false) ? '<w:keepNext/><w:shd w:val="clear" w:color="auto" w:fill="000000"/>' : '';

        return '<w:p><w:pPr>' . $faixa . '<w:spacing w:after="' . ($o['apos'] ?? 140) . '" w:line="300" w:lineRule="auto"/><w:jc w:val="' . $alinhamento . '"/></w:pPr>' . $runs . '</w:p>';
    }

    /** @param array{b?: bool, c?: bool, tam?: int, apos?: int, faixa?: bool, e?: bool} $o */
    private function paragrafoDe(\DOMElement $e, array $o = []): string
    {
        return $this->paragrafo(self::aparar(self::segmentos($e)), $o);
    }

    /**
     * O texto do elemento em segmentos (texto, destaque): espaço em branco colapsado, sem espaço nas pontas do parágrafo.
     *
     * @return list<array{0: string, 1: bool}>
     */
    private static function segmentos(\DOMNode $no, bool $destaque = false): array
    {
        if ($no instanceof \DOMText) {
            return [[(string) preg_replace('/\s+/u', ' ', $no->wholeText), $destaque]];
        }
        $lista = [];
        foreach ($no->childNodes as $filho) {
            $lista = array_merge($lista, self::segmentos($filho, $destaque || ($no instanceof \DOMElement && 'mark' === $no->tagName)));
        }

        return $lista;
    }

    /**
     * @param list<array{0: string, 1: bool}> $lista
     *
     * @return list<array{0: string, 1: bool}>
     */
    private static function aparar(array $lista): array
    {
        if ([] === $lista) {
            return [];
        }
        $lista[0][0] = ltrim($lista[0][0]);
        $ultimo = \count($lista) - 1;
        $lista[$ultimo][0] = rtrim($lista[$ultimo][0]);

        return array_values(array_filter($lista, static fn (array $s): bool => '' !== $s[0]));
    }

    private function run(string $texto, bool $negrito, int $tam, bool $destaque, bool $branco = false): string
    {
        return '<w:r><w:rPr><w:rFonts w:ascii="Arial" w:hAnsi="Arial" w:cs="Arial"/>' . ($negrito ? '<w:b/>' : '')
            . ($branco ? '<w:color w:val="FFFFFF"/>' : '') . ($destaque ? '<w:highlight w:val="yellow"/>' : '') . '<w:sz w:val="' . $tam . '"/></w:rPr><w:t xml:space="preserve">'
            . htmlspecialchars($texto, \ENT_XML1 | \ENT_QUOTES, 'UTF-8') . '</w:t></w:r>';
    }

    private function tabela(\DOMElement $tabela, bool $assinar = false): string
    {
        $linhas = $tabela->getElementsByTagName('tr');
        $larguras = self::larguras($linhas->item(0));
        $bordas = '';
        foreach (['top', 'left', 'bottom', 'right', 'insideH', 'insideV'] as $lado) {
            $bordas .= '<w:' . $lado . ' w:val="single" w:sz="4" w:color="999999"/>';
        }
        $xml = '<w:tbl><w:tblPr><w:tblW w:w="9000" w:type="dxa"/><w:tblBorders>' . $bordas . '</w:tblBorders></w:tblPr><w:tblGrid>'
            . implode('', array_map(static fn (int $l): string => '<w:gridCol w:w="' . $l . '"/>', $larguras)) . '</w:tblGrid>';
        foreach ($linhas as $linha) {
            $noCabecalho = $linha->parentNode instanceof \DOMElement && 'thead' === $linha->parentNode->tagName;
            $xml .= '<w:tr>' . match (true) {
                $noCabecalho => '<w:trPr><w:tblHeader/></w:trPr>',
                $assinar => '<w:trPr><w:cantSplit/><w:trHeight w:val="440"/></w:trPr>',
                default => '',
            };
            foreach (self::celulas($linha) as $i => $celula) {
                $xml .= '<w:tc><w:tcPr><w:tcW w:w="' . ($larguras[$i] ?? $larguras[0]) . '" w:type="dxa"/>' . ($noCabecalho ? '<w:shd w:val="clear" w:color="auto" w:fill="D9D9D9"/>' : '') . '</w:tcPr>'
                    . $this->paragrafoDe($celula, ['b' => 'th' === $celula->tagName, 'tam' => 20, 'apos' => 40, 'e' => $assinar]) . '</w:tc>';
            }
            $xml .= '</w:tr>';
        }

        return $xml . '</w:tbl>' . $this->paragrafo([], ['apos' => 60]);
    }

    /**
     * A largura de cada coluna, em vigésimos de ponto, para os 9000 da tabela: pelo `width="NN%"` das células da primeira
     * linha, se todas o trazem; senão, colunas iguais.
     *
     * @return non-empty-list<int>
     */
    private static function larguras(?\DOMNode $primeira): array
    {
        $celulas = null === $primeira ? [] : self::celulas($primeira);
        $larguras = array_map(static fn (\DOMElement $c): int => 90 * (int) $c->getAttribute('width'), $celulas);
        if ([] === $larguras || 0 === min($larguras)) {
            return array_fill(0, max(1, \count($celulas)), intdiv(9000, max(1, \count($celulas))));
        }

        return $larguras;
    }

    /** @return list<\DOMElement> */
    private static function celulas(\DOMNode $linha): array
    {
        $celulas = [];
        foreach ($linha->childNodes as $no) {
            if ($no instanceof \DOMElement) {
                $celulas[] = $no;
            }
        }

        return $celulas;
    }

    /** A imagem do pacote (DocxDaMinuta::RELACAO_DA_IMAGEM), quadrada, com 3 cm, centralizada. */
    private static function qr(): string
    {
        $lado = 1_080_000;
        $extensao = 'cx="' . $lado . '" cy="' . $lado . '"';

        return '<w:p><w:pPr><w:jc w:val="center"/></w:pPr><w:r><w:drawing>'
            . '<wp:inline xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" distT="0" distB="0" distL="0" distR="0">'
            . '<wp:extent ' . $extensao . '/><wp:docPr id="9001" name="QR Code de validação"/>'
            . '<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            . '<pic:pic xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:nvPicPr><pic:cNvPr id="9001" name="qr.png"/><pic:cNvPicPr/></pic:nvPicPr>'
            . '<pic:blipFill><a:blip xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" r:embed="' . DocxDaMinuta::RELACAO_DA_IMAGEM . '"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
            . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext ' . $extensao . '/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr></pic:pic>'
            . '</a:graphicData></a:graphic></wp:inline></w:drawing></w:r></w:p>';
    }

    private function assinaturas(\DOMElement $div): string
    {
        $xml = $this->paragrafo([], ['apos' => 600]);
        foreach ($div->getElementsByTagName('p') as $nome) {
            $xml .= $this->paragrafo([['_______________________________________', false]], ['c' => true, 'apos' => 0])
                . $this->paragrafoDe($nome, ['c' => true, 'apos' => 360]);
        }

        return $xml;
    }
}
