<?php

declare(strict_types=1);

namespace App\Whatsapp\Armazenamento;

/**
 * Os tipos de arquivo que a central aceita guardar, medidos pelo CONTEÚDO (finfo), e a extensão de cada um. O que não
 * está aqui é recusado: HTML, SVG, XML e script nunca entram, porque um dia seriam servidos ao navegador de alguém do
 * escritório. Os tipos são os que a Meta entrega na Cloud API (imagem, áudio, vídeo, figurinha e documento).
 */
final class TiposDeArquivoRecebido
{
    /** O maior arquivo que a Meta entrega (documento: 100 MB). */
    public const LIMITE_BYTES = 100 * 1024 * 1024;

    private const EXTENSOES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'audio/ogg' => 'ogg',
        'application/ogg' => 'ogg',
        'audio/opus' => 'ogg',
        'audio/mpeg' => 'mp3',
        'audio/mp4' => 'm4a',
        'audio/x-m4a' => 'm4a',
        'audio/aac' => 'aac',
        'audio/amr' => 'amr',
        'video/mp4' => 'mp4',
        'video/3gpp' => '3gp',
        'video/quicktime' => 'mov',
        'application/pdf' => 'pdf',
        'text/plain' => 'txt',
        'text/csv' => 'csv',
        'application/msword' => 'doc',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
        'application/vnd.oasis.opendocument.text' => 'odt',
        'application/vnd.oasis.opendocument.spreadsheet' => 'ods',
        'application/zip' => 'zip',
    ];

    private function __construct()
    {
    }

    /** O tipo do arquivo pelo conteúdo; nulo se o finfo não souber dizer. */
    public static function medir(string $caminho): ?string
    {
        $mime = (new \finfo(\FILEINFO_MIME_TYPE))->file($caminho);

        return \is_string($mime) && '' !== $mime ? strtolower($mime) : null;
    }

    /** A extensão do tipo aceito, ou nulo se o tipo é recusado. */
    public static function extensaoDe(?string $mime): ?string
    {
        return null === $mime ? null : (self::EXTENSOES[$mime] ?? null);
    }
}
