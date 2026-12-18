<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

/**
 * O que a aba Alerta (F121) precisa: o texto padrão (com o número do golpista, se informado) e a prévia dele, os
 * modelos salvos e o público. `numeroDoGolpista` volta já formatado.
 */
final readonly class AlertaDoWhatsappOutput
{
    /** @param list<ModeloDeAlertaOutput> $modelos */
    public function __construct(
        public string $textoPadrao,
        public string $previaDoPadrao,
        public ?string $numeroDoGolpista,
        public array $modelos,
        public PublicoDoAlertaOutput $publico,
    ) {
    }
}
