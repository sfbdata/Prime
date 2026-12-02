<?php

declare(strict_types=1);

namespace App\Contribua\UseCase;

use App\Contribua\DTO\Solicitante;
use App\Contribua\Gateway\AssinaPorPix;
use App\Contribua\Gateway\FalhaNoGateway;
use App\Contribua\Gateway\GatewaysDeAssinatura;
use App\Contribua\Gateway\QrDoPix;
use App\Contribua\Repository\AssinaturaDeEspacoRepository;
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
    ) {
    }

    /**
     * @return array{encontrado: bool, qr: ?QrDoPix} `encontrado` falso: o pedido não é Pix deste escritório; `qr` nulo:
     *                                                nenhuma cobrança aberta (já paga ou ainda sendo gerada)
     */
    public function executar(Solicitante $quem, int $pedidoId): array
    {
        if (!$quem->ehPrimario) {
            throw new \DomainException('Quem amplia o espaço é o usuário primário do escritório.');
        }
        $pedido = $this->assinaturas->doEscritorio($quem->tenantId(), $pedidoId);
        $gateway = $pedido === null ? null : $this->gateways->porCodigo($pedido->getGateway());
        if ($pedido === null || !$pedido->porPix() || $pedido->getIdDaAssinatura() === null || !$gateway instanceof AssinaPorPix) {
            return ['encontrado' => false, 'qr' => null];
        }

        try {
            return ['encontrado' => true, 'qr' => $gateway->qrDoPix($pedido->getIdDaAssinatura())];
        } catch (FalhaNoGateway $falha) {
            $this->logger->error('Contribua: o gateway não devolveu o QR do Pix', ['pedido' => $pedido->getId(), 'erro' => $falha->getMessage()]);

            throw new \DomainException(IniciarAssinaturaUseCase::FALHA_NO_GATEWAY, 0, $falha);
        }
    }
}
