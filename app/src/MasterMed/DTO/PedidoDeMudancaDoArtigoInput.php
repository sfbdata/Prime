<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

use App\Entity\Auth\User;
use App\MasterMed\Enum\AcaoSobreOArtigo;

/**
 * O clique do Master em liberar ou bloquear o artigo `idNoMed` (a tela monta; o UseCase confere tudo). `motivo` é o código
 * escolhido na janela; só o bloqueio o lê.
 */
final class PedidoDeMudancaDoArtigoInput
{
    public function __construct(
        public readonly AcaoSobreOArtigo $acao,
        public readonly int $idNoMed,
        public readonly User $pedidaPor,
        public readonly string $motivo = '',
    ) {
    }
}
