<?php

declare(strict_types=1);

namespace App\MasterMed\DTO\Painel;

/**
 * Uma linha da aba Indicações do Med (spec master-med 4 regra 10; desenho 21, V.ind): quem indicou, o indicado (único
 * texto que vem do Med), a data, o prêmio e a situação. Nunca o e-mail do convite. O prêmio é o da posição da indicação
 * entre as convertidas da conta (P8b).
 */
final readonly class IndicacaoDoPainel
{
    public function __construct(
        public ?string $quemIndicou,
        public string $nomeDoIndicado,
        public \DateTimeImmutable $data,
        /** Valor de `SituacaoDaIndicacao`. */
        public string $situacao,
        /**
         * O valor de `RecompensaDoMed` que esta indicação rende: só a 1ª, a 3ª e a 5ª indicação convertida da conta (por
         * data e id) têm prêmio, porque cada recompensa é concedida uma vez por conta; nas outras, nulo.
         */
        public ?string $premio = null,
        /** O prêmio ainda não foi confirmado pelo Med: a linha diz "aguardando o Med". */
        public bool $premioAguardando = false,
    ) {
    }

    /** Conta criada é a indicação que virou conta (o selo verde); convite enviado ainda não rende prêmio. */
    public function temPremio(): bool
    {
        return $this->situacao === 'conta_criada';
    }
}
