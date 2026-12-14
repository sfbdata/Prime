<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

use App\Entity\Auth\User;
use App\MasterMed\Enum\AcaoSobreOPatrocinio;

/** O clique do Master em ligar ou desligar o patrocínio `id` (o id do BlueJus, o mesmo que vai ao Med). */
final class PedidoDeMudancaDoPatrocinioInput
{
    public function __construct(
        public readonly AcaoSobreOPatrocinio $acao,
        public readonly int $id,
        public readonly User $pedidaPor,
    ) {
    }
}
