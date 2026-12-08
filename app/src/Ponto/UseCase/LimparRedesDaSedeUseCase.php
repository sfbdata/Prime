<?php

declare(strict_types=1);

namespace App\Ponto\UseCase;

use App\Ponto\Entity\RedeDaSede;
use App\Ponto\Repository\RedeDaSedeRepository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * A guarda de 14 dias das redes vistas nas sedes (spec `ponto-sem-gps-rede-do-escritorio.md` §3.4): apaga as
 * observações de dia anterior a "hoje menos {@see RedeDaSede::GUARDA_EM_DIAS} dias", de todos os escritórios.
 *
 * Quem: a tarefa diária `app:ponto:limpar-redes` ({@see \App\Shared\Scheduler\AgendaDeTarefas}). Devolve e registra no
 * log quantas linhas saíram (L2); rodar de novo logo em seguida apaga 0.
 */
final class LimparRedesDaSedeUseCase
{
    public function __construct(
        private readonly RedeDaSedeRepository $redes,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @return int quantas linhas foram apagadas */
    public function executar(): int
    {
        $corte = self::corte(\DateTimeImmutable::createFromInterface($this->clock->now()));
        $apagadas = $this->redes->apagarAnterioresA($corte);
        $this->logger->info('Ponto: limpeza das redes das sedes com mais de 14 dias.', [
            'corte'    => $corte->format('Y-m-d'),
            'apagadas' => $apagadas,
        ]);

        return $apagadas;
    }

    /** O dia do corte: hoje, à meia-noite, menos os dias da guarda. A observação desse dia fica (L2). */
    public static function corte(\DateTimeImmutable $agora): \DateTimeImmutable
    {
        return $agora->setTime(0, 0)->modify('-' . RedeDaSede::GUARDA_EM_DIAS . ' days');
    }
}
