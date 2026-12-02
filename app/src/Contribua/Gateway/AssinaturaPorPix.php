<?php

declare(strict_types=1);

namespace App\Contribua\Gateway;

/** O que `AssinaPorPix::assinarPorPix` devolve: a assinatura criada e o QR da primeira cobrança. */
final readonly class AssinaturaPorPix
{
    public function __construct(
        public string $idDaAssinatura,
        public ?string $idDoCliente,
        /** Null se o gateway ainda não gerou a primeira cobrança; a tela pede de novo por `qrDoPix`. */
        public ?QrDoPix $qr,
    ) {
    }
}
