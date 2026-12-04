<?php

declare(strict_types=1);

namespace App\Cobranca\Service;

use App\Shared\Service\DigitoVerificador;

/**
 * Normalização de documentos (CPF/CNPJ) no domínio de cobranças: reduz o valor a apenas dígitos,
 * para que a deduplicação intra-tenant (invariável 24) independa da formatação — "123.456.789-01"
 * e "12345678901" são o mesmo documento. Utilitário puro e sem estado; é o ponto único que o
 * cadastro, a sugestão de duplicadas e (quando desbloqueada) a importação da Etapa 7 reusam.
 */
final class NormalizadorDocumento
{
    /**
     * Retorna apenas os dígitos do documento; null quando ausente ou sem nenhum dígito (nada a
     * comparar). Espelha, no PHP, o `regexp_replace(..., '\D', '', 'g')` usado no banco.
     */
    public static function apenasDigitos(?string $documento): ?string
    {
        if ($documento === null) {
            return null;
        }

        $digitos = preg_replace('/\D/', '', $documento);

        return $digitos !== '' ? $digitos : null;
    }

    /**
     * Forma de comparar um CNPJ. O CNPJ com letras (formato novo, 12 posições alfanuméricas + 2 dígitos) mantém as
     * letras, em maiúsculas e sem pontuação: "ab.123.cd4/0001-22" vira "AB123CD4000122". Qualquer outro texto (CNPJ só
     * com números, "CPF 123.456.789-01", lixo) segue exatamente o tratamento de {@see self::apenasDigitos()}. Regra
     * única em {@see DigitoVerificador::cnpjSemMascara()}; o SQL espelho é {@see self::cnpjSemMascaraSql()}.
     */
    public static function cnpjParaComparacao(?string $documento): ?string
    {
        if ($documento === null) {
            return null;
        }

        $valor = DigitoVerificador::cnpjSemMascara($documento);

        return $valor !== '' ? $valor : null;
    }

    /**
     * Espelho SQL (PostgreSQL) de {@see self::cnpjParaComparacao()}, para a coluna informada: se, sem pontuação e em
     * maiúsculas, o valor tem o formato do CNPJ com letras (12 alfanuméricos + 2 dígitos, ao menos uma letra), fica
     * assim; senão, só os dígitos (o `regexp_replace(..., '\\D', '', 'g')` de sempre).
     */
    public static function cnpjSemMascaraSql(string $coluna): string
    {
        $limpo = sprintf("upper(regexp_replace(coalesce(%s, ''), '[^0-9A-Za-z]', '', 'g'))", $coluna);

        return sprintf(
            "(CASE WHEN %1\$s ~ '^[0-9A-Z]{12}[0-9]{2}\$' AND %1\$s ~ '[A-Z]' THEN %1\$s ELSE regexp_replace(coalesce(%2\$s, ''), '\\D', '', 'g') END)",
            $limpo,
            $coluna,
        );
    }
}
