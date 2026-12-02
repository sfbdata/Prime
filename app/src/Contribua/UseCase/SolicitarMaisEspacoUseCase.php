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
            throw new \DomainException('As opções de espaço extra já estão liberadas para o seu escritório.');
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
        if ($this->configuracoes->atual()->isLiberacaoAutomatica()) {
            $this->gravarSeNaoHouverPendente($quem->tenantId(), $novo, $agora);

            return self::OPCOES_LIBERADAS;
        }
        $pedido = $this->gravarSeNaoHouverPendente($quem->tenantId(), $novo);
        $this->avisarOMaster($quem, $gbDesejado, $retrato);

        $this->eventos->adiar(new EspacoExtraFoiSolicitado((int) $pedido->getId(), $quem->tenantId(), $gbDesejado, $quem->usuario->getId()));

        return self::PEDIDO_ENVIADO;
    }

    /**
     * Trava do escritório: com clique duplo ou duas abas, o segundo pedido enxerga o primeiro e é recusado. Com
     * `$liberarEm` (liberação automática), o pedido nasce liberado e as opções ficam visíveis a partir desse momento.
     */
    private function gravarSeNaoHouverPendente(int $tenantId, PedidoDeEspaco $novo, ?\DateTimeImmutable $liberarEm = null): PedidoDeEspaco
    {
        $pedido = $this->pedidos->emTransacaoTravada($tenantId, function () use ($tenantId, $novo, $liberarEm): ?PedidoDeEspaco {
            if ($this->pedidos->pendenteDoEscritorio($tenantId) instanceof PedidoDeEspaco) {
                return null;
            }
            if ($liberarEm !== null) {
                $novo->liberarAutomaticamente($liberarEm);
                $espaco = $this->espacos->doTenantOuNovo($tenantId, $this->planos->free());
                $espaco->liberarOpcoes(OrigemDaLiberacao::Master, $liberarEm);
                $this->espacos->salvar($espaco);
            }
            $this->pedidos->salvar($novo, flush: true);

            return $novo;
        });
        if (!$pedido instanceof PedidoDeEspaco) {
            throw new \DomainException('Já existe um pedido de espaço em análise para o seu escritório.');
        }

        return $pedido;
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
