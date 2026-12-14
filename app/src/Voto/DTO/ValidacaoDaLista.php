<?php

declare(strict_types=1);

namespace App\Voto\DTO;

/** O bloco de validação no fim da lista de presença: o código, o endereço da conferência e o QR que a abre. */
final readonly class ValidacaoDaLista
{
    public function __construct(
        public string $codigo,
        public string $endereco,
        /** A imagem do QR, em PNG. */
        public string $qr,
    ) {
    }

    public function qrEmbutido(): string
    {
        return 'data:image/png;base64,' . base64_encode($this->qr);
    }
}
