<?php

declare(strict_types=1);

namespace App\Shared\Service;

/**
 * O tipo que o CONTEÚDO prova para a extensão do nome, quando o finfo devolveu só um tipo genérico.
 *
 * O finfo lê o conteúdo e é ele que vale (nunca a extensão). Mas em alguns arquivos legítimos ele não chega ao
 * tipo e devolve o genérico: o Word, o Excel e o PowerPoint novos com `docProps/` antes da parte principal saem
 * `application/octet-stream` (o finfo reconhece "Microsoft OOXML" e não diz qual), outro gerador sai
 * `application/zip`; o PDF com bytes antes do `%PDF-` sai `application/octet-stream`; o Office antigo que ele não
 * identifica por dentro sai `application/CDFV2`; o texto em UTF-16 sem BOM sai `application/octet-stream`.
 *
 * Aqui a extensão só serve para dizer o que conferir, e o conteúdo tem de provar:
 * - pacote de escritório (docx, xlsx, pptx, odt, ods, odp): o zip abre e declara o tipo por dentro, na parte
 *   principal do `[Content_Types].xml` (OOXML) ou na entrada `mimetype` (ODF);
 * - pdf: `%PDF-` nos primeiros 1024 bytes (a mesma tolerância dos leitores de PDF);
 * - doc, xls, ppt, msg: a assinatura do contêiner OLE nos 8 primeiros bytes;
 * - txt, csv: UTF-16 válido, sem caractere de controle além de tabulação e quebra de linha, e com ao menos
 *   metade dos caracteres em ASCII (o texto que chega assim é planilha ou nota exportada, não ideograma).
 * Sem a prova, devolve null e quem chamou segue com o tipo do finfo (que a lista dele recusa).
 *
 * Não importa Symfony: recebe o caminho do arquivo no disco, o MIME do finfo e a extensão do nome.
 */
