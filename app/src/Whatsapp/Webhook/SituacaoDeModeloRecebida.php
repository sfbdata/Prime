<?php

declare(strict_types=1);

namespace App\Whatsapp\Webhook;

/**
 * Um aviso `message_template_status_update` da Meta (B8): a avaliação ou a mudança de situação de um modelo da conta
 * `wabaId`. `evento` é o nome da Meta (APPROVED, REJECTED, PAUSED, DISABLED, DELETED, REINSTATED, FLAGGED...).
 * `momento` é o `time` da entrada do aviso: descarta o aviso que chega depois de um mais novo.
 */
final readonly class SituacaoDeModeloRecebida
{
    public function __construct(
        public string $wabaId,
        public string $metaId,
        public string $evento,
        public ?string $motivo,
        public ?\DateTimeImmutable $momento = null,
    ) {
    }
}
