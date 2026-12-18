<?php

declare(strict_types=1);

namespace App\Whatsapp\Webhook;

/**
 * O limite de envio que a Meta mandou (`phone_number_quality_update` ou `business_capability_update`). Desde 2025 o
 * limite é do portfólio do negócio e vale para todos os números da conta; por isso vale para toda conexão com o mesmo
 * `waba_id`. `limite` nulo: a Meta não disse ou disse que não está definido; {@see \App\Whatsapp\Entity\ConexaoWhatsapp::LIMITE_SEM_TETO} = sem teto.
 */
final readonly class MudancaDeLimite
{
    public function __construct(
        public string $wabaId,
        /** Impressão do aviso (campo, conta, hora e conteúdo): o reenvio da Meta não grava duas vezes. */
        public string $idDoAviso,
        /** O `field` do aviso (`phone_number_quality_update` ou `business_capability_update`). */
        public string $campo,
        /** O `event` da Meta (ONBOARDING, THROUGHPUT_UPGRADE...), quando vier. */
        public ?string $evento,
        public ?int $limite,
    ) {
    }
}
