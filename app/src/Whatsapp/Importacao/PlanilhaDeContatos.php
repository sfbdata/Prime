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
        $csv = self::emUtf8($csv);
        $separador = self::separador($csv);
        $registros = self::registros($csv, $separador);
        $primeira = array_key_first($registros);
        if (null === $primeira) {
            throw new PedidoRecusadoNoWhatsapp(self::VAZIA);
        }
        $colunas = self::colunasDoCabecalho($registros[$primeira]);
        if (null !== $colunas) {
            unset($registros[$primeira]);
        }

        $uteis = [];
        foreach ($registros as $indice => $celulas) {
            $uteis[] = self::linha($indice + 1, $celulas, $colunas ?? self::ORDEM_PADRAO);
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

    /** O texto em UTF-8 (arquivo do Excel antigo vem em Windows-1252), sem o BOM. */
    private static function emUtf8(string $csv): string
    {
        if (!mb_check_encoding($csv, 'UTF-8')) {
            $csv = (string) mb_convert_encoding($csv, 'UTF-8', 'Windows-1252');
        }

        return str_starts_with($csv, "\u{FEFF}") ? substr($csv, 3) : $csv;
    }

    /** `;` se a primeira linha com conteúdo tiver um; senão `,`. */
    private static function separador(string $csv): string
    {
        foreach (preg_split('/\r\n|\n|\r/', $csv) ?: [] as $linha) {
            if ('' !== trim($linha)) {
                return str_contains($linha, ';') ? ';' : ',';
            }
        }

        return ';';
    }

    /**
     * Os registros não vazios, já em células, pelo número da linha física em que começam (0 = a primeira). A quebra
     * de linha dentro de uma célula entre aspas não parte o registro; aspa no meio de uma célula sem aspas é texto,
     * como no `str_getcsv`. Aspas que nunca fecham: o registro termina no fim do arquivo.
     *
     * @return array<int, list<string>>
     */
    private static function registros(string $csv, string $separador): array
    {
        $registros = [];
        $inicio = null;
        $texto = '';
        $dentro = false;
        foreach (preg_split('/\r\n|\n|\r/', $csv) ?: [] as $n => $linha) {
            $inicio ??= $n;
            $texto = $n === $inicio ? $linha : $texto . "\n" . $linha;
            $dentro = self::terminaDentroDeAspas($linha, $separador, $dentro);
            if ($dentro) {
                continue;
            }
            self::guardar($registros, $inicio, $texto, $separador);
            $inicio = null;
        }
        if (null !== $inicio) {
            self::guardar($registros, $inicio, $texto, $separador);
        }

        return $registros;
    }

    /** @param array<int, list<string>> $registros */
    private static function guardar(array &$registros, int $inicio, string $texto, string $separador): void
    {
        $celulas = array_map(self::celula(...), str_getcsv($texto, $separador, '"', ''));
        if ('' !== implode('', $celulas)) {
            $registros[$inicio] = $celulas;
        }
    }

    /**
     * Lê só esta linha física e diz se ela termina dentro de uma célula entre aspas. A aspa só abre no começo da
     * célula; dentro, `""` é a aspa escrita e `"` sozinha fecha.
     */
    private static function terminaDentroDeAspas(string $linha, string $separador, bool $dentro): bool
    {
        $comecoDaCelula = !$dentro;
        for ($i = 0, $tamanho = \strlen($linha); $i < $tamanho; ++$i) {
            $c = $linha[$i];
            if ($dentro) {
                if ('"' === $c && '"' === ($linha[$i + 1] ?? '')) {
                    ++$i;
                } elseif ('"' === $c) {
                    $dentro = false;
                }
                continue;
            }
            if ('"' === $c && $comecoDaCelula) {
                $dentro = true;
            }
            $comecoDaCelula = $c === $separador;
        }

        return $dentro;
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
            // "Nome no WhatsApp" é o nome: a palavra "nome" vale antes de "whatsapp".
            str_contains($celula, 'nome') => 'nome',
            str_contains($celula, 'fone') || str_contains($celula, 'celular') || str_contains($celula, 'whatsapp') => 'telefone',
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
