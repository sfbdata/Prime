<?php

declare(strict_types=1);

namespace App\Tests\Auth\Functional;

use App\Auth\Command\ZerarDuasEtapasCommand;
use App\Auth\UseCase\ZerarDoisFatoresPeloSuporteUseCase;
use App\Entity\Auth\User;
use App\Tests\Auth\Cenario\ContaComDuasEtapas;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * O suporte desliga a verificação em duas etapas pelo console (spec duas-etapas, "Zerar pelo console"): sem
 * `--confirmar` nada muda; com ele a verificação desliga, o "Manter conectado" cai e o aviso vai por e-mail.
 */
#[CoversClass(ZerarDuasEtapasCommand::class)]
#[CoversClass(ZerarDoisFatoresPeloSuporteUseCase::class)]
final class ZerarDuasEtapasCommandTest extends JusPrimeWebTestCase
{
    use ContaComDuasEtapas;

    #[TestDox('Sem --confirmar, só mostra o que faria')]
    public function testSemConfirmarNaoMuda(): void
    {
        $client = $this->cliente();
        $user = $this->conta(true);
        $this->entrarComSenha($client, $user, true);
        $this->enviarCodigo($client, ['codigo' => $this->codigo()]);
        self::assertSame(1, $this->series($user));

        $saida = $this->rodar(['email' => strtoupper($user->getEmail()), '--confirmar' => false]);

        self::assertSame(Command::SUCCESS, $saida->getStatusCode());
        self::assertStringContainsString('--confirmar', $saida->getDisplay());
        self::assertTrue($this->recarregar($user)->temDoisFatores());
        self::assertSame(1, $this->series($user));
    }

    #[TestDox('Com --confirmar, desliga, apaga o "Manter conectado", corta as sessões, registra e avisa')]
    public function testComConfirmarDesliga(): void
    {
        $client = $this->cliente();
        $user = $this->conta(true);
        $this->entrarComSenha($client, $user, true);
        $this->enviarCodigo($client, ['codigo' => $this->codigo()]);
        self::assertSame(1, $this->series($user));

        $saida = $this->rodar(['email' => $user->getEmail(), '--confirmar' => true]);

        self::assertSame(Command::SUCCESS, $saida->getStatusCode());
        $depois = $this->recarregar($user);
        self::assertFalse($depois->temDoisFatores());
        self::assertNull($depois->getDoisFatoresSegredo());
        self::assertSame(0, $depois->quantosCodigosDeRecuperacao());
        self::assertNotNull($depois->getSessoesEncerradasEm());
        self::assertSame(0, $this->series($user));
        self::assertEmailCount(1);
        $acoes = static::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT action FROM audit_log WHERE entity_class = ? AND entity_id = ?',
            [User::class, (string) $user->getId()],
        );
        self::assertContains('df_zerado', $acoes);
    }

    #[TestDox('E-mail sem conta falha sem mexer em nada')]
    public function testEmailSemConta(): void
    {
        $this->cliente();

        $saida = $this->rodar(['email' => 'ninguem-' . uniqid() . '@adv.com', '--confirmar' => true]);

        self::assertSame(Command::FAILURE, $saida->getStatusCode());
        self::assertEmailCount(0);
    }

    /** @param array<string, mixed> $entrada */
    private function rodar(array $entrada): CommandTester
    {
        \assert(null !== static::$kernel);
        $tester = new CommandTester((new Application(static::$kernel))->find('app:auth:zerar-duas-etapas'));
        $tester->execute($entrada);

        return $tester;
    }

    private function recarregar(User $user): User
    {
        $this->em()->clear();
        $recarregado = $this->em()->find(User::class, $user->getId());
        \assert($recarregado instanceof User);

        return $recarregado;
    }
}
