<?php

declare(strict_types=1);

namespace App\Ponto\Command;

use App\Ponto\UseCase\LimparRedesDaSedeUseCase;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A limpeza diária das redes vistas nas sedes (spec `docs/specs/ponto-sem-gps-rede-do-escritorio.md` §3.4), agendada no
 * {@see \App\Shared\Scheduler\AgendaDeTarefas}. A regra mora no {@see LimparRedesDaSedeUseCase}; aqui só o resumo.
 */
#[AsCommand(
    name: 'app:ponto:limpar-redes',
    description: 'Apaga as redes vistas nas sedes do ponto há mais de 14 dias, de todos os escritórios.',
)]
final class LimparRedesDaSedeCommand extends Command
{
    public function __construct(private readonly LimparRedesDaSedeUseCase $useCase)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(sprintf('%d observação(ões) de rede de sede apagada(s).', $this->useCase->executar()));

        return Command::SUCCESS;
    }
}
