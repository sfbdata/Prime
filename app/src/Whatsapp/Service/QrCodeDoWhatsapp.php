<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Renderer\GDLibRenderer;
use BaconQrCode\Writer;

/** O QR do endereço público de validação do registro exportado: PNG gerado no servidor, com margem para impressão. */
final class QrCodeDoWhatsapp
{
    public function png(string $link): string
    {
        return (new Writer(new GDLibRenderer(600, 4)))->writeString($link, 'UTF-8', ErrorCorrectionLevel::M());
    }

    public function dataUri(string $link): string
    {
        return 'data:image/png;base64,' . base64_encode($this->png($link));
    }
}
