<?php

declare(strict_types=1);

namespace App\Contribua\UseCase;

use App\Contribua\DTO\Solicitante;
use App\Contribua\Gateway\AssinaPorPix;
use App\Contribua\Gateway\FalhaNoGateway;
use App\Contribua\Gateway\GatewaysDeAssinatura;
use App\Contribua\Gateway\QrDoPix;
use App\Contribua\Gateway\SituacaoDaAssinatura;
use App\Contribua\Repository\AssinaturaDeEspacoRepository;
use App\Contribua\Service\PrazoDoPix;
use Psr\Log\LoggerInterface;

/**
 * Reabre o QR do Pix recorrente (passo 2 do checkout): o QR não é guardado, o gateway o devolve enquanto a cobrança está
 * aberta. A posse é pelo escritório da sessão: pedido de outro escritório, de cartão ou inexistente é o mesmo "não achei".
 */
final class VerQrDoPixUseCase
{
    public function __construct(
        private readonly AssinaturaDeEspacoRepository $assinaturas,
        private readonly GatewaysDeAssinatura $gateways,
        private readonly LoggerInterface $logger,
        private readonly PrazoDoPix $prazo,
    ) {
    }

    /**
     * @return array{encontrado: bool, qr: ?QrDoPix, segundosRestantes: ?int} `encontrado` falso: o pedido não é Pix deste
     *                                                escritório; `qr` nulo: nenhuma cobrança aberta (já paga ou ainda sendo gerada);
     *                                                `segundosRestantes`: o tempo limite que falta, contado no servidor (reabrir o
     *                                                QR continua a contagem); nulo se o pedido já não aguarda pagamento
     */
    public function executar(Solicitante $quem, int $pedidoId): array
    {
        if (!$quem->ehPrimario) {
            throw new \DomainException('Quem amplia o espaço é o usuário primário do escritório.');
        }
        $pedido = $this->assinaturas->doEscritorio($quem->tenantId(), $pedidoId);
        $gateway = $pedido === null ? null : $this->gateways->porCodigo($pedido->getGateway());
        if ($pedido === null || !$pedido->porPix() || $pedido->getIdDaAssinatura() === null || !$gateway instanceof AssinaPorPix) {
            return ['encontrado' => false, 'qr' => null, 'segundosRestantes' => null];
        }

        try {
            $segundos = $pedido->getSituacao() === SituacaoDaAssinatura::Aguardando ? $this->prazo->segundosRestantes($pedido) : null;

            return ['encontrado' => true, 'qr' => $gateway->qrDoPix($pedido->getIdDaAssinatura()), 'segundosRestantes' => $segundos];
        } catch (FalhaNoGateway $falha) {
            $this->logger->error('Contribua: o gateway não devolveu o QR do Pix', ['pedido' => $pedido->getId(), 'erro' => $falha->getMessage()]);

            throw new \DomainException(IniciarAssinaturaUseCase::FALHA_NO_GATEWAY, 0, $falha);
        }
    }
}
