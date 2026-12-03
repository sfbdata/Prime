<?php

declare(strict_types=1);

namespace App\Contribua\UseCase;

use App\Contribua\Enum\EstadoDoPixNoPrazo;
use App\Contribua\Gateway\FalhaNoGateway;
use App\Contribua\Gateway\GatewaysDeAssinatura;
use App\Contribua\Repository\AssinaturaDeEspacoRepository;
use App\Contribua\Repository\NotificacaoRecebidaRepository;
use App\Contribua\Service\AtualizacaoDaAssinatura;
use App\Contribua\Service\AvisoAoMaster;
use App\Contribua\Service\AvisoAoPrimario;
use App\Contribua\Service\PlanoVigenteDoEscritorio;
use App\Contribua\Service\PrazoDoPix;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * A rede de segurança do webhook (`app:contribua:conciliar-assinaturas`, de hora em hora no cron):
 *  1. reprocessa os avisos que ficaram pendentes;
 *  2. reconsulta no gateway toda assinatura que ainda pode mudar (aviso perdido, renovação, recusa);
 *  3. cancela no gateway a assinatura de escritório excluído (quarentena), que seguiria cobrando o cartão;
 *  4. encerra o Pix recorrente cujo tempo limite (60 minutos) passou sem pagamento, escritório por escritório;
 *  5. revê o plano de quem teve assinatura paga: o fim do mês pago (ou da carência) devolve ao Free
 *     mesmo sem aviso nenhum do gateway.
 *
 * Um gateway fora do ar (ou um item com erro) não para o resto: conta como falha e segue.
 */
final class ConciliarAssinaturasUseCase
{
    public function __construct(
        private readonly GatewaysDeAssinatura $gateways,
        private readonly NotificacaoRecebidaRepository $notificacoes,
        private readonly AssinaturaDeEspacoRepository $assinaturas,
        private readonly ReceberAvisoDoGatewayUseCase $avisos,
        private readonly AtualizacaoDaAssinatura $atualizacao,
        private readonly PlanoVigenteDoEscritorio $planoVigente,
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
        private readonly AvisoAoMaster $avisoAoMaster,
        private readonly UrlGeneratorInterface $urls,
        private readonly EncerrarPixVencidoUseCase $encerrarPix,
        private readonly PrazoDoPix $prazoDoPix,
    ) {
    }

    /** @return array{avisos: int, reconsultadas: int, falhas: int, escritorios: int, pixEncerrados: int} */
    public function executar(\DateTimeImmutable $agora): array
    {
        $avisos = $this->reprocessarAvisos();
        $falhasAoEncerrar = $this->encerrarDeEscritoriosExcluidos();
        [$reconsultadas, $falhas] = $this->reconsultarAssinaturas();
        $falhas += $falhasAoEncerrar;
        [$pixEncerrados, $falhasDoPix] = $this->encerrarPixVencidos();
        $falhas += $falhasDoPix;

        if (!$this->em->isOpen()) {
            return ['avisos' => $avisos, 'reconsultadas' => $reconsultadas, 'falhas' => $falhas, 'escritorios' => 0, 'pixEncerrados' => $pixEncerrados];
        }
        $escritorios = $this->assinaturas->escritoriosComAssinaturaPaga();
        foreach ($escritorios as $tenantId) {
            $this->planoVigente->atualizar($tenantId, $agora);
        }
        $this->em->flush();

        return ['avisos' => $avisos, 'reconsultadas' => $reconsultadas, 'falhas' => $falhas, 'escritorios' => \count($escritorios), 'pixEncerrados' => $pixEncerrados];
    }

    private function reprocessarAvisos(): int
    {
        $processados = 0;
        foreach ($this->notificacoes->pendentes($this->gateways->codigosInstalados()) as $aviso) {
            $gateway = $this->gateways->porCodigo($aviso->getOrigem());
            try {
                if ($gateway !== null && $this->avisos->processar($gateway, $aviso->getIdEvento(), $aviso->getIdRecurso()) === ReceberAvisoDoGatewayUseCase::PROCESSADO) {
                    ++$processados;
                }
            } catch (\Throwable $falha) {
                $this->logger->warning('Contribua: aviso pendente não reprocessou', ['evento' => $aviso->getIdEvento(), 'erro' => $falha->getMessage()]);
                if (!$this->em->isOpen()) {
                    break;
                }
            }
        }

        return $processados;
    }

