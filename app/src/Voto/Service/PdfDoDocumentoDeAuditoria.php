<?php

declare(strict_types=1);

namespace App\Voto\Service;

use App\Shared\Service\GeradorDePdf;
use App\Voto\DTO\DocumentoDeAuditoria;
use Twig\Environment;

/** PDF do Documento de auditoria (folha Twig e GeradorDePdf, como o resumo e o comprovante). Não grava arquivo. */
final class PdfDoDocumentoDeAuditoria
{
    public function __construct(
        private readonly Environment $twig,
        private readonly GeradorDePdf $pdf,
    ) {
    }

    public function gerar(DocumentoDeAuditoria $documento): string
    {
        return $this->pdf->gerar($this->twig->render('voto/assembleia/documento_auditoria_pdf.html.twig', [
            'documento' => $documento,
            'logo' => $this->pdf->logoEmbutido(),
        ]));
    }
}
