<?php

declare(strict_types=1);

namespace App\Whatsapp\Enum;

/**
 * A situação de um modelo de mensagem na Meta (spec whatsapp-api-oficial-1812, §4.4, `whatsapp_modelo.situacao`). O
 * valor é o nome da Meta. Só o aprovado é enviado (§9 O2).
 */
enum SituacaoDoModelo: string
{
    case Aprovado = 'APPROVED';
    case Pendente = 'PENDING';
    case Rejeitado = 'REJECTED';
    case Pausado = 'PAUSED';
    case Desativado = 'DISABLED';

    /**
     * O nome que a Meta manda na lista e no aviso `message_template_status_update`. Os que o BlueJus não separa
     * (recurso, exclusão pendente, arquivado, limite) viram o mais próximo, e nenhum deles é enviado.
     */
    public static function daMeta(string $situacao): self
    {
        return match (strtoupper(trim($situacao))) {
            'APPROVED' => self::Aprovado,
            'PENDING', 'IN_APPEAL' => self::Pendente,
            'REJECTED' => self::Rejeitado,
            'PAUSED' => self::Pausado,
            default => self::Desativado,
        };
    }

    public function podeSerEnviado(): bool
    {
        return self::Aprovado === $this;
    }
}
