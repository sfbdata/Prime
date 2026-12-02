<?php

declare(strict_types=1);

namespace App\Contribua\UseCase;

use App\Contribua\DTO\LinhaDoPedidoDeEspacoView;
use App\Contribua\DTO\RetratoDoEspaco;
use App\Contribua\DTO\Solicitante;
use App\Contribua\Entity\PedidoDeEspaco;
use App\Contribua\Event\EspacoExtraFoiSolicitado;
use App\Contribua\Enum\OrigemDaLiberacao;
use App\Contribua\Event\EventosDoEspacoAposConfirmar;
use App\Contribua\Repository\ConfiguracaoDoEspacoRepository;
use App\Contribua\Repository\EspacoDoEscritorioRepository;
use App\Contribua\Repository\PedidoDeEspacoRepository;
use App\Contribua\Repository\PlanoRepository;
use App\Contribua\Service\AvisoAoMaster;
use App\Contribua\Service\LiberacaoDasOpcoesDeEspaco;
use App\Contribua\Service\SituacaoDoEspaco;
use Psr\Clock\ClockInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * "Solicitar mais espaço" (desenho Contribua 14 e 15/11, N6): o escritório diz quanto estima precisar (20, 50 ou 100 GB)
 * e, se quiser, por quê. O Master é avisado na Central e decide depois.
 *
 * Só o primário do escritório (ou o Master) pede, como no resto do espaço (D4). Um pedido pendente por escritório. Sem
 * sentido pedir quando as opções de compra já estão liberadas: o escritório já as vê.
 *
 * Versão 136: com "Liberar as opções de compra automaticamente" ligada (Financeiro > Pagamentos e atalhos), o pedido já
 * nasce liberado e as opções aparecem na hora, pelas horas de exibição. Sem aviso ao Master e sem e-mail (bj-plano.js).
 */
final class SolicitarMaisEspacoUseCase
{
    public const PEDIDO_ENVIADO = 'Pedido enviado';
    public const OPCOES_LIBERADAS = 'Opções liberadas';
    private const JA_LIBERADAS = 'As opções de espaço extra já estão liberadas para o seu escritório.';

    public function __construct(
        private readonly PedidoDeEspacoRepository $pedidos,
        private readonly SituacaoDoEspaco $situacao,
        private readonly AvisoAoMaster $avisoAoMaster,
        private readonly UrlGeneratorInterface $urls,
        private readonly EventosDoEspacoAposConfirmar $eventos,
        private readonly ClockInterface $relogio,
        private readonly ConfiguracaoDoEspacoRepository $configuracoes,
        private readonly EspacoDoEscritorioRepository $espacos,
        private readonly PlanoRepository $planos,
    ) {
    }

    public function executar(Solicitante $quem, int $gbDesejado, ?string $motivo): string
    {
        if (!$quem->ehPrimario && !$quem->ehMaster) {
            throw new \DomainException('Quem pede mais espaço é o usuário primário do escritório.');
        }
        $retrato = $this->situacao->doEscritorio($quem->tenantId());
        if ($retrato->opcoesLiberadas) {
            throw new \DomainException(self::JA_LIBERADAS);
        }
        $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
        // A entidade valida a faixa (20, 50 ou 100) e o tamanho do motivo; fica fora da transação, que não pode lançar.
        $novo = new PedidoDeEspaco(
            $quem->escritorio,
            $quem->usuario,
            $gbDesejado,
            $motivo,
            $retrato->bytesUsados,
            $retrato->bytesLimite,
            $agora,
        );
        $configuracao = $this->configuracoes->atual();
        if ($configuracao->isLiberacaoAutomatica()) {
            $this->liberarNaHora($quem->tenantId(), $novo, $agora, $configuracao->getHorasDeExibicao());

            return self::OPCOES_LIBERADAS;
        }
        $pedido = $this->gravarSeNaoHouverPendente($quem->tenantId(), $novo);
        $this->avisarOMaster($quem, $gbDesejado, $retrato);

        $this->eventos->adiar(new EspacoExtraFoiSolicitado((int) $pedido->getId(), $quem->tenantId(), $gbDesejado, $quem->usuario->getId()));

        return self::PEDIDO_ENVIADO;
    }

