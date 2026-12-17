<?php

declare(strict_types=1);

namespace App\AtualizacaoMonetaria\Enum;

/**
 * Séries oficiais que alimentam a calculadora de atualização monetária.
 *
 * Todas vêm da API pública do Banco Central (SGS) e são dado público, idêntico para todos os
 * escritórios — daí a tabela `indice_monetario` não ter `tenant_id` (exceção justificada na spec §7.1).
 */
enum SerieIndice: string
{
    case INPC = 'INPC';
    case IPCA = 'IPCA';

    /** Taxa legal de juros da Lei 14.905/2024, publicada pelo BCB a partir de 08/2024. */
    case TAXA_LEGAL = 'TAXA_LEGAL';

    /** Selic mensal acumulada (SGS 4390). A taxa legal do cálculo de atualização é a Selic menos o IPCA do mês. */
    case SELIC = 'SELIC';

    /** IPCA-E (SGS 10764), do IBGE: o índice dos precatórios e de várias condenações da Justiça Federal. */
    case IPCA_E = 'IPCA_E';

    /** IGP-M (SGS 189), da FGV: o índice de aluguéis e contratos. */
    case IGP_M = 'IGP_M';

    /** IGP-DI (SGS 190), da FGV. */
    case IGP_DI = 'IGP_DI';

    /** INCC (SGS 192), da FGV: o índice do custo da construção. */
    case INCC = 'INCC';

    /**
     * Código da série no SGS do Banco Central.
     *
     * Medido em 29/07/2026: 188 cobre de 04/1979, 433 de 01/1980 e 29543 de 08/2024.
     */
    public function codigoSgs(): string
    {
        return match ($this) {
            self::INPC => '188',
            self::IPCA => '433',
            self::TAXA_LEGAL => '29543',
            self::SELIC => '4390',
            self::IPCA_E => '10764',
            self::IGP_M => '189',
            self::IGP_DI => '190',
            self::INCC => '192',
        };
    }

    /** Identificação da procedência gravada em cada registro importado (coluna `fonte`). */
    public function fonte(): string
    {
        return 'BCB/SGS/' . $this->codigoSgs();
    }

    public function rotulo(): string
    {
        return match ($this) {
            self::INPC => 'INPC',
            self::IPCA => 'IPCA',
            self::TAXA_LEGAL => 'Taxa legal (Lei 14.905/2024)',
            self::SELIC => 'Selic mensal',
            self::IPCA_E => 'IPCA-E',
            self::IGP_M => 'IGP-M',
            self::IGP_DI => 'IGP-DI',
            self::INCC => 'INCC',
        };
    }

    /** Órgão que calcula o índice (o Banco Central só o repassa pelo SGS). */
    public function orgao(): string
    {
        return match ($this) {
            self::INPC, self::IPCA, self::IPCA_E => 'IBGE',
            self::IGP_M, self::IGP_DI, self::INCC => 'FGV',
            self::TAXA_LEGAL, self::SELIC => 'Banco Central do Brasil',
        };
    }

    /** Séries que o usuário pode escolher como índice de correção. A Selic fica fora: já embute juros. */
    public function ehIndiceDeCorrecao(): bool
    {
        return match ($this) {
            self::TAXA_LEGAL, self::SELIC => false,
            default => true,
        };
    }
}
