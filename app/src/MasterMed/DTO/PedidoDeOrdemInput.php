<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

use App\Entity\Auth\User;
use App\MasterMed\Entity\MedArtigo;
use App\MasterMed\Entity\MedAviso;
use App\MasterMed\Entity\MedChamado;
use App\MasterMed\Entity\MedPatrocinio;
use App\MasterMed\Entity\MedRecompensaConcedida;

/**
 * O pedido de uma ordem do Master ao Med (spec master-med 7.3), montado pela tela (P5 em diante). `dados` segue a
 * lista fechada do tipo ({@see \App\MasterMed\Service\ListaFechadaDasOrdens}), que o UseCase confere antes de gravar.
 * `pedidaPor` nulo é o Sistema (a concessão automática de recompensa, sem usuário).
 */
final class PedidoDeOrdemInput
{
    /** @param array<array-key, mixed> $dados */
    public function __construct(
        public readonly string $tipo,
        public readonly ?int $idDaContaNoMed,
        public readonly array $dados,
        public readonly ?User $pedidaPor,
        /** Só nas ordens sobre um chamado: ele guarda a ordem como a última dele, na mesma gravação. */
        public readonly ?MedChamado $chamado = null,
        /** Só nas ordens sobre um patrocínio: ele guarda a ordem como a última dele, na mesma gravação. */
        public readonly ?MedPatrocinio $patrocinio = null,
        /** Só em `recompensa.conceder`: a concessão (nova ou já gravada) guarda a ordem e conta o pedido, na mesma gravação. */
        public readonly ?MedRecompensaConcedida $recompensa = null,
        /** Só nas ordens sobre um artigo: ele guarda a ordem como a última dele, na mesma gravação. */
        public readonly ?MedArtigo $artigo = null,
        /** Só em `aviso.publicar` feito pela tela: o aviso novo é gravado na mesma gravação da ordem e guarda a ordem. */
        public readonly ?MedAviso $aviso = null,
    ) {
    }
}
