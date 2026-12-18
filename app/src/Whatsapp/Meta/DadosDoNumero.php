<?php

declare(strict_types=1);

namespace App\Whatsapp\Meta;

/** O que a Meta diz do número do escritório (`GET /{phone_number_id}`). */
final readonly class DadosDoNumero
{
    public function __construct(
        /** Como a Meta exibe, ex.: "+55 61 99999-0000". */
        public string $numeroExibido,
        public ?string $nomeVerificado,
        /** GREEN, YELLOW, RED ou UNKNOWN. */
        public ?string $qualidade,
        public bool $contaComercialOficial,
    ) {
    }
}
