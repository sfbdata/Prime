<?php

declare(strict_types=1);

namespace App\MasterMed\Command;

use App\MasterMed\Enum\EstadoDaConferencia;
use App\MasterMed\UseCase\ConferirEspelhoDoMedUseCase;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A conferência diária do espelho do Med (spec master-med 7.2(a)), agendada no
 * {@see \App\Shared\Scheduler\AgendaDeTarefas}. As regras moram no {@see ConferirEspelhoDoMedUseCase}; aqui só o
 * resumo, sem nenhum dado de conta ou usuário. Sem o Med conectado sai com sucesso; conferência abandonada ou que
 * falhou sai com erro, para o aviso de falha do agendador.
 */
#[AsCommand(
    name: 'app:master-med:conferir',
    description: 'Confere o espelho do Med pelo retrato e corrige as diferenças a favor do Med.',
)]
final class ConferirEspelhoDoMedCommand extends Command
{
    public function __construct(private readonly ConferirEspelhoDoMedUseCase $useCase)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $resultado = $this->useCase->executar();
        if (!$resultado->conectada) {
            $output->writeln('O Med ainda não está conectado.');
            $output->writeln(\sprintf('Conferências antigas apagadas: %d.', $resultado->apagadas));

            return Command::SUCCESS;
        }
        if ($resultado->estado === EstadoDaConferencia::Boa) {
            $output->writeln(\sprintf('Conferência do Med: boa, %d item(ns) lido(s), %d correção(ões).', $resultado->itensLidos, $resultado->correcoes));
            $output->writeln(\sprintf('Conferências antigas apagadas: %d.', $resultado->apagadas));

            return Command::SUCCESS;
        }
        $output->writeln(\sprintf('Conferência do Med: %s (%s). O espelho ficou como estava.', $resultado->estado?->value, $resultado->motivo));
        $output->writeln(\sprintf('Conferências antigas apagadas: %d.', $resultado->apagadas));

        return Command::FAILURE;
    }
}
