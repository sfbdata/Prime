<?php

declare(strict_types=1);

namespace App\Recompensa\DTO;

use App\Recompensa\Entity\MovimentoDoCaixa;

/**
 * O bloco "CAIXA DE RECOMPENSAS" da seção (desenho 05 Perfis 1.2 VS 03.11.26): saldo, quanto falta cobrir o a pagar, o
 * repasse automático (percentual, receita de hoje e o valor que o botão "Repassar receita do mês" mandaria) e os últimos
 * movimentos.
 */
final readonly class CaixaDeRecompensasOutput
{
    /** @param list<MovimentoDoCaixa> $movimentos os mais recentes primeiro */
    public function __construct(
        public int $saldoCentavos,
        public int $aPagarCentavos,
        public int $percentual,
        public ?int $receitaCentavos,
        public ?int $repasseCentavos,
        public array $movimentos,
    ) {
    }

    /** O caixa não cobre o que os indicadores têm a receber. */
    public function falta(): bool
    {
        return $this->saldoCentavos < $this->aPagarCentavos;
    }

    /** @return array<string, mixed> */
    public function paraArray(): array
    {
        return [
            'saldoCentavos' => $this->saldoCentavos,
            'aPagarCentavos' => $this->aPagarCentavos,
            'falta' => $this->falta(),
            'pct' => $this->percentual,
            'receitaCentavos' => $this->receitaCentavos,
            'repasseCentavos' => $this->repasseCentavos,
            'movimentos' => array_map(static fn (MovimentoDoCaixa $m): array => [
                'em' => $m->getCriadoEm()->format(\DATE_ATOM),
                'descricao' => $m->getDescricao(),
                'tipo' => $m->getTipo(),
                'valorCentavos' => $m->getValorCentavos(),
            ], $this->movimentos),
        ];
    }
}
