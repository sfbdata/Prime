<?php

declare(strict_types=1);

namespace App\Auth\Command;

use App\Auth\UseCase\ZerarDoisFatoresPeloSuporteUseCase;
use App\Entity\Auth\User;
use App\Repository\UserRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Suporte da verificação em duas etapas (spec duas-etapas, "Zerar pelo console"): quem perdeu o aparelho e os códigos
 * de recuperação não entra mais. Depois de conferir quem pede (fora do sistema), o suporte desliga a verificação da
 * conta do e-mail. Sem `--confirmar`, só mostra o que faria. Com ele: desliga, derruba as sessões e o "Manter
 * conectado" e manda o aviso por e-mail. No molde do `app:master-med:definir`; quem roda em produção é o Samuel.
 */
#[AsCommand(
    name: 'app:auth:zerar-duas-etapas',
    description: 'Desliga a verificação em duas etapas da conta do e-mail (perdeu o aparelho e os códigos)',
)]
final class ZerarDuasEtapasCommand extends Command
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly ZerarDoisFatoresPeloSuporteUseCase $zerar,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('email', InputArgument::REQUIRED, 'E-mail da conta')
            ->addOption('confirmar', null, InputOption::VALUE_NONE, 'Grava (sem esta opção, só mostra o que faria)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $email = mb_strtolower(trim((string) $input->getArgument('email')));

        $user = $this->contaDoEmail($io, $email);
        if ($user === null) {
            return Command::FAILURE;
        }
        if (!$user->temDoisFatores() && $user->getDoisFatoresSegredo() === null) {
            $io->success(sprintf('Nada a fazer: %s não tem a verificação em duas etapas.', $user->getEmail()));

            return Command::SUCCESS;
        }
        if (!(bool) $input->getOption('confirmar')) {
            $io->note(sprintf('Simulação: a verificação em duas etapas de %s seria desligada, as sessões e o "Manter conectado" encerrados e o aviso enviado por e-mail. Rode de novo com --confirmar para gravar.', $user->getEmail()));

            return Command::SUCCESS;
        }

        $this->zerar->executar($user);
        $io->success(sprintf('Verificação em duas etapas desligada para %s. A próxima entrada pede só a senha.', $user->getEmail()));

        return Command::SUCCESS;
    }

    /** A conta do e-mail, ou nulo (com a mensagem) quando não há nenhuma ou há mais de uma que difere só na caixa. */
    private function contaDoEmail(SymfonyStyle $io, string $email): ?User
    {
        $encontrados = $this->userRepository->encontrarPorEmailIgnorandoCaixa($email);
        if (count($encontrados) === 1) {
            return $encontrados[0];
        }

        $io->error(count($encontrados) === 0
            ? sprintf('Nenhuma conta com o e-mail "%s".', $email)
            : sprintf('Mais de uma conta com o e-mail "%s" (diferem só na caixa). Resolva antes.', $email));

        return null;
    }
}
