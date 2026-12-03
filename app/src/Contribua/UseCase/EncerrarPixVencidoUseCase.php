<?php

declare(strict_types=1);

namespace App\Contribua\UseCase;

use App\Contribua\DTO\PixNoPrazo;
use App\Contribua\DTO\Solicitante;
use App\Contribua\Entity\AssinaturaDeEspaco;
use App\Contribua\Enum\DesfechoDoPix;
use App\Contribua\Enum\EstadoDoPixNoPrazo;
use App\Contribua\Gateway\FalhaNoGateway;
use App\Contribua\Gateway\GatewaysDeAssinatura;
use App\Contribua\Gateway\SituacaoDaAssinatura;
use App\Contribua\Repository\AssinaturaDeEspacoRepository;
use App\Contribua\Service\EncerramentoDoPix;
use App\Contribua\Service\PrazoDoPix;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Tempo limite do Pix recorrente (spec contribua-pix-automatico-m12-1, seção "Tempo limite do Pix"): quando a contagem da
 * tela zera, ou a conciliação periódica passa, o servidor confere o prazo (60 minutos de `criada_em`), consulta o gateway
 * e só cancela se nada foi pago ({@see EncerramentoDoPix}, a mesma segurança do Pix abandonado). Pix pago ou com autorização
 * Ativa no banco nunca é cancelado por prazo. Gateway fora do ar: nada muda e a próxima tentativa refaz.
 *
 * Usa a mesma trava por escritório do `IniciarAssinaturaUseCase`: encerrar e pedir outro QR não correm juntos.
 */
final class EncerrarPixVencidoUseCase
{
    public function __construct(
        private readonly AssinaturaDeEspacoRepository $assinaturas,
        private readonly GatewaysDeAssinatura $gateways,
        private readonly EncerramentoDoPix $encerramento,
        private readonly PrazoDoPix $prazo,
        private readonly Connection $conexao,
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @return PixNoPrazo|null null: o pedido não é Pix deste escritório (a rota responde 404) */
    public function executar(Solicitante $quem, int $pedidoId): ?PixNoPrazo
    {
        if (!$quem->ehPrimario) {
            throw new \DomainException('Quem amplia o espaço é o usuário primário do escritório.');
        }
        $pedido = $this->assinaturas->doEscritorio($quem->tenantId(), $pedidoId);
        if ($pedido === null || !$pedido->porPix() || $pedido->getIdDaAssinatura() === null) {
            return null;
        }

        return $this->encerrarVencido($pedido);
    }

    /** A rota da tela: espera a trava do escritório (como o iniciar). */
    public function encerrarVencido(AssinaturaDeEspaco $pedido): PixNoPrazo
    {
        $tenantId = (int) $pedido->getTenant()->getId();
        $this->conexao->executeStatement('SELECT pg_advisory_lock(?, ?)', [IniciarAssinaturaUseCase::TRAVA, $tenantId]);

        return $this->decidirTravado($pedido, $tenantId);
    }

    /**
     * A conciliação (sem pessoa logada; a posse vem do pedido, lido do próprio escritório): com a trava do escritório ocupada
     * não espera, devolve null e o pedido fica para a próxima rodada.
     */
    public function encerrarVencidoSeLivre(AssinaturaDeEspaco $pedido): ?PixNoPrazo
    {
        $tenantId = (int) $pedido->getTenant()->getId();
        if (!$this->conexao->fetchOne('SELECT pg_try_advisory_lock(?, ?)', [IniciarAssinaturaUseCase::TRAVA, $tenantId])) {
            return null;
        }

        return $this->decidirTravado($pedido, $tenantId);
    }

    /** Com a trava já tomada: decide e a solta no fim. */
    private function decidirTravado(AssinaturaDeEspaco $pedido, int $tenantId): PixNoPrazo
    {
        try {
            $this->em->refresh($pedido);

            return $this->decidir($pedido);
        } finally {
            $this->conexao->executeStatement('SELECT pg_advisory_unlock(?, ?)', [IniciarAssinaturaUseCase::TRAVA, $tenantId]);
        }
    }

    private function decidir(AssinaturaDeEspaco $pedido): PixNoPrazo
    {
        if ($pedido->getSituacao() !== SituacaoDaAssinatura::Aguardando) {
            return self::estadoDe(EncerramentoDoPix::desfechoDe($pedido));
        }
        if (!$this->prazo->venceu($pedido)) {
            return new PixNoPrazo(EstadoDoPixNoPrazo::NoPrazo, $this->prazo->segundosRestantes($pedido));
        }
        if (EncerramentoDoPix::autorizado($pedido)) {
            return new PixNoPrazo(EstadoDoPixNoPrazo::Autorizado);
        }
        $gateway = $this->gateways->porCodigo($pedido->getGateway());
        if ($gateway === null) {
            return new PixNoPrazo(EstadoDoPixNoPrazo::Indefinido);
        }
        try {
            return self::estadoDe($this->encerramento->encerrar($gateway, $pedido, respeitarAutorizacao: true));
        } catch (FalhaNoGateway $falha) {
            $this->logger->error('Contribua: o Pix vencido não foi encerrado (gateway sem resposta)', ['pedido' => $pedido->getId(), 'erro' => $falha->getMessage()]);

            return new PixNoPrazo(EstadoDoPixNoPrazo::Indefinido);
        }
    }

    private static function estadoDe(DesfechoDoPix $desfecho): PixNoPrazo
    {
        return new PixNoPrazo(match ($desfecho) {
            DesfechoDoPix::Cancelado => EstadoDoPixNoPrazo::Encerrado,
            DesfechoDoPix::Pago => EstadoDoPixNoPrazo::Pago,
            DesfechoDoPix::Autorizado => EstadoDoPixNoPrazo::Autorizado,
            DesfechoDoPix::Outro => EstadoDoPixNoPrazo::Indefinido,
        });
    }
}
