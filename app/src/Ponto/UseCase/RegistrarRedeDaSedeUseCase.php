<?php

declare(strict_types=1);

namespace App\Ponto\UseCase;

use App\Ponto\DTO\RegistrarRedeDaSedeInput;
use App\Ponto\Entity\RedeDaSede;
use App\Ponto\Repository\RedeDaSedeRepository;
use App\Ponto\Service\RedeDoPedido;
use Psr\Log\LoggerInterface;

/**
 * Aprende a rede de uma sede (spec `ponto-sem-gps-rede-do-escritorio.md` §3.3): anota que a pessoa bateu o ponto pelo
 * GPS, dentro da sede, com o pedido vindo desta rede, hoje.
 *
 * Quem: o `POST /ponto/batida`, depois do COMMIT da batida aceita na sede. Para quê: a rede vista em 2 dias ou por 2
 * pessoas passa a valer como sinal de local quando o GPS não lê (PR 2 da spec).
 *
 * O pedido sem rede que valha (IP privado, ausente, sem o segredo do Ponto) não anota nada (N1, N5). A4: nunca muda a
 * resposta da batida. A gravação é em transação própria; se falhar, a falha vai para o log, sem o IP, e este UseCase
 * nunca lança.
 */
final class RegistrarRedeDaSedeUseCase
{
    public function __construct(
        private readonly RedeDaSedeRepository $redes,
        private readonly RedeDoPedido $redeDoPedido,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function executar(RegistrarRedeDaSedeInput $input): void
    {
        try {
            $rede = $this->redeDoPedido->embaralhada($input->ip, (int) $input->escritorio->getId());
            if ($rede === null) {
                return;
            }
            $this->redes->anotarEmTransacaoPropria(new RedeDaSede($input->escritorio, $input->sede, $input->pessoa, $rede, $input->chegada));
        } catch (\Throwable $falha) {
            $this->avisarNoLog($input, $falha);
        }
    }

    private function avisarNoLog(RegistrarRedeDaSedeInput $input, \Throwable $falha): void
    {
        try {
            $this->logger->error('Ponto: falha ao anotar a rede da sede. A batida não foi afetada.', [
                'tenant_id' => $input->escritorio->getId(),
                'sede_id'   => $input->sede->getId(),
                'user_id'   => $input->pessoa->getId(),
                'erro'      => $falha->getMessage(),
            ]);
        } catch (\Throwable) {
            // O aviso no log também não pode mudar a resposta da batida.
        }
    }
}
