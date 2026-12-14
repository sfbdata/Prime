<?php

declare(strict_types=1);

namespace App\MasterMed\DTO\Painel;

/**
 * Uma linha da aba Indicações do Med (spec master-med 4 regra 10; desenho 21, V.ind): quem indicou, o indicado (único
 * texto que vem do Med), a data, o prêmio e a situação. Nunca o e-mail do convite.
 */
final readonly class IndicacaoDoPainel
{
    public function __construct(
        public ?string $quemIndicou,
        public string $nomeDoIndicado,
        public \DateTimeImmutable $data,
        /** Valor de `SituacaoDaIndicacao`. */
        public string $situacao,
    ) {
    }

    /** Conta criada rende o destaque na vitrine por 30 dias; convite enviado ainda não rende prêmio. */
    public function temPremio(): bool
    {
        return $this->situacao === 'conta_criada';
    }
}
