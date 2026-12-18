<?php

declare(strict_types=1);

namespace App\Whatsapp\Webhook;

/** O aviso `account_update` da Meta: a conta do escritório foi travada, reativada, restringida ou teve violação. */
final readonly class MudancaNaConta
{
    public const TRAVADA = 'DISABLE';
    public const REATIVADA = 'REINSTATE';
    public const TRAVA_AGENDADA = 'SCHEDULE_FOR_DISABLE';

    /** @param list<string> $restricoes os `restriction_type` de ACCOUNT_RESTRICTION */
    public function __construct(
        public string $wabaId,
        /** Impressão do aviso (campo, conta, hora e conteúdo): o reenvio da Meta não grava duas vezes. */
        public string $idDoAviso,
        /** DISABLED_UPDATE, ACCOUNT_DELETED, ACCOUNT_RESTRICTION, ACCOUNT_VIOLATION. */
        public string $evento,
        /** `ban_info.waba_ban_state`: DISABLE, REINSTATE ou SCHEDULE_FOR_DISABLE. */
        public ?string $estadoDoBanimento = null,
        public array $restricoes = [],
        /** `violation_info.violation_type`. */
        public ?string $violacao = null,
        /** `entry.time` do aviso: a ordem em que a Meta mandou (os avisos chegam fora de ordem). */
        public ?\DateTimeImmutable $avisoEm = null,
    ) {
    }
}
