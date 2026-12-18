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

    /** Os tipos com arquivo que o escritório pode enviar ou encaminhar: os mesmos que a Meta entrega. */
    public function enviavelComArquivo(): bool
    {
        return $this->temMidia();
    }

    /** O nome do tipo no envio da Cloud API (`type` e a chave do objeto da mídia). */
    public function tipoNaMeta(): string
    {
        return match ($this) {
            self::Imagem => 'image',
            self::Documento => 'document',
            self::Audio => 'audio',
            self::Video => 'video',
            self::Figurinha => 'sticker',
            default => throw new \LogicException('Tipo sem arquivo: ' . $this->value),
        };
    }

    /** A Meta aceita legenda (`caption`) só em imagem, documento e vídeo. */
    public function aceitaLegenda(): bool
    {
        return \in_array($this, [self::Imagem, self::Documento, self::Video], true);
    }
}
