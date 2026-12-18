<?php

declare(strict_types=1);

namespace App\Profile\Preferencia;

/**
 * Catálogo dos 13 atalhos da barra do topo (Configurações, "Menu superior"; spec menu-config-guia-m11-m12, §3).
 * Quem decide chave, ordem padrão e quais vêm ligados é este catálogo; o repositório de preferências não valida.
 */
final class AtalhosDoTopo
{
    /**
     * As chaves, na ordem padrão do desenho. O WhatsApp (spec whatsapp-api-oficial-1812, §3) fica ao lado do Trabalho
     * Externo e entra ligado no padrão; só aparece para quem passa pelas três travas dele.
     */
    public const CHAVES = ['expediente', 'demandas', 'metas', 'push', 'assinatura', 'agenda', 'trabalho', 'whatsapp', 'painel', 'ponto', 'voto', 'calculo', 'servicedesk'];

    /** Ligados no padrão: os 8 primeiros (os 7 do desenho e o WhatsApp). */
    public const LIGADOS_NO_PADRAO = 8;

    /** @return list<array{k: string, on: bool}> */
    public static function padrao(): array
    {
        $lista = [];
        foreach (self::CHAVES as $i => $chave) {
            $lista[] = ['k' => $chave, 'on' => $i < self::LIGADOS_NO_PADRAO];
        }

        return $lista;
    }

    /**
     * Leitura tolerante do valor gravado: descarta chave desconhecida e repetida, acrescenta no fim a que faltar, com a
     * marca do padrão (como no desenho; o modal só manda os atalhos que a pessoa vê); sem nenhuma ligada (ou valor que não é lista), o padrão.
     *
     * @return list<array{k: string, on: bool}>
     */
    public static function normalizar(mixed $valor): array
    {
        if (!is_array($valor)) {
            return self::padrao();
        }

        $lista = [];
        $vistas = [];
        foreach ($valor as $item) {
            if (!is_array($item) || !is_string($item['k'] ?? null)) {
                continue;
            }
            $chave = $item['k'];
            if (!in_array($chave, self::CHAVES, true) || isset($vistas[$chave])) {
                continue;
            }
            $vistas[$chave] = true;
            $lista[] = ['k' => $chave, 'on' => ($item['on'] ?? false) === true];
        }
        foreach (self::CHAVES as $i => $chave) {
            if (!isset($vistas[$chave])) {
                $lista[] = ['k' => $chave, 'on' => $i < self::LIGADOS_NO_PADRAO];
            }
        }

        foreach ($lista as $item) {
            if ($item['on']) {
                return $lista;
            }
        }

        return self::padrao();
    }

    /**
     * Validação estrita da gravação.
     *
     * @return list<array{k: string, on: bool}>
     *
     * @throws \InvalidArgumentException quando o valor não é uma lista válida
     */
    public static function exigirValido(mixed $valor): array
    {
        if (!is_array($valor) || !array_is_list($valor) || count($valor) > count(self::CHAVES)) {
            throw new \InvalidArgumentException('lista');
        }

        $lista = [];
        $vistas = [];
        $algumLigado = false;
        foreach ($valor as $item) {
            if (!is_array($item) || !is_string($item['k'] ?? null) || !is_bool($item['on'] ?? null)) {
                throw new \InvalidArgumentException('item');
            }
            if (!in_array($item['k'], self::CHAVES, true) || isset($vistas[$item['k']])) {
                throw new \InvalidArgumentException('chave');
            }
            $vistas[$item['k']] = true;
            $algumLigado = $algumLigado || $item['on'];
            $lista[] = ['k' => $item['k'], 'on' => $item['on']];
        }
        if (!$algumLigado) {
            throw new \InvalidArgumentException('nenhuma ligada');
        }

        return $lista;
    }
}
