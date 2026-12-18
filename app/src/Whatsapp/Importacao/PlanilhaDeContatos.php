<?php

declare(strict_types=1);

namespace App\Whatsapp\Importacao;

use App\Shared\Formato\CelulaDeCsv;
use App\Whatsapp\DTO\LinhaDaPlanilhaDeContatos;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;

/**
 * Lê a planilha CSV de contatos do WhatsApp (3.1, desenho 22), sem PhpSpreadsheet. Só a leitura e os limites; o
 * telefone, o repetido e o consentimento são decididos pelo caso de uso.
 *
 * Colunas, nesta ordem quando não há cabeçalho: Nome; Telefone; Etiqueta; Consentimento; Origem do consentimento.
 * Separador `;` ou `,` (o da primeira linha). A primeira linha é cabeçalho, e não conta, se tiver uma coluna com "nome"
 * e outra com "telefone", "fone", "celular" ou "whatsapp"; com cabeçalho, as colunas são achadas pelo nome. Arquivo
 * que não é UTF-8 é lido como Windows-1252 (o "CSV" do Excel no Windows). Até 2 MB e 5.000 linhas úteis.
 */
final class PlanilhaDeContatos
{
    public const BYTES = 2097152;
    public const LINHAS = 5000;
    public const GRANDE = 'A planilha passa de 2 MB.';
    public const LONGA = 'A planilha passa de 5.000 linhas.';
    public const VAZIA = 'Planilha vazia.';
    public const RESPOSTAS_SIM = ['sim', 's', 'true', '1'];
    private const TAMANHO_DA_ORIGEM = 500;
    private const ORDEM_PADRAO = ['nome' => 0, 'telefone' => 1, 'etiqueta' => 2, 'consentimento' => 3, 'origem' => 4];

    private function __construct()
    {
    }

    /**
     * @return list<LinhaDaPlanilhaDeContatos>
     *
     * @throws PedidoRecusadoNoWhatsapp planilha grande demais, longa demais ou sem linha útil
     */
    public static function ler(string $csv): array
    {
        if (\strlen($csv) > self::BYTES) {
            throw new PedidoRecusadoNoWhatsapp(self::GRANDE);
        }
        $linhas = self::linhasDoTexto($csv);
        $primeira = array_key_first($linhas);
        if (null === $primeira) {
            throw new PedidoRecusadoNoWhatsapp(self::VAZIA);
        }
        $separador = substr_count($linhas[$primeira], ';') > 0 ? ';' : ',';
        $colunas = self::colunasDoCabecalho(self::celulas($linhas[$primeira], $separador));
        if (null !== $colunas) {
            unset($linhas[$primeira]);
        }

        $uteis = [];
        foreach ($linhas as $indice => $texto) {
            $uteis[] = self::linha($indice + 1, self::celulas($texto, $separador), $colunas ?? self::ORDEM_PADRAO);
        }
        $uteis = array_values(array_filter($uteis));
        if ([] === $uteis) {
            throw new PedidoRecusadoNoWhatsapp(self::VAZIA);
        }
        if (\count($uteis) > self::LINHAS) {
            throw new PedidoRecusadoNoWhatsapp(self::LONGA);
        }

        return $uteis;
    }

    /**
     * As linhas não vazias, pelo índice no arquivo (0 = a primeira), sem o BOM e já em UTF-8.
     *
     * @return array<int, string>
     */
    private static function linhasDoTexto(string $csv): array
    {
        if (!mb_check_encoding($csv, 'UTF-8')) {
            $csv = (string) mb_convert_encoding($csv, 'UTF-8', 'Windows-1252');
        }
        if (str_starts_with($csv, "\u{FEFF}")) {
            $csv = substr($csv, 3);
        }

        return array_filter(preg_split('/\r\n|\n|\r/', $csv) ?: [], static fn (string $l): bool => '' !== trim($l));
    }

    /** @return list<string> */
    private static function celulas(string $linha, string $separador): array
    {
        return array_map(self::celula(...), str_getcsv($linha, $separador, '"', ''));
    }

    /**
     * A célula aparada. O apóstrofo que a nossa exportação põe na frente do que parece fórmula
     * ({@see CelulaDeCsv::segura()}) sai, para a planilha exportada poder voltar como importação.
     */
    private static function celula(?string $valor): string
    {
        $valor = trim((string) $valor);
        if (\strlen($valor) > 1 && "'" === $valor[0] && \in_array($valor[1], CelulaDeCsv::PERIGOSOS, true)) {
            $valor = substr($valor, 1);
        }

        return $valor;
    }

    /**
     * Onde fica cada coluna, se a linha for o cabeçalho; nulo se for uma linha de dados.
     *
     * @param list<string> $celulas
     *
     * @return array<string, int>|null
     */
    private static function colunasDoCabecalho(array $celulas): ?array
    {
        $colunas = [];
        foreach ($celulas as $indice => $celula) {
            $campo = self::campoDoCabecalho(mb_strtolower($celula));
            if (null !== $campo && !isset($colunas[$campo])) {
                $colunas[$campo] = $indice;
            }
        }

        return isset($colunas['nome'], $colunas['telefone']) ? $colunas : null;
    }

    /** "Origem do consentimento" tem "consent" também: a origem é conferida antes. */
    private static function campoDoCabecalho(string $celula): ?string
    {
        return match (true) {
            str_contains($celula, 'origem') => 'origem',
            str_contains($celula, 'consent') => 'consentimento',
            str_contains($celula, 'etiqueta') => 'etiqueta',
            str_contains($celula, 'fone') || str_contains($celula, 'celular') || str_contains($celula, 'whatsapp') => 'telefone',
            str_contains($celula, 'nome') => 'nome',
            default => null,
        };
    }

    /**
     * A linha de dados; nula quando todas as células estão vazias (a linha só com separadores).
     *
     * @param list<string>       $celulas
     * @param array<string, int> $colunas
     */
    private static function linha(int $numero, array $celulas, array $colunas): ?LinhaDaPlanilhaDeContatos
    {
        if ([] === array_filter($celulas, static fn (string $c): bool => '' !== $c)) {
            return null;
        }
        $valor = static fn (string $campo): string => isset($colunas[$campo]) ? ($celulas[$colunas[$campo]] ?? '') : '';
        $nome = $valor('nome');
        $origem = mb_substr($valor('origem'), 0, self::TAMANHO_DA_ORIGEM);

        return new LinhaDaPlanilhaDeContatos(
            $numero,
            '' === $nome ? null : $nome,
            $valor('telefone'),
            '' !== $valor('etiqueta'),
            \in_array(mb_strtolower($valor('consentimento')), self::RESPOSTAS_SIM, true),
            '' === $origem ? null : $origem,
        );
    }
}
