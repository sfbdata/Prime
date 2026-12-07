<?php

declare(strict_types=1);

namespace App\Ponto\UseCase;

use App\Ponto\Entity\BatidaRecusada;
use App\Ponto\Repository\BatidaRecusadaRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * A guarda de 12 meses das batidas recusadas por GPS (spec `ponto-recusas-de-gps.md` §10.1): apaga as linhas com
 * `ocorrida_em` anterior a "agora menos {@see BatidaRecusada::GUARDA_EM_MESES} meses", de todos os escritórios.
 *
 * Quem: a tarefa diária `app:ponto:limpar-recusas` ({@see \App\Shared\Scheduler\AgendaDeTarefas}, G3). Devolve e
 * registra no log quantas linhas saíram (G4); rodar de novo logo em seguida apaga 0.
 */
final class LimparBatidasRecusadasUseCase
{
    public function __construct(
        private readonly BatidaRecusadaRepository $recusas,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @return int quantas linhas foram apagadas */
    public function executar(): int
    {
        $corte = self::corte(\DateTimeImmutable::createFromInterface($this->clock->now()));
        $apagadas = $this->recusas->apagarAnterioresA($corte);
        $this->logger->info('Ponto: limpeza das batidas recusadas por GPS com mais de 12 meses.', [
            'corte'    => $corte->format('Y-m-d H:i:s'),
            'apagadas' => $apagadas,
        ]);

        return $apagadas;
    }

    /**
     * O corte da guarda: o agora sem fração de segundo (a coluna guarda segundos inteiros), menos os meses da guarda. Sem
     * tirar a fração, a linha gravada exatamente 12 meses antes ficaria "antes do corte" por microssegundos (G2).
     */
    public static function corte(\DateTimeImmutable $agora): \DateTimeImmutable
    {
        return $agora
            ->setTime((int) $agora->format('G'), (int) $agora->format('i'), (int) $agora->format('s'))
            ->modify('-' . BatidaRecusada::GUARDA_EM_MESES . ' months');
    }
}
