<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/**
 * O pedido da aba Conexão veio com um campo fora da regra (PIN, número, horário, texto, nome ou foto). A mensagem é a
 * chave do catálogo (`whatsapp.conexao.recusa.*`), sem o valor recebido. Vira 422.
 */
final class PedidoDaConexaoInvalido extends \RuntimeException
{
    public function __construct(string $chave)
    {
        parent::__construct($chave);
    }
}
