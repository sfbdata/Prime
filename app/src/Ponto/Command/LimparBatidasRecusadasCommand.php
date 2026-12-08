<?php

declare(strict_types=1);

namespace App\Ponto\Command;

use App\Ponto\UseCase\LimparBatidasRecusadasUseCase;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A limpeza diária das batidas recusadas por GPS (spec `docs/specs/ponto-recusas-de-gps.md` §10.1), agendada no
 * {@see \App\Shared\Scheduler\AgendaDeTarefas}. A regra mora no {@see LimparBatidasRecusadasUseCase}; aqui só o resumo.
 */
#[AsCommand(
    name: 'app:ponto:limpar-recusas',
    description: 'Apaga as batidas recusadas por GPS com mais de 12 meses, de todos os escritórios.',
)]
final class LimparBatidasRecusadasCommand extends Command
{
    public function __construct(private readonly LimparBatidasRecusadasUseCase $useCase)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(sprintf('%d batida(s) recusada(s) por GPS apagada(s).', $this->useCase->executar()));

        return Command::SUCCESS;
    }
}
