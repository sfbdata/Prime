<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

use App\MasterMed\Enum\SecaoDaConferencia;

/**
 * O retrato do Med lido inteiro e já conferido pela lista fechada (spec master-med 7.2(a) e 7.3), antes de tocar no
 * espelho. Cada item vira um {@see FatoDoMed} cujo `aconteceuEm` é o instante (UTC) em que o pedido da página dele
 * saiu; `inicioDaSecao` é o instante do pedido da primeira página de cada seção (a régua das remoções).
 */
final class RetratoDoMed
{
    /**
     * @param array<string, list<FatoDoMed>>          $itensPorSecao valor da seção => itens, na ordem lida
     * @param array<string, \DateTimeImmutable>       $inicioDaSecao valor da seção => instante da primeira página
     */
    public function __construct(
        public readonly array $itensPorSecao,
        public readonly array $inicioDaSecao,
        public readonly int $itensLidos,
    ) {
    }

    /** @return list<FatoDoMed> */
    public function itens(SecaoDaConferencia $secao): array
    {
        return $this->itensPorSecao[$secao->value] ?? [];
    }

    public function inicio(SecaoDaConferencia $secao): \DateTimeImmutable
    {
        return $this->inicioDaSecao[$secao->value] ?? throw new \LogicException('Seção sem leitura: ' . $secao->value);
    }

    public function secoesLidas(): int
    {
        return \count($this->inicioDaSecao);
    }
}
