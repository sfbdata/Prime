<?php

declare(strict_types=1);

namespace App\ServiceDesk\Enum;

/**
 * As cinco chaves do cartão "Cobrança do Service Desk" do Painel do Master (desenho 05 Perfis 1.2 VS 03.11.26). O valor
 * é o nome na rota e na `configuracao_global` (`serviceDesk.<valor>`).
 *
 * Padrão quando o Master ainda não gravou nada: só a cobrança em si começa DESLIGADA (hoje o Service Desk não cobra;
 * ligar é decisão do Master); o aceite e as três formas de pagamento começam ligados.
 */
enum ChaveDaCobranca: string
{
    case Cobrar = 'cobrar';
    case PedirAceite = 'pedirAceite';
    case Cartao = 'cartao';
    case Pix = 'pix';
    case Saldo = 'saldo';

    public function padrao(): bool
    {
        return self::Cobrar !== $this;
    }
}
