<?php

declare(strict_types=1);

namespace App\MasterMed\DTO\Painel;

/**
 * Uma conta viva nas abas Planos e armazenamento, Financeiro e Desempenho dos sites: consumo e limites do espelho.
 * Nada clínico, nunca e-mail.
 */
final readonly class ConsumoDaContaDoPainel
{
    public function __construct(
        public ?string $nome,
        public string $iniciais,
        /** "CRM/UF número" da inscrição principal, ou `null`. */
        public ?string $crm,
        public ?string $rqe,
        /** Valor de `SituacaoDaConta`: `ativa`, `em_teste` ou `suspensa`. */
        public string $situacao,
        public float $usadoEmGb,
        /** Limite em GB, ou `null` quando o Med não informou limite maior que zero. */
        public ?float $limiteEmGb,
        /** Uso sobre o limite em %, no máximo 100; `null` sem limite. */
        public ?int $percentual,
        public int $usuariosAtivos,
        public ?int $limiteDeUsuarios,
        /** Valor de `ModalidadeDoAtendimento` ou `null`. */
        public ?string $modalidade,
        /** Valor de `SituacaoDaAgenda` ou `null`. */
        public ?string $agenda,
        /** Orçamentos aceitos no mês corrente nesta conta, em centavos (Financeiro); zero quando não há. */
        public float $ajustesDoMesEmCentavos = 0.0,
    ) {
    }
}
