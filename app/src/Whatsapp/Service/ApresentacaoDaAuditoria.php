<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Whatsapp\Enum\CategoriaDaTrilha;

/**
 * Ícone e cor de cada categoria da trilha na janela "Auditoria e registro de uso" (desenho 22, inventário 7.6 item 4 e
 * T5, `audCats`). Os 8 primeiros são os KPIs, nesta ordem; os demais só aparecem nas linhas. O rótulo vem da tradução
 * `whatsapp.auditoria.categoria.<valor>`.
 */
final class ApresentacaoDaAuditoria
{
    /** @var array<string, array{icone: string, cor: string}> */
    public const CATEGORIAS = [
        'resp' => ['icone' => 'bi-send', 'cor' => '#0a6fa0'],
        'apag' => ['icone' => 'bi-trash3', 'cor' => '#a3232b'],
        'exp' => ['icone' => 'bi-box-arrow-up-right', 'cor' => '#8a5a00'],
        'down' => ['icone' => 'bi-download', 'cor' => '#8a5a00'],
        'enc' => ['icone' => 'bi-arrow-right-short', 'cor' => '#8a5a00'],
        'imp' => ['icone' => 'bi-upload', 'cor' => '#8a5a00'],
        'env' => ['icone' => 'bi-megaphone', 'cor' => '#8a5a00'],
        'bloq' => ['icone' => 'bi-slash-circle', 'cor' => '#a3232b'],
        'pasta' => ['icone' => 'bi-folder-check', 'cor' => '#1b7a4b'],
        'conf' => ['icone' => 'bi-sliders', 'cor' => '#5b7383'],
        'geral' => ['icone' => 'bi-dot', 'cor' => '#5b7383'],
    ];

    /** Os 8 KPIs fixos do desenho, na ordem. */
    public const KPIS = ['resp', 'apag', 'exp', 'down', 'enc', 'imp', 'env', 'bloq'];

    private function __construct()
    {
    }

    /** @return array{icone: string, cor: string} */
    public static function de(CategoriaDaTrilha $categoria): array
    {
        return self::CATEGORIAS[$categoria->value];
    }
}
