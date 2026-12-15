<?php

declare(strict_types=1);

namespace App\Voto\Service;

use App\Voto\DTO\ListaDePresenca;
use Twig\Environment;

/**
 * O corpo da lista de presença em HTML bem formado, no vocabulário da minuta de ata (o {@see ConversorDaMinutaParaDocx}
 * o transforma em Word), e a folha do PDF. O texto mora só em _lista_de_presenca_corpo.html.twig.
 */
final class HtmlDaListaDePresenca
{
    public function __construct(private readonly Environment $twig)
    {
    }

    public function corpo(ListaDePresenca $lista): string
    {
        return HtmlDaMinutaDeAta::semCaractereInvalido($this->twig->render('voto/assembleia/_lista_de_presenca_corpo.html.twig', ['lista' => $lista]));
    }

    public function folhaDoPdf(ListaDePresenca $lista): string
    {
        return $this->twig->render('voto/assembleia/lista_de_presenca_pdf.html.twig', ['corpo' => $this->corpo($lista)]);
    }
}
