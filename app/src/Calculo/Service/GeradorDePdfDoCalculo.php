<?php

declare(strict_types=1);

namespace App\Calculo\Service;

use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * PDF do demonstrativo (desenho 14): A4 retrato, sem recurso remoto (o logo vai embutido), com a faixa de
 * cima (emissão e "BlueJus · Cálculos") e o rodapé com o código de verificação e a página, como no exemplo.
 * O {@see \App\Shared\Service\GeradorDePdf} geral não serve: ele imprime o rodapé dele.
 */
final class GeradorDePdfDoCalculo
{
    public function gerar(string $html, string $emitidoEm, string $cabecalho, string $rodape): string
    {
        $opcoes = new Options();
        $opcoes->set('isHtml5ParserEnabled', true);
        $opcoes->set('isRemoteEnabled', false);

        $dompdf = new Dompdf($opcoes);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $canvas = $dompdf->getCanvas();
        $fonte = $dompdf->getFontMetrics()->getFont('Helvetica');
        $cinza = [73 / 255, 80 / 255, 87 / 255];
        $largura = $canvas->get_width();
        $metrica = $dompdf->getFontMetrics();
        $margem = 34.0;

        $canvas->page_text($margem, 22, $emitidoEm, $fonte, 7, $cinza);
        $canvas->page_text(($largura - $metrica->getTextWidth($cabecalho, $fonte, 7)) / 2, 22, $cabecalho, $fonte, 7, $cinza);
        $canvas->page_text($margem, $canvas->get_height() - 28, $rodape, $fonte, 7, $cinza);
        $canvas->page_text($largura - $margem - 16, $canvas->get_height() - 28, '{PAGE_NUM}/{PAGE_COUNT}', $fonte, 7, $cinza);

        return (string) $dompdf->output();
    }

    /**
     * "BJC-" + 12 caracteres base 36 maiúsculos (cabe nos 16 da coluna). Os códigos antigos, de 8 caracteres
     * (BJC-MVV219D2), continuam sendo verificados.
     */
    public static function codigoDeVerificacao(): string
    {
        $alfabeto = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        $sufixo = '';
        for ($i = 0; $i < 12; ++$i) {
            $sufixo .= $alfabeto[random_int(0, 35)];
        }

        return 'BJC-' . $sufixo;
    }
}
