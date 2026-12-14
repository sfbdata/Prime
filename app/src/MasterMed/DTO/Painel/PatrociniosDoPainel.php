<?php

declare(strict_types=1);

namespace App\MasterMed\DTO\Painel;

/** A aba Patrocínio e publicidade inteira: as linhas, a receita do mês corrente e os alertas A5. */
final readonly class PatrociniosDoPainel
{
    /**
     * @param list<PatrocinioDoPainel> $linhas
     * @param list<AlertaDoPainel>     $alertas
     */
    public function __construct(
        public array $linhas = [],
        /** Soma do valor mensal dos patrocínios no ar cujo período toca o mês corrente, em centavos. */
        public int $receitaDoMesEmCentavos = 0,
        public array $alertas = [],
    ) {
    }
}
