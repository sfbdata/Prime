<?php

declare(strict_types=1);

namespace App\Expediente\DTO;

/**
 * A família do arquivo pela extensão do nome, com o ícone do desenho (03 EXPEDIENTE VS 09.12.26, `tipoArq` e `IC`). O
 * valor é a chave da tradução e da cor na folha (`exp-arq-ic--<valor>`).
 */
enum FamiliaDoArquivo: string
{
    case Documento = 'documento';
    case Planilha = 'planilha';
    case Imagem = 'imagem';
    case Apresentacao = 'apresentacao';
    case Midia = 'midia';
    case Email = 'email';
    case Compactado = 'compactado';
    case Assinatura = 'assinatura';
    case Outro = 'outro';

    public static function doNome(string $nome): self
    {
        return match (strtolower(pathinfo($nome, \PATHINFO_EXTENSION))) {
            'pdf', 'doc', 'docx', 'odt', 'rtf', 'txt', 'md', 'pages'                                    => self::Documento,
            'xls', 'xlsx', 'xlsm', 'csv', 'ods', 'numbers'                                              => self::Planilha,
            'jpg', 'jpeg', 'png', 'gif', 'bmp', 'tif', 'tiff', 'webp', 'heic', 'heif', 'svg'            => self::Imagem,
            'ppt', 'pptx', 'odp', 'key'                                                                 => self::Apresentacao,
            'mp3', 'm4a', 'wav', 'ogg', 'opus', 'amr', 'mp4', 'mov', 'avi', 'mkv', 'wmv', '3gp'         => self::Midia,
            'eml', 'msg', 'mbox'                                                                        => self::Email,
            'zip', 'rar', '7z', 'tar', 'gz'                                                             => self::Compactado,
            'p7s', 'pfx', 'cer', 'crt'                                                                  => self::Assinatura,
            default                                                                                     => self::Outro,
        };
    }

    public function icone(): string
    {
        return match ($this) {
            self::Documento    => 'bi-file-earmark-text',
            self::Planilha     => 'bi-file-earmark-spreadsheet',
            self::Imagem       => 'bi-file-earmark-image',
            self::Apresentacao => 'bi-file-earmark-slides',
            self::Midia        => 'bi-file-earmark-play',
            self::Email        => 'bi-envelope',
            self::Compactado   => 'bi-file-earmark-zip',
            self::Assinatura   => 'bi-patch-check',
            self::Outro        => 'bi-file-earmark',
        };
    }
}