final class ConferenteDeTipoDeArquivo
{
    /** O MIME que o pacote tem de declarar POR DENTRO, por extensão. */
    public const PACOTES_POR_EXTENSAO = [
        'odt'  => 'application/vnd.oasis.opendocument.text',
        'ods'  => 'application/vnd.oasis.opendocument.spreadsheet',
        'odp'  => 'application/vnd.oasis.opendocument.presentation',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    /** O tipo do Office antigo, por extensão: o contêiner é o mesmo (OLE), só a extensão separa .doc de .msg. */
    public const OFFICE_ANTIGO_POR_EXTENSAO = [
        'doc' => 'application/msword',
        'xls' => 'application/vnd.ms-excel',
        'ppt' => 'application/vnd.ms-powerpoint',
        'msg' => 'application/vnd.ms-outlook',
    ];

    /** Os genéricos com que o finfo responde um pacote de escritório. */
    public const GENERICOS_DE_PACOTE = ['application/zip', 'application/octet-stream'];

    private const GENERICO = 'application/octet-stream';

    private const CONTEINER_DO_OFFICE_ANTIGO = 'application/CDFV2';

    /** Assinatura do contêiner OLE (Compound File Binary), comum a .doc, .xls, .ppt e .msg. */
    private const ASSINATURA_OLE = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

    private const TEXTO_POR_EXTENSAO = [
        'txt' => 'text/plain',
        'csv' => 'text/csv',
    ];

    /** Onde o `%PDF-` pode começar: os leitores de PDF aceitam lixo antes do cabeçalho até aqui. */
    private const JANELA_DO_CABECALHO_PDF = 1024;

    /** Quanto do texto é lido para conferir o UTF-16. */
    private const AMOSTRA_DE_TEXTO = 64 * 1024;

    /**
     * Teto da leitura das entradas de controle (`mimetype`, `[Content_Types].xml`): nada de inflar
     * zip bomb. O `[Content_Types].xml` cresce ~150 bytes por slide; 1 MB sobra.
     */
    private const LIMITE_ENTRADA_DE_CONTROLE = 1024 * 1024;

    /** A parte principal que o `[Content_Types].xml` de um OOXML declara, por MIME do pacote. */
    private const PARTE_PRINCIPAL_OOXML = [
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document'   => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'         => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml',
    ];

    /** A extensão do nome, minúscula, sem ponto ou espaço no fim (o Windows os apaga: "x.js." vira "x.js"). */
    public static function extensao(string $nomeOriginal): string
    {
        return strtolower(pathinfo(rtrim($nomeOriginal, ". \t"), \PATHINFO_EXTENSION));
    }

    /**
     * O MIME que vale para a lista de tipos de um upload: o provado pelo conteúdo para a extensão do nome, ou o do
     * finfo quando não há o que provar.
     */
    public static function tipoDoArquivo(string $caminho, string $mimeDoFinfo, string $nomeOriginal): string
    {
        return self::tipoProvado($caminho, $mimeDoFinfo, self::extensao($nomeOriginal)) ?? $mimeDoFinfo;
    }

    /** Pacote de escritório (docx, xlsx, pptx, odt, ods, odp) que o finfo devolveu como genérico. */
    public static function pacoteGenerico(string $mimeDoFinfo, string $extensao): bool
    {
        return isset(self::PACOTES_POR_EXTENSAO[$extensao]) && \in_array($mimeDoFinfo, self::GENERICOS_DE_PACOTE, true);
    }

    /**
     * O MIME que o conteúdo prova para a extensão quando o finfo devolveu um genérico; null quando não há o que
     * provar (o finfo já deu o tipo) ou o conteúdo não prova.
     */
    public static function tipoProvado(string $caminho, string $mimeDoFinfo, string $extensao): ?string
    {
        if (self::pacoteGenerico($mimeDoFinfo, $extensao)) {
            return self::mimeDoPacote($caminho, self::PACOTES_POR_EXTENSAO[$extensao]);
        }
        if ($mimeDoFinfo === self::CONTEINER_DO_OFFICE_ANTIGO) {
            return self::OFFICE_ANTIGO_POR_EXTENSAO[$extensao] ?? null;
        }
        if ($mimeDoFinfo !== self::GENERICO) {
            return null;
        }
        if ($extensao === 'pdf') {
            return self::cabecalhoPdf($caminho) ? 'application/pdf' : null;
        }
        if (isset(self::OFFICE_ANTIGO_POR_EXTENSAO[$extensao])) {
            return self::comeca($caminho, self::ASSINATURA_OLE) ? self::OFFICE_ANTIGO_POR_EXTENSAO[$extensao] : null;
        }
        if (isset(self::TEXTO_POR_EXTENSAO[$extensao])) {
            return self::textoUtf16($caminho) ? self::TEXTO_POR_EXTENSAO[$extensao] : null;
        }

        return null;
    }

    private static function inicio(string $caminho, int $bytes): string
    {
        $lido = @file_get_contents($caminho, false, null, 0, $bytes);

        return \is_string($lido) ? $lido : '';
    }

    private static function comeca(string $caminho, string $assinatura): bool
    {
        return str_starts_with(self::inicio($caminho, \strlen($assinatura)), $assinatura);
    }

    private static function cabecalhoPdf(string $caminho): bool
    {
        return str_contains(self::inicio($caminho, self::JANELA_DO_CABECALHO_PDF), '%PDF-');
    }

    /**
     * Texto em UTF-16 (little ou big endian) sem BOM: decodifica sem erro, não traz caractere de controle além de
     * tabulação e quebra de linha, e ao menos metade dos caracteres é ASCII. Binário qualquer com extensão .txt
     * falha aqui.
     */
    private static function textoUtf16(string $caminho): bool
    {
        $amostra = self::inicio($caminho, self::AMOSTRA_DE_TEXTO);
        if ($amostra === '') {
            return false;
        }
        // A amostra pode ter cortado um caractere no meio: o último par incompleto sai da conta.
        $amostra = substr($amostra, 0, \strlen($amostra) - \strlen($amostra) % 2);
        foreach (['UTF-16LE', 'UTF-16BE'] as $codificacao) {
            if (!mb_check_encoding($amostra, $codificacao)) {
                continue;
            }
            $texto = mb_convert_encoding($amostra, 'UTF-8', $codificacao);
            if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $texto) === 1) {
                continue;
            }
            // Binário qualquer também decodifica (vira ideograma): o texto de verdade aqui é sobretudo ASCII.
            $caracteres = mb_strlen($texto, 'UTF-8');
            $ascii = preg_match_all('/[\x20-\x7E\t\r\n]/', $texto);
            if ($caracteres > 0 && $ascii * 2 >= $caracteres) {
                return true;
            }
        }

        return false;
    }

    /**
     * O MIME do pacote quando o ZIP declara, por dentro, exatamente `$esperado`; null se não
     * declara (zip genérico, outro tipo de pacote, arquivo ilegível).
     */
    private static function mimeDoPacote(string $caminho, string $esperado): ?string
    {
        $zip = new \ZipArchive();
        if ($zip->open($caminho, \ZipArchive::RDONLY) !== true) {
            return null;
        }

        try {
            $parte = self::PARTE_PRINCIPAL_OOXML[$esperado] ?? null;

            if ($parte === null) {
                // ODF: a entrada `mimetype` traz o tipo do documento, sem mais nada.
                $declarado = $zip->getFromName('mimetype', self::LIMITE_ENTRADA_DE_CONTROLE);

                return \is_string($declarado) && trim($declarado) === $esperado ? $esperado : null;
            }

            // OOXML: a parte principal tem de estar declarada com o tipo do pacote.
            $tipos = $zip->getFromName('[Content_Types].xml', self::LIMITE_ENTRADA_DE_CONTROLE);
            if (!\is_string($tipos)) {
                return null;
            }

            return preg_match('/ContentType\s*=\s*["\']' . preg_quote($parte, '/') . '["\']/i', $tipos) === 1 ? $esperado : null;
        } finally {
            $zip->close();
        }
    }
}
