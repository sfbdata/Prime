<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/** O pedido do "Pacote com link seguro" não serve (nenhum arquivo, mais de 50, ou arquivo que não é da conversa ou não está disponível): 422. */
final class PedidoDePacoteInvalido extends \RuntimeException
{
    public const NENHUM = 'whatsapp.pacote.erro.nenhum';
    public const DEMAIS = 'whatsapp.pacote.erro.demais';
    public const INDISPONIVEL = 'whatsapp.pacote.erro.indisponivel';

    /** @param self::* $chave a chave da tradução, que é o texto para a tela */
    public function __construct(public readonly string $chave)
    {
        parent::__construct($chave);
    }
}
