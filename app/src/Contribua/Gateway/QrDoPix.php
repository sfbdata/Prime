<?php

declare(strict_types=1);

namespace App\Contribua\Gateway;

/** QR de uma cobrança Pix: o código copia e cola e a imagem em PNG (base64), como o gateway devolve. */
final readonly class QrDoPix
{
    public function __construct(
        public string $copiaECola,
        /** PNG em base64, sem o prefixo `data:`. */
        public string $imagemBase64,
        public ?\DateTimeImmutable $expiraEm = null,
    ) {
    }
}
