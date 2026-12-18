<?php

declare(strict_types=1);

namespace App\Whatsapp\Command;

use App\Whatsapp\UseCase\LimparAvisosRecebidosUseCase;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A limpeza diária dos ids de aviso da Meta já tratados, agendada no {@see \App\Shared\Scheduler\AgendaDeTarefas}.
 */
#[AsCommand(
    name: 'app:whatsapp:limpar-avisos',
    description: 'Apaga os ids de aviso do WhatsApp com mais de 30 dias (controle de reenvio da Meta).',
)]
final class LimparAvisosRecebidosCommand extends Command
{
    public function __construct(private readonly LimparAvisosRecebidosUseCase $useCase)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(\sprintf('WhatsApp: %d id(s) de aviso apagado(s).', $this->useCase->executar()));

        return Command::SUCCESS;
    }
}
