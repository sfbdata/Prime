<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

use App\Whatsapp\Meta\FalhaNaMeta;

/**
 * A Meta recusou ou não respondeu um passo da aba Conexão. A mensagem é a chave do catálogo, em texto simples: a
 * mensagem crua da Meta nunca chega à tela. O código da Meta fica em `codigoDaMeta`, só para o log. Vira 502.
 */
final class MetaNaoConcluiuOPedido extends \RuntimeException
{
    public const CHAVE = 'whatsapp.conexao.recusa.meta';

    public function __construct(
        public readonly int $codigoDaMeta,
        public readonly string $passo,
        ?FalhaNaMeta $anterior = null,
    ) {
        parent::__construct(self::CHAVE, 0, $anterior);
    }
}
