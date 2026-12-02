<?php

declare(strict_types=1);

namespace App\Profile\Preferencia;

/**
 * Nomes das colunas do Expediente (Configurações, desenho bj-config.js `COLS`): a pessoa troca o nome de uma coluna da
 * Lista pelo termo que o escritório usa ("Réu/Parte" por "Parte contrária"). Mapa `{coluna: nome}` só com as colunas
 * renomeadas; coluna sem nome mostra o nome padrão. Vale só para a pessoa: cabeçalho da tabela, menu "Colunas da
 * tabela" e cabeçalho do CSV exportado.
 */
final class NomesDasColunas
{
    /** As colunas que o modal oferece, na ordem do desenho (as mesmas `data-col` do `_lista.html.twig`). */
    public const COLUNAS = ['nup', 'cliente', 'reu', 'acao', 'prio', 'resp', 'metas', 'marc', 'sit'];

    /** Tamanho máximo do nome (o `maxlength` do campo no desenho). */
    public const MAXIMO = 24;

    /**
     * Leitura tolerante: só colunas conhecidas, com nome de texto não vazio dentro do limite.
     *
     * @return array<string, string>
     */
    public static function normalizar(mixed $valor): array
    {
        if (!is_array($valor)) {
            return [];
        }

        $nomes = [];
        foreach (self::COLUNAS as $coluna) {
            $nome = $valor[$coluna] ?? null;
            if (is_string($nome) && self::nomeAceito(trim($nome))) {
                $nomes[$coluna] = trim($nome);
            }
        }

        return $nomes;
    }

    /**
     * Validação estrita do mapa inteiro `{coluna: nome}`. Nome em branco é aceito e quer dizer "nome padrão" (sai do
     * mapa). Coluna desconhecida, valor que não é texto, nome acima de {@see self::MAXIMO} caracteres ou com caractere
     * de controle (quebra de linha, tabulação, separador de linha Unicode, inversão de direção do texto) é recusado.
     *
     * @return array<string, string>
     *
     * @throws \InvalidArgumentException
     */
    public static function exigirMapaValido(mixed $mapa): array
    {
        if (!is_array($mapa) || (array_is_list($mapa) && $mapa !== [])) {
            throw new \InvalidArgumentException('mapa');
        }

        $nomes = [];
        foreach ($mapa as $coluna => $nome) {
            if (!in_array($coluna, self::COLUNAS, true) || !is_string($nome)) {
                throw new \InvalidArgumentException('coluna');
            }
            $nome = trim($nome);
            if ($nome === '') {
                continue;
            }
            if (!self::nomeAceito($nome)) {
                throw new \InvalidArgumentException('nome');
            }
            $nomes[$coluna] = $nome;
        }

        return self::normalizar($nomes);
    }

    private static function nomeAceito(string $nome): bool
    {
        return $nome !== ''
            && mb_check_encoding($nome, 'UTF-8')
            && mb_strlen($nome) <= self::MAXIMO
            && preg_match('/[\x00-\x1F\x7F]|[\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $nome) !== 1;
    }
}
