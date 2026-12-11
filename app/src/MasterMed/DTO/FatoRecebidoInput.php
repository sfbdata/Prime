<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

/**
 * Um pedido à API 1 que já passou pela assinatura (spec master-med 7.1): a chave que assinou, o identificador da
 * mensagem do cabeçalho (confiável só depois da assinatura) e o corpo cru.
 */
final class FatoRecebidoInput
{
    public function __construct(
        public readonly string $idDaChave,
        public readonly string $idDaMensagem,
        public readonly string $corpo,
    ) {
    }
}
