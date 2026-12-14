<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

use App\Entity\Auth\User;
use App\MasterMed\Enum\AcaoSobreOChamado;

/**
 * O clique do Master em lançar o orçamento ou concluir o chamado `idNoMed` (a tela monta; o UseCase confere tudo).
 * `horas` e `valorDaHora` são os textos digitados na janela do orçamento (vírgula ou ponto); só o orçamento os lê.
 */
final class PedidoDeMudancaDoChamadoInput
{
    public function __construct(
        public readonly AcaoSobreOChamado $acao,
        public readonly int $idNoMed,
        public readonly User $pedidaPor,
        /** O Master confirmou na janela (só concluir exige). */
        public readonly bool $confirmada = false,
        public readonly string $horas = '',
        public readonly string $valorDaHora = '',
    ) {
    }
}
