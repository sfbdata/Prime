<?php

declare(strict_types=1);

namespace App\Master\Command;

use App\Entity\Auth\User;
use App\Master\Service\RegraDosMasters;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Dá ou tira o papel de Master Med (`ROLE_MASTER_MED`) da conta do e-mail. Spec docs/specs/master-med-perfil-e-casca.md,
 * MM4: rodado pelo dono, no mesmo molde do `app:master:definir`; o desenho ainda não tem tela de concessão.
 *
 * Só mexe em `ROLE_MASTER_MED`: os outros papéis da conta (inclusive os de Master do BlueJus) ficam como estão.
 * Recusa e-mail inexistente, e-mail repetido na caixa e conta desativada (só ao dar; tirar o papel de uma conta
 * desativada é permitido). Idempotente: dar a quem já tem, ou tirar de quem não tem, não grava nada. A troca de `roles`
 * vai para a auditoria pelo AuditLogSubscriber (User é Auditavel).
 */
#[AsCommand(
    name: 'app:master-med:definir',
    description: 'Dá (ou, com --remover, tira) o papel de Master Med da conta do e-mail',
)]
final class DefinirMasterMedCommand extends Command
{
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly EntityManagerInterface $em,
        private readonly RegraDosMasters $regraDosMasters,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('email', InputArgument::REQUIRED, 'E-mail da conta')
            ->addOption('remover', null, InputOption::VALUE_NONE, 'Tira o papel de Master Med (sem esta opção, dá o papel)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $email = mb_strtolower(trim((string) $input->getArgument('email')));
        $remover = (bool) $input->getOption('remover');

        $user = $this->contaDoEmail($io, $email);
        if ($user === null) {
            return Command::FAILURE;
        }

        if (!$remover && !$user->isActive()) {
            $io->error(sprintf('A conta "%s" está desativada. Reative antes de torná-la Master Med.', $email));

            return Command::FAILURE;
        }

        if ($remover === !$this->regraDosMasters->ehMasterMed($user)) {
            $io->success(sprintf($remover ? 'Nada a fazer: %s não é Master Med.' : 'Nada a fazer: %s já é Master Med.', $user->getEmail()));

            return Command::SUCCESS;
        }

        if ($remover) {
            RegraDosMasters::tirarPapeis($user, RegraDosMasters::PAPEL_MASTER_MED);
        } else {
            RegraDosMasters::darPapeis($user, RegraDosMasters::PAPEL_MASTER_MED);
        }
        $this->em->flush();

        $io->success(sprintf($remover ? '%s deixou de ser Master Med.' : '%s agora é Master Med.', $user->getEmail()));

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
