<?php

declare(strict_types=1);

namespace App\Whatsapp\Enum;

/** O que a mensagem é (spec whatsapp-api-oficial-1812, §4.2, `whatsapp_mensagem.tipo`). */
enum TipoDeMensagem: string
{
    case Texto = 'texto';
    case Imagem = 'imagem';
    case Documento = 'documento';
    case Audio = 'audio';
    case Video = 'video';
    case Figurinha = 'figurinha';
    case Contato = 'contato';
    case Localizacao = 'localizacao';
    case Reacao = 'reacao';
    case Modelo = 'modelo';
    case Sistema = 'sistema';

    /** Os tipos que trazem um arquivo da Meta (um por mensagem). */
    public function temMidia(): bool
    {
        return \in_array($this, [self::Imagem, self::Documento, self::Audio, self::Video, self::Figurinha], true);
    }
}
