<?php

declare(strict_types=1);

namespace App\Master\Enum;

use App\Master\Service\RegraDosMasters;

/**
 * Produto que o Master promovido (ou removido) administra (spec docs/specs/master-med-perfil-e-casca.md §4c, P1 a P5).
 *
 * Valor fechado: o MastersDoSistemaController converte o campo `produto` do POST com `tryFrom`; valor desconhecido é
 * recusado, nunca tratado como BlueJus. Campo ausente vale BlueJus (o POST de antes continua fazendo o que fazia).
 *
 * O papel global de cada produto mora aqui, num lugar só: o BlueJus dá e tira `ROLE_SUPER_ADMIN` (Master secundário);
 * o Med dá e tira SÓ `ROLE_MASTER_MED` e nunca toca `ROLE_SUPER_ADMIN` nem `ROLE_MASTER_PRIMARIO` (MM2, P3, P5).
 */
enum ProdutoDoMaster: string
{
    /** Master do BlueJus: os poderes do sistema (o bypass do ROLE_SUPER_ADMIN). */
    case BlueJus = 'bluejus';
    /** Master Med: administra só o Med BlueJus. */
    case Med = 'med';

    /** O único papel que promover dá e remover tira, neste produto. */
    public function papel(): string
    {
        return match ($this) {
            self::BlueJus => RegraDosMasters::PAPEL_MASTER,
            self::Med => RegraDosMasters::PAPEL_MASTER_MED,
        };
    }
}
