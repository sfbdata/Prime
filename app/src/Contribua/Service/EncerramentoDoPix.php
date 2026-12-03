<?php

declare(strict_types=1);

namespace App\Contribua\Service;

use App\Contribua\Entity\AssinaturaDeEspaco;
use App\Contribua\Enum\DesfechoDoPix;
use App\Contribua\Gateway\FalhaNoGateway;
use App\Contribua\Gateway\GatewayDeAssinatura;
use App\Contribua\Gateway\SituacaoDaAssinatura;
use App\Contribua\Repository\AssinaturaDeEspacoRepository;
use Psr\Log\LoggerInterface;

/**
 * Encerra um Pix recorrente que aguarda pagamento, com a segurança da Q5 (spec contribua-pix-automatico-m12-1): serve ao
 * Pix abandonado (outro plano ou cartão) e ao Pix vencido (tempo limite). Só cancela depois de o gateway confirmar que nada
 * foi pago (a reconsulta é aplicada: se veio pago, o pedido vira Ativa).
 *
 * Janela de corrida: um pagamento entre a consulta e o cancelamento. Depois do DELETE o gateway é lido de novo: se há mês
 * pago, ele é aplicado (o espaço vale até o fim do período pago) e nada é dado como cancelado; senão o pedido local vira
 * Cancelada. Falha em qualquer chamada ao gateway ({@see FalhaNoGateway}) sobe a quem chamou, com o pedido ainda Aguardando
 * (o aviso do gateway ou a próxima tentativa, que reconsulta, acham a verdade): sem saber se houve pagamento, nada muda.
 */
final class EncerramentoDoPix
{
    public function __construct(
        private readonly AtualizacaoDaAssinatura $atualizacao,
        private readonly AssinaturaDeEspacoRepository $assinaturas,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @throws FalhaNoGateway o gateway não respondeu: nada foi alterado além do que a reconsulta já aplicou */
    public function encerrar(GatewayDeAssinatura $gateway, AssinaturaDeEspaco $pedido): DesfechoDoPix
    {
        $id = (string) $pedido->getIdDaAssinatura();
        $agora = $this->atualizacao->reconsultar($gateway, $id);
        if ($agora?->getSituacao() !== SituacaoDaAssinatura::Aguardando) {
            return self::desfechoDe($agora);
        }
        $gateway->cancelar($id);

        return $this->fecharCancelado($gateway, $pedido, $id);
    }

    /** O desfecho de um pedido que já não aguarda: Ativa e mês pago são Pago; cancelada sem pagamento é Cancelado. */
    public static function desfechoDe(?AssinaturaDeEspaco $pedido): DesfechoDoPix
    {
        if ($pedido === null) {
            return DesfechoDoPix::Outro;
        }
        $situacao = $pedido->getSituacao();
        if ($situacao === SituacaoDaAssinatura::Ativa) {
            return DesfechoDoPix::Pago;
        }
        if ($situacao !== SituacaoDaAssinatura::Cancelada) {
            return DesfechoDoPix::Outro;
        }
        $pagaAte = $pedido->getPagaAte();

        return $pagaAte !== null && $pagaAte > new \DateTimeImmutable() ? DesfechoDoPix::Pago : DesfechoDoPix::Cancelado;
    }

    private function fecharCancelado(GatewayDeAssinatura $gateway, AssinaturaDeEspaco $pedido, string $id): DesfechoDoPix
    {
        $depois = $gateway->consultar($id);
        if ($depois->pagaAte !== null) {
            $this->logger->warning('Contribua: Pix pago durante o cancelamento do abandonado', ['pedido' => $pedido->getId()]);
            $this->atualizacao->aplicar($gateway, $depois, $pedido);

            return DesfechoDoPix::Pago;
        }
        $pedido->cancelar();
        $this->assinaturas->salvar($pedido, flush: true);

        return DesfechoDoPix::Cancelado;
    }
}
