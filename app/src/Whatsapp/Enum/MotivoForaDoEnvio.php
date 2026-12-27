<?php

declare(strict_types=1);

namespace App\Whatsapp\Enum;

/**
 * Por que um contato fica fora do envio em massa ("Fora da lista", desenho 22). Consentimento não tira ninguém
 * (decisão B14); o descadastro só vale aqui (B15).
 */
enum MotivoForaDoEnvio: string
{
    case Descadastrado = 'descadastrado';
    case Bloqueado = 'bloqueado';
    case SemNumero = 'sem_numero';
    case ConversaArquivada = 'arquivada';

    /** O rótulo da lista "Fora da lista" e da planilha de excluídos. */
    public function rotulo(): string
    {
        return match ($this) {
            self::Descadastrado => 'Pediu descadastramento',
            self::Bloqueado => 'Contato bloqueado',
            self::SemNumero => 'Sem número',
            self::ConversaArquivada => 'Conversa arquivada',
        };
    }
}