    /** Trava do escritório: com clique duplo ou duas abas, o segundo pedido enxerga o primeiro e é recusado. */
    private function gravarSeNaoHouverPendente(int $tenantId, PedidoDeEspaco $novo): PedidoDeEspaco
    {
        $pedido = $this->pedidos->emTransacaoTravada($tenantId, function () use ($tenantId, $novo): ?PedidoDeEspaco {
            if ($this->pedidos->pendenteDoEscritorio($tenantId) instanceof PedidoDeEspaco) {
                return null;
            }
            $this->pedidos->salvar($novo, flush: true);

            return $novo;
        });
        if (!$pedido instanceof PedidoDeEspaco) {
            throw new \DomainException('Já existe um pedido de espaço em análise para o seu escritório.');
        }

        return $pedido;
    }

    /**
     * Liberação automática, na mesma trava do escritório: com clique duplo ou duas abas, o segundo pedido enxerga a
     * liberação do primeiro (relida do banco) e é recusado, sem gravar outro pedido nem reiniciar o prazo. Um pedido
     * pendente de antes da chave ligada é o que sai liberado: o escritório não fica preso esperando o Master.
     */
    private function liberarNaHora(int $tenantId, PedidoDeEspaco $novo, \DateTimeImmutable $agora, int $horas): void
    {
        $liberou = $this->pedidos->emTransacaoTravada($tenantId, function () use ($tenantId, $novo, $agora, $horas): bool {
            $espaco = $this->espacos->doTenant($tenantId);
            if ($espaco !== null) {
                $this->espacos->recarregar($espaco);
                $ate = LiberacaoDasOpcoesDeEspaco::visiveisAte($espaco, $horas);
                if ($ate !== null && $agora < $ate) {
                    return false;
                }
            }
            $espaco ??= $this->espacos->doTenantOuNovo($tenantId, $this->planos->free());
            $pedido = $this->pedidos->pendenteDoEscritorio($tenantId);
            if ($pedido instanceof PedidoDeEspaco) {
                $this->pedidos->recarregar($pedido);
            }
            $pedido = $pedido instanceof PedidoDeEspaco && $pedido->estaPendente() ? $pedido : $novo;
            $pedido->liberarAutomaticamente($agora);
            $espaco->liberarOpcoes(OrigemDaLiberacao::Master, $agora);
            $this->espacos->salvar($espaco);
            $this->pedidos->salvar($pedido, flush: true);

            return true;
        });
        if (!$liberou) {
            throw new \DomainException(self::JA_LIBERADAS);
        }
    }

    private function avisarOMaster(Solicitante $quem, int $gbDesejado, RetratoDoEspaco $retrato): void
    {
        $this->avisoAoMaster->avisar(
            $quem->escritorio,
            AvisoAoMaster::TIPO_PEDIDO_DE_ESPACO,
            sprintf(
                'Pedido de espaço: %s (conta Nº %s) estima precisar de %s. Uso %s.',
                $quem->escritorio->getName(),
                $quem->numeroDaConta(),
                LinhaDoPedidoDeEspacoView::estimativaDe($gbDesejado),
                self::usoEmTexto($retrato),
            ),
            $this->urls->generate('contribua_index') . '#espaco',
        );
    }

    private static function usoEmTexto(RetratoDoEspaco $retrato): string
    {
        $uso = RetratoDoEspaco::formatarGb($retrato->bytesUsados);

        return $retrato->bytesLimite === null ? $uso : $uso . ' de ' . RetratoDoEspaco::formatarGb($retrato->bytesLimite);
    }
}
