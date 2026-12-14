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
    private const CONHECIDOS = ['conta_eliminada', 'em_quarentena', 'nao_encontrado', 'nao_suportada', 'tipo_sem_orcamento'];

    public function __construct(private readonly TranslatorInterface $tradutor)
    {
    }

    /**
     * `$doChamado` e `$doPatrocinio`: a ordem era sobre um chamado ou um patrocínio, então "não encontrado" fala dele e não
     * da conta.
     */
    public function traduzir(?string $codigo, bool $doChamado = false, bool $doPatrocinio = false): string
    {
        $chave = $codigo !== null && \in_array($codigo, self::CONHECIDOS, true) ? $codigo : 'desconhecido';
        if ($doChamado && $chave === 'nao_encontrado') {
            $chave = 'nao_encontrado_chamado';
        }
        if ($doPatrocinio && $chave === 'nao_encontrado') {
            $chave = 'nao_encontrado_patrocinio';
        }

        return $this->tradutor->trans('master.med.pedido.motivo.' . $chave);
    }
}
