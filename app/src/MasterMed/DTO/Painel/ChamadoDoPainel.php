<?php

declare(strict_types=1);

namespace App\MasterMed\DTO\Painel;

/**
 * Uma linha da aba Chamados e orçamentos (spec master-med 4 regra 11; desenho 21, V.sd). Só metadados: o assunto é o
 * único texto do chamado que chega do Med (nunca o corpo nem a resposta). Valor e horas saem do orçamento do espelho.
 */
final readonly class ChamadoDoPainel
{
    public function __construct(
        public int $idNoMed,
        public string $assunto,
        public ?string $nomeDoMedico,
        /** Valor de `TipoDoChamado`. */
        public string $tipo,
        public \DateTimeImmutable $abertoEm,
        /** Valor de `SituacaoDoChamado` (a tela não tem coluna de situação; serve ao alerta e à regra das ações). */
        public string $situacao,
        /** Horas do orçamento (minutos sobre 60, até duas casas), ou `null` sem orçamento ("a avaliar"). */
        public ?float $horas,
        public ?int $valorDaHoraCentavos,
        /** Minutos x valor da hora / 60, arredondado ao centavo; `null` sem orçamento. */
        public ?float $valorEmCentavos,
        /** "Lançar ou revisar orçamento" cabe: ajuste personalizado, não concluído e não aprovado pelo médico. */
        public bool $podeOrcar,
        /** As horas e o valor da hora que a janela do orçamento mostra (atual, ou 4 e 180), já no formato digitado. */
        public string $horasNaJanela,
        public string $valorNaJanela,
        /** O estado do último pedido do Master sobre este chamado (sem nunca decifrar a ordem). */
        public PedidoDaContaDoPainel $pedido,
        /** Assunto e médico em minúsculas; a tela soma o nome do tipo, que ela traduz. */
        public string $busca,
    ) {
    }
}