    /**
     * Escritório excluído (quarentena): a assinatura é cancelada no gateway e aqui, e o Master é avisado.
     * Falha no gateway fica para a próxima rodada; devolve quantas falharam.
     */
    private function encerrarDeEscritoriosExcluidos(): int
    {
        $falhas = 0;
        foreach ($this->assinaturas->vivasDeEscritoriosExcluidos() as $assinatura) {
            $id = $assinatura->getIdDaAssinatura();
            try {
                if ($id !== null) {
                    $this->gateways->porCodigo($assinatura->getGateway())?->cancelar($id);
                }
                $assinatura->cancelar();
                $this->em->flush();
                $this->avisoAoMaster->avisar($assinatura->getTenant(), AvisoAoPrimario::TIPO_ASSINATURA, sprintf('Assinatura de espaço encerrada no gateway: o escritório %s foi excluído.', (string) $assinatura->getTenant()->getName()), $this->urls->generate('contribua_index') . '#espaco');
            } catch (FalhaNoGateway $falha) {
                ++$falhas;
                $this->logger->warning('Contribua: não cancelou a assinatura do escritório excluído', ['assinatura' => $id, 'erro' => $falha->getMessage()]);
            }
        }

        return $falhas;
    }

    /**
     * Quem fechou a tela: o Pix cujo tempo limite passou é encerrado do mesmo jeito que a tela pede (reconsulta, cancela só
     * sem pagamento, trava por escritório). Falha de um não para os outros; gateway sem resposta conta como falha e fica para
     * a próxima rodada. Devolve [encerrados sem pagamento, falhas].
     *
     * @return array{int, int}
     */
    private function encerrarPixVencidos(): array
    {
        if (!$this->em->isOpen()) {
            return [0, 0];
        }
        $encerrados = 0;
        $falhas = 0;
        foreach ($this->assinaturas->pixAguardandoCriadosAte($this->prazoDoPix->criadosAteVencer()) as $pedido) {
            try {
                $estado = $this->encerrarPix->encerrarVencidoSeLivre($pedido)?->estado;
                if ($estado === null) {
                    continue; // trava do escritório ocupada (checkout em andamento): fica para a próxima rodada
                }
                $encerrados += $estado === EstadoDoPixNoPrazo::Encerrado ? 1 : 0;
                $falhas += $estado === EstadoDoPixNoPrazo::Indefinido ? 1 : 0;
            } catch (\Throwable $falha) {
                ++$falhas;
                $this->logger->warning('Contribua: o Pix vencido não foi encerrado na conciliação', ['pedido' => $pedido->getId(), 'erro' => $falha->getMessage()]);
                if (!$this->em->isOpen()) {
                    break;
                }
            }
        }

        return [$encerrados, $falhas];
    }

    /** @return array{int, int} */
    private function reconsultarAssinaturas(): array
    {
        $ok = 0;
        $falhas = 0;
        foreach ($this->assinaturas->paraConciliar() as $assinatura) {
            $gateway = $this->gateways->porCodigo($assinatura->getGateway());
            if ($gateway === null) {
                continue;
            }
            try {
                $this->atualizacao->reconsultar($gateway, (string) $assinatura->getIdDaAssinatura());
                ++$ok;
            } catch (\Throwable $falha) {
                ++$falhas;
                $this->logger->warning('Contribua: conciliação não conseguiu reconsultar', ['gateway' => $gateway->codigo(), 'assinatura' => $assinatura->getIdDaAssinatura(), 'erro' => $falha->getMessage()]);
                // Um erro de banco dentro da transação fecha o EntityManager: os itens seguintes ficam para a
                // próxima rodada (de hora em hora), em vez de falharem um a um.
                if (!$this->em->isOpen()) {
                    break;
                }
            }
        }

        return [$ok, $falhas];
    }
}
