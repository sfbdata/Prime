<?php

declare(strict_types=1);

namespace App\Master\DTO;

use App\Entity\Auth\User;
use App\Master\Enum\ProdutoDoMaster;

final readonly class RemoverMasterInput
{
    public function __construct(
        /** Quem remove: só o Master primário (M3). */
        public User $ator,
        /** Id do Master secundário (ou do Master Med) a remover (rota /master/masters/{userId}/remover). */
        public int $alvoId,
        /** Produto da linha (spec master-med §4c, P5): sem produto no POST, BlueJus, como antes. */
        public ProdutoDoMaster $produto = ProdutoDoMaster::BlueJus,
    ) {
    }
}
