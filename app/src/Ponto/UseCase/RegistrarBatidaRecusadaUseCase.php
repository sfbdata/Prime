<?php

declare(strict_types=1);

namespace App\Ponto\UseCase;

use App\Ponto\DTO\RegistrarBatidaRecusadaInput;
use App\Ponto\Entity\BatidaRecusada;
use App\Ponto\Repository\BatidaRecusadaRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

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
 *
 * §10.3: a gravação tem limite por pessoa (`ponto_batida_recusada`, 30 a cada 10 minutos, chave = id do usuário),
 * consumido aqui, só quando há recusa. O limite vale para a linha, nunca para a batida (F1): acima dele a linha não é
 * gravada, sem erro nem log (F3). Se o próprio limitador falhar (cache fora), na dúvida não grava, e a falha vai para o
 * log como qualquer outra (F5).
 */
final class RegistrarBatidaRecusadaUseCase
{
    public function __construct(
        private readonly BatidaRecusadaRepository $recusas,
        private readonly LoggerInterface $logger,
        private readonly RateLimiterFactoryInterface $pontoBatidaRecusadaLimiter,
    ) {
    }

    public function executar(RegistrarBatidaRecusadaInput $input): void
    {
        try {
            if (!$this->cabeNoLimite($input)) {
                return;
            }
            $this->recusas->gravarEmTransacaoPropria($this->recusaDo($input));
        } catch (\Throwable $falha) {
            $this->avisarNoLog($input, $falha);
        }
    }

    /** F2: uma ficha por linha gravada, por pessoa; acima do limite, a linha não entra (F3). */
    private function cabeNoLimite(RegistrarBatidaRecusadaInput $input): bool
    {
        return $this->pontoBatidaRecusadaLimiter->create((string) $input->pessoa->getId())->consume()->isAccepted();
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
