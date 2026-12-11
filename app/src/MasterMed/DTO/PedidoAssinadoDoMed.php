<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

use Symfony\Component\HttpFoundation\Request;

/**
 * O que a conferência da assinatura precisa de um pedido do Med (spec master-med 7.0): os quatro cabeçalhos, o
 * método, o caminho com a consulta exatamente como pedido (sem decodificar) e o corpo cru.
 */
final class PedidoAssinadoDoMed
{
    public function __construct(
        public readonly ?string $chave,
        public readonly ?string $instante,
        public readonly ?string $mensagem,
        public readonly ?string $assinatura,
        public readonly string $metodo,
        public readonly string $caminhoComConsulta,
        public readonly string $corpo,
    ) {
    }

    public static function daRequisicao(Request $request, string $corpo): self
    {
        return new self(
            $request->headers->get('X-Bluejus-Chave'),
            $request->headers->get('X-Bluejus-Instante'),
            $request->headers->get('X-Bluejus-Mensagem'),
            $request->headers->get('X-Bluejus-Assinatura'),
            $request->getMethod(),
            $request->getRequestUri(),
            $corpo,
        );
    }
}
