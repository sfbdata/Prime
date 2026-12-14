<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

/**
 * Confere o domínio dos sites dos médicos (aba Configurações globais): só nome de domínio, em minúsculas, até 253
 * caracteres, com rótulos DNS (letras, números e hífen, sem hífen nas pontas, até 63 cada), pelo menos um ponto e
 * sem esquema, porta, caminho ou espaço. Maiúsculas são aceitas e normalizadas.
 */
final class DominioDosSites
{
    public const PADRAO = 'bluejus.com.br';
    public const TAMANHO_MAXIMO = 253;

    private const ROTULO = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/D';

    /** O domínio normalizado (minúsculas), ou `null` quando não é um nome de domínio válido. */
    public static function normalizar(string $texto): ?string
    {
        $dominio = mb_strtolower(trim($texto));
        if ($dominio === '' || \strlen($dominio) > self::TAMANHO_MAXIMO || !mb_check_encoding($dominio, 'ASCII')) {
            return null;
        }
        $rotulos = explode('.', $dominio);
        if (\count($rotulos) < 2) {
            return null;
        }
        foreach ($rotulos as $rotulo) {
            if (preg_match(self::ROTULO, $rotulo) !== 1) {
                return null;
            }
        }
        // O último rótulo (a terminação) não pode ser só número: "1.2.3.4" é endereço IP, não domínio.
        if (ctype_digit($rotulos[\count($rotulos) - 1])) {
            return null;
        }

        return $dominio;
    }

    /**
     * O nome que a coluna Site de Contas mostra (desenho 05, L349): o subdomínio de um endereço do BlueJus
     * (`teste-um.bluejus.com.br` vira `teste-um`); domínio próprio do médico fica inteiro; sem endereço, `null`.
     * `xbluejus.com.br` NÃO é do BlueJus: só vale o ponto antes do domínio.
     */
    public static function nomeCurto(?string $endereco, string $dominio = self::PADRAO): ?string
    {
        $endereco = trim((string) $endereco);
        if ($endereco === '') {
            return null;
        }
        $sufixo = '.' . $dominio;
        $minusculo = mb_strtolower($endereco);
        if (str_ends_with($minusculo, $sufixo) && \strlen($endereco) > \strlen($sufixo)) {
            return substr($endereco, 0, -\strlen($sufixo));
        }

        return $endereco;
    }
}
