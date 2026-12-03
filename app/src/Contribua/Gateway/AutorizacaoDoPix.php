<?php

declare(strict_types=1);

namespace App\Contribua\Gateway;

/**
 * Situação da autorização do Pix Automático no banco do pagador (Asaas: CREATED, ACTIVE, CANCELLED, REFUSED,
 * EXPIRED). Não muda a situação da assinatura: sem autorização ativa, as mensalidades chegam como Pix comum.
 */
enum AutorizacaoDoPix: string
{
    case Criada = 'criada';
    case Ativa = 'ativa';
    case Cancelada = 'cancelada';
    case Recusada = 'recusada';
    case Expirada = 'expirada';

    /** O texto simples da situação, para Meu Perfil e Master. Sem autorização ainda (null), o banco ainda não foi acionado. */
    public static function rotulo(?self $autorizacao): string
    {
        return match ($autorizacao) {
            self::Ativa => 'Débito automático ativo',
            self::Cancelada => 'Autorização cancelada no banco: as cobranças chegam como Pix comum',
            self::Recusada => 'Autorização recusada no banco',
            self::Expirada => 'Autorização expirada',
            self::Criada, null => 'Aguardando autorização no banco',
        };
    }
}
