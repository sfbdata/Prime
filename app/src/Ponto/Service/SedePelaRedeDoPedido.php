<?php

declare(strict_types=1);

namespace App\Ponto\Service;

use App\Entity\Tenant\Sede;
use App\Entity\Tenant\Tenant;
use App\Ponto\Repository\RedeDaSedeRepository;
use Psr\Log\LoggerInterface;

/**
 * A sede de onde a batida sem GPS veio, pela rede do pedido (spec `ponto-sem-gps-rede-do-escritorio.md` §4.2): o IP
 * público do pedido, embaralhado ({@see RedeDoPedido}), é rede conhecida de uma sede ativa do escritório
 * ({@see RedeDaSedeRepository::sedeDaRedeConhecida()}).
 *
 * Quem: o `POST /ponto/batida`, só quando a cerca vale e o pedido veio sem latitude ou sem longitude (R1). A batida da
 * fila sem internet nunca entra pela rede (R2): a rede da chegada não é a de onde a pessoa bateu. Qualquer falha (banco,
 * segredo ausente, IP privado) é "rede não conhecida" (R5): devolve nulo, a falha vai para o log sem o IP e nada lança.
 */
final class SedePelaRedeDoPedido
{
    public function __construct(
        private readonly RedeDaSedeRepository $redes,
        private readonly RedeDoPedido $redeDoPedido,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** A sede da rede conhecida, ou nulo: a batida segue a recusa de hoje (R4). */
    public function sede(Tenant $escritorio, ?string $ip, EnvioLidoDaBatida $envio): ?Sede
    {
        if ($envio->semInternet) {
            return null;
        }
        try {
            $rede = $this->redeDoPedido->embaralhada($ip, (int) $escritorio->getId());

            return $rede === null ? null : $this->redes->sedeDaRedeConhecida($escritorio, $rede, $envio->chegada);
        } catch (\Throwable $falha) {
            $this->avisarNoLog($escritorio, $falha);

            return null;
        }
    }

    private function avisarNoLog(Tenant $escritorio, \Throwable $falha): void
    {
        try {
            $this->logger->error('Ponto: falha ao consultar a rede do escritório. A batida sem GPS seguiu a regra de sempre.', [
                'tenant_id' => $escritorio->getId(),
                'erro'      => $falha->getMessage(),
            ]);
        } catch (\Throwable) {
            // O aviso no log também não pode mudar a resposta da batida.
        }
    }
}
