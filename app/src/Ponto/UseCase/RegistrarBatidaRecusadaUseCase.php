<?php

declare(strict_types=1);

namespace App\Ponto\UseCase;

use App\Ponto\DTO\RegistrarBatidaRecusadaInput;
use App\Ponto\Entity\BatidaRecusada;
use App\Ponto\Repository\BatidaRecusadaRepository;
use Psr\Log\LoggerInterface;

/**
 * Grava uma batida recusada por GPS (spec `ponto-recusas-de-gps.md`), para medir quantas são, de que tipo e com que
 * precisão.
 *
 * Quem: o `POST /ponto/batida`, no momento em que recusa a batida da própria pessoa por GPS (sem posição, posição
 * inválida, fora do raio, GPS impreciso). A recusa já está decidida: a linha leva a pessoa e o escritório da sessão, a
 * chegada do pedido, o motivo e a precisão (R9, nula quando não é número possível).
 *
 * R3: nunca muda a resposta. A gravação é em transação própria (R4); se falhar, a falha vai para o log e a pessoa
 * recebe a recusa de sempre. Por isso este UseCase nunca lança.
 */
final class RegistrarBatidaRecusadaUseCase
{
    public function __construct(
        private readonly BatidaRecusadaRepository $recusas,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function executar(RegistrarBatidaRecusadaInput $input): void
    {
        try {
            $this->recusas->gravarEmTransacaoPropria($this->recusaDo($input));
        } catch (\Throwable $falha) {
            $this->avisarNoLog($input, $falha);
        }
    }

    private function recusaDo(RegistrarBatidaRecusadaInput $input): BatidaRecusada
    {
        return new BatidaRecusada($input->escritorio, $input->pessoa, $input->ocorridaEm, $input->motivo, $input->precisaoGps);
    }

    private function avisarNoLog(RegistrarBatidaRecusadaInput $input, \Throwable $falha): void
    {
        $this->logger->error('Ponto: a batida recusada por GPS não foi gravada; a recusa segue para a pessoa.', [
            'escritorio' => $input->escritorio->getId(),
            'pessoa'     => $input->pessoa->getId(),
            'motivo'     => $input->motivo->value,
            'exception'  => $falha,
        ]);
    }
}
