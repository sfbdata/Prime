<?php

declare(strict_types=1);

namespace App\Contribua\Gateway;

/**
 * Opcional: o gateway assina o espaço por Pix recorrente (Pix Automático), ao lado do cartão (spec
 * docs/specs/contribua-pix-automatico-m12-1.md). Hoje só o Asaas, pela "oferta automática em assinaturas": a
 * assinatura nasce com `billingType` PIX e a primeira cobrança traz o QR composto, que paga a primeira mensalidade e
 * autoriza o débito das próximas no banco do pagador.
 *
 * Depois de criada, a assinatura por Pix é uma assinatura como a do cartão: `consultar`, `cancelar`, `alterarValor`
 * e os avisos do `GatewayDeAssinatura` valem para as duas.
 */
interface AssinaPorPix
{
    /**
     * Cria o cliente (ou reaproveita) e a assinatura mensal por Pix. O documento do pagador é obrigatório.
     * Se o gateway não criar a assinatura como Pix (conta sem Pix Automático liberado), desfaz o que criou e lança
     * `PixRecorrenteIndisponivel`; se não conseguir desfazer, o id vem em `assinaturaNaoApagada`. Chamar de novo com a
     * mesma referência devolve a assinatura Pix viva que já existe (não cria outra).
     *
     * @throws FalhaNoGateway
     * @throws PixRecorrenteIndisponivel
     */
    public function assinarPorPix(PedidoDeCheckout $pedido): AssinaturaPorPix;

    /**
     * O QR da cobrança em aberto da assinatura, para reabrir a tela de autorização. Null quando nenhuma cobrança
     * está aberta (já pagou, ou a assinatura acabou).
     *
     * @throws FalhaNoGateway
     */
    public function qrDoPix(string $idDaAssinatura): ?QrDoPix;
}
