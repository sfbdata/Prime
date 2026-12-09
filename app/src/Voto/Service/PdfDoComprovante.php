<?php

declare(strict_types=1);

namespace App\Voto\Service;

use App\Shared\Service\GeradorDePdf;
use App\Voto\DTO\ComprovanteDeParticipacao;
use Twig\Environment;

/** O PDF do comprovante de participação, o mesmo que vai anexo no e-mail (voto/cedula/comprovante_pdf.html.twig). */
final class PdfDoComprovante
{
    public function __construct(
        private readonly Environment $twig,
        private readonly GeradorDePdf $pdf,
    ) {
    }

    public function gerar(ComprovanteDeParticipacao $comprovante): string
    {
        return $this->pdf->gerar($this->twig->render('voto/cedula/comprovante_pdf.html.twig', ['comprovante' => $comprovante]));
    }
}
