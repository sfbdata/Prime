<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Traduz o código de recusa que o Med devolve a uma ordem (spec master-med 7.3) para o texto que o Master lê. Código
 * fora da lista, ausente ou ilegível vira "motivo não informado pelo Med": nunca o código cru.
 */
final class TradutorDosMotivosDaOrdem
{
    private const CONHECIDOS = ['conta_eliminada', 'em_quarentena', 'nao_encontrado', 'nao_suportada'];

    public function __construct(private readonly TranslatorInterface $tradutor)
    {
    }

    public function traduzir(?string $codigo): string
    {
        $chave = $codigo !== null && \in_array($codigo, self::CONHECIDOS, true) ? $codigo : 'desconhecido';

        return $this->tradutor->trans('master.med.pedido.motivo.' . $chave);
    }
}
