<?php

declare(strict_types=1);

namespace App\Shared\Service;

/**
 * Dígito verificador de CPF e CNPJ (desenho 1.2.3, `cpfValido`). Aceita com ou sem máscara; sequência repetida
 * ("111.111.111-11") é inválida. O CNPJ também aceita o formato alfanumérico novo (ver {@see self::cnpjValido()}); o {@see \App\Validator\CnpjValidator} usa esta classe.
 */
final class DigitoVerificador
{
    public static function digitos(?string $valor): string
    {
        return (string) preg_replace('/\D/', '', (string) $valor);
    }

    public static function cpfValido(?string $cpf): bool
    {
        $d = self::digitos($cpf);
        if (strlen($d) !== 11 || preg_match('/^(\d)\1{10}$/', $d) === 1) {
            return false;
        }
        foreach ([9, 10] as $n) {
            $soma = 0;
            for ($i = 0; $i < $n; ++$i) {
                $soma += (int) $d[$i] * ($n + 1 - $i);
            }
            $dv = ($soma * 10) % 11 % 10;
            if ((int) $d[$n] !== $dv) {
                return false;
            }
        }

        return true;
    }

    /**
     * CNPJ numérico (14 dígitos) ou alfanumérico (a partir de julho de 2026: 12 primeiras posições com letras ou
     * números e 2 dígitos verificadores numéricos). Cada caractere vale seu código ASCII menos 48; os pesos são os do
     * CNPJ numérico. Aceita com ou sem máscara (qualquer pontuação), letras em maiúsculas ou minúsculas.
     */
    public static function cnpjValido(?string $cnpj): bool
    {
        $c = strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', (string) $cnpj));
        if (preg_match('/^[0-9A-Z]{12}\d{2}$/', $c) !== 1 || preg_match('/^(\d)\1{13}$/', $c) === 1) {
            return false;
        }
        foreach ([12, 13] as $n) {
            $soma = 0;
            $peso = $n - 7;
            for ($i = 0; $i < $n; ++$i) {
                $soma += (\ord($c[$i]) - 48) * $peso--;
                if ($peso < 2) {
                    $peso = 9;
                }
            }
            $dv = $soma % 11 < 2 ? 0 : 11 - ($soma % 11);
            if ((int) $c[$n] !== $dv) {
                return false;
            }
        }

        return true;
    }

    /** Se o texto tem letras no lugar de número, é CNPJ alfanumérico (só CNPJ aceita letra). */
    public static function ehCnpjAlfanumerico(?string $valor): bool
    {
        $c = strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', (string) $valor));

        return preg_match('/^[0-9A-Z]{12}\d{2}$/', $c) === 1 && preg_match('/\D/', $c) === 1;
    }

    /**
     * CNPJ sem máscara, como vai gravado: o alfanumérico mantém as letras, em maiúsculas; qualquer outro texto fica só
     * com os dígitos. Não confere o dígito verificador ({@see self::cnpjValido()}).
     */
    public static function cnpjSemMascara(?string $valor): string
    {
        return self::ehCnpjAlfanumerico($valor)
            ? strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', (string) $valor))
            : self::digitos($valor);
    }
}
