<?php

declare(strict_types=1);

namespace App\Whatsapp\Enum;

/**
 * O carimbo da mensagem (spec §3.1, item 7). A Meta não garante a ordem dos avisos: o status só avança
 * (pendente, enviada, entregue, lida) e nunca volta. `falha` vale sobre pendente e enviada, mas não apaga uma entrega
 * ou leitura já confirmada, e nada tira a mensagem de `falha`.
 */
enum SituacaoDaMensagem: string
{
    case Pendente = 'pendente';
    case Enviada = 'enviada';
    case Entregue = 'entregue';
    case Lida = 'lida';
    case Falha = 'falha';

    public function podeIrPara(self $nova): bool
    {
        if (self::Falha === $this) {
            return false;
        }
        if (self::Falha === $nova) {
            return self::Pendente === $this || self::Enviada === $this;
        }

        return $nova->ordem() > $this->ordem();
    }

    /** O valor que a Meta manda em `statuses[].status`; null para o que não é carimbo (ex.: `deleted`). */
    public static function daMeta(string $status): ?self
    {
        return match ($status) {
            'sent' => self::Enviada,
            'delivered' => self::Entregue,
            'read' => self::Lida,
            'failed' => self::Falha,
            default => null,
        };
    }

    private function ordem(): int
    {
        return match ($this) {
            self::Pendente => 0,
            self::Enviada => 1,
            self::Entregue => 2,
            self::Lida => 3,
            self::Falha => -1,
        };
    }
}
