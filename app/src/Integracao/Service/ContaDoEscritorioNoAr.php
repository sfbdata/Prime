<?php

declare(strict_types=1);

namespace App\Integracao\Service;

use App\Entity\Tenant\Tenant;
use App\Integracao\Exception\EscritorioForaDoArException;
use App\Tenant\Service\BloqueioPorPedidoDeExclusao;

/**
 * A API do FinBlue só atende escritório no ar (contrato §4.1): a conta suspensa ou excluída pelo Master
 * (`isActive` falso, a mesma regra da barreira (a) de {@see \App\Tenant\Service\BarreirasDoEscritorio}) e a conta
 * suspensa a pedido do primário (pedido de exclusão pendente) não entregam pastas nem trocam código por token.
 * Desvincular segue liberado: o FinBlue pode desfazer o vínculo de uma conta fora do ar.
 */
final class ContaDoEscritorioNoAr
{
    public function __construct(
        private readonly BloqueioPorPedidoDeExclusao $bloqueioPorPedido,
    ) {
    }

    /** @throws EscritorioForaDoArException */
    public function exigir(Tenant $escritorio): void
    {
        $id = $escritorio->getId();
        if ($escritorio->isActive() !== true || ($id !== null && $this->bloqueioPorPedido->suspensaAPedido($id))) {
            throw new EscritorioForaDoArException();
        }
    }
}
