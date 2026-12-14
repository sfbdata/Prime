<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Integration;

use App\Entity\Auth\User;
use App\MasterMed\DTO\ConferenciaDeCrmInput;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedInscricao;
use App\MasterMed\Enum\SituacaoDaConta;
use App\MasterMed\Enum\TipoDaInscricao;
use App\MasterMed\Exception\ConferenciaDeCrmRecusada;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Repository\MedInscricaoRepository;
use App\MasterMed\UseCase\MarcarCrmConferidoUseCase;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use App\Tests\Factory\Auth\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Zenstruck\Foundry\Test\Factories;

/**
 * P5b: "Marcar como conferido" na Revisão de CRM (spec master-med 4, regra 16). Grava só no BlueJus, na principal e nas
 * secundárias da conta, pelo relógio injetado, e o ato cai no audit_log sem escritório.
 */
#[CoversClass(MarcarCrmConferidoUseCase::class)]
#[CoversClass(MedInscricao::class)]
final class MarcarCrmConferidoTest extends KernelTestCase
{
    use Factories;

    private EntityManagerInterface $em;
    private MockClock $relogio;
    private User $master;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->relogio = new MockClock(new \DateTimeImmutable('2026-12-14 10:00:00'));
        $this->master = UserFactory::createOne(['fullName' => 'Dra. Master Teste'])->_real();
    }

    #[TestDox('grava quem e quando na principal e na secundária, pelo relógio, e audita sem escritório')]
    public function testConfere(): void
    {
        $conta = $this->conta(SituacaoDaConta::Ativa);
        $principal = $this->inscricao($conta, '1234', TipoDaInscricao::Principal, '55');
        $secundaria = $this->inscricao($conta, '77', TipoDaInscricao::Secundaria, null, 'SP');

        $this->executar($conta);

        $this->em->refresh($principal);
        $this->em->refresh($secundaria);
        foreach ([$principal, $secundaria] as $inscricao) {
            self::assertSame('2026-12-14 10:00:00', $inscricao->getConferidaEm()?->format('Y-m-d H:i:s'));
            self::assertSame($this->master->getId(), $inscricao->getConferidaPor()?->getId());
        }
        $linhas = self::getContainer()->get(Connection::class)->fetchAllAssociative(
            'SELECT action, tenant_id, CAST(changes AS TEXT) AS changes FROM audit_log WHERE entity_class = ? AND entity_id = ? ORDER BY id',
            [MedInscricao::class, (string) $principal->getId()],
        );
        self::assertNotSame([], $linhas, 'o ato de conferir cai no audit_log');
        self::assertSame('update', $linhas[array_key_last($linhas)]['action']);
        self::assertNull($linhas[array_key_last($linhas)]['tenant_id'], 'sem escritório: "Plataforma (sem conta)"');
        self::assertStringContainsString('conferidaEm', (string) $linhas[array_key_last($linhas)]['changes']);
    }

    #[TestDox('sem RQE só confere com a confirmação do Master; com RQE não precisa')]
    public function testSemRqeExigeConfirmacao(): void
    {
        $semRqe = $this->conta(SituacaoDaConta::Ativa);
        $inscricao = $this->inscricao($semRqe, '9', TipoDaInscricao::Principal, null);

        $this->esperaRecusa(ConferenciaDeCrmRecusada::SEM_RQE_SEM_CONFIRMACAO, fn () => $this->executar($semRqe));
        $this->em->refresh($inscricao);
        self::assertNull($inscricao->getConferidaEm(), 'recusa não grava nada');

        $this->executar($semRqe, confirmadoSemRqe: true);
        $this->em->refresh($inscricao);
        self::assertNotNull($inscricao->getConferidaEm());

        $comRqe = $this->conta(SituacaoDaConta::Ativa);
        $outra = $this->inscricao($comRqe, '10', TipoDaInscricao::Principal, '12');
        $this->executar($comRqe);
        $this->em->refresh($outra);
        self::assertNotNull($outra->getConferidaEm());
    }

    #[TestDox('recusa: já conferida, conta suspensa, sem inscrição principal, conta morta ou fora do espelho')]
    public function testRecusas(): void
    {
        $conferida = $this->conta(SituacaoDaConta::Ativa);
        $this->inscricao($conferida, '1', TipoDaInscricao::Principal, '1');
        $this->executar($conferida);
        $this->esperaRecusa(ConferenciaDeCrmRecusada::JA_CONFERIDA, fn () => $this->executar($conferida));

        $suspensa = $this->conta(SituacaoDaConta::Suspensa);
        $daSuspensa = $this->inscricao($suspensa, '2', TipoDaInscricao::Principal, '2');
        $this->esperaRecusa(ConferenciaDeCrmRecusada::CONTA_SUSPENSA, fn () => $this->executar($suspensa));
        $this->em->refresh($daSuspensa);
        self::assertNull($daSuspensa->getConferidaEm());

        $semInscricao = $this->conta(SituacaoDaConta::Ativa);
        $this->esperaRecusa(ConferenciaDeCrmRecusada::SEM_INSCRICAO, fn () => $this->executar($semInscricao));

        $soSecundaria = $this->conta(SituacaoDaConta::Ativa);
        $this->inscricao($soSecundaria, '3', TipoDaInscricao::Secundaria, null, 'SP');
        $this->esperaRecusa(ConferenciaDeCrmRecusada::SEM_INSCRICAO, fn () => $this->executar($soSecundaria));

        $morta = $this->conta(SituacaoDaConta::ExcluidaEmQuarentena);
        $this->inscricao($morta, '4', TipoDaInscricao::Principal, '4');
        $this->esperaRecusa(ConferenciaDeCrmRecusada::CONTA_DESCONHECIDA, fn () => $this->executar($morta));

        $this->esperaRecusa(ConferenciaDeCrmRecusada::CONTA_DESCONHECIDA, fn () => $this->executarId(1_999_999_999));
    }

    #[TestDox('dois cliques juntos: o segundo lê a conta dentro da trava, encontra a conferência do primeiro e não troca quem conferiu')]
    public function testDoisCliquesJuntos(): void
    {
        $conta = $this->conta(SituacaoDaConta::Ativa);
        $inscricao = $this->inscricao($conta, '5', TipoDaInscricao::Principal, '5');
        $primeiro = UserFactory::createOne(['fullName' => 'Dr. Primeiro Clique'])->_real();
        $banco = self::getContainer()->get(Connection::class);
        $this->em->detach($inscricao);
        // O primeiro clique termina enquanto o segundo espera a trava: a conferência dele já está no banco quando ela abre.
        $aoPegarATrava = static function () use ($banco, $inscricao, $primeiro): void {
            $banco->executeStatement("UPDATE med_inscricao SET conferida_em = '2026-12-14 09:59:59', conferida_por_id = ? WHERE id = ?", [$primeiro->getId(), $inscricao->getId()]);
        };
        $travas = new LockFactory(new class ($aoPegarATrava) implements PersistingStoreInterface {
            private InMemoryStore $real;

            public function __construct(private readonly \Closure $aoPegar)
            {
                $this->real = new InMemoryStore();
            }

            public function save(Key $key): void
            {
                $this->real->save($key);
                ($this->aoPegar)();
            }

            public function delete(Key $key): void
            {
                $this->real->delete($key);
            }

            public function exists(Key $key): bool
            {
                return $this->real->exists($key);
            }

            public function putOffExpiration(Key $key, float $ttl): void
            {
                $this->real->putOffExpiration($key, $ttl);
            }
        });

        $this->esperaRecusa(ConferenciaDeCrmRecusada::JA_CONFERIDA, fn () => $this->executarId($conta->getIdNoMed(), travas: $travas));

        self::assertSame($primeiro->getId(), (int) $banco->fetchOne('SELECT conferida_por_id FROM med_inscricao WHERE id = ?', [$inscricao->getId()]));
    }

    private function executar(MedConta $conta, bool $confirmadoSemRqe = false): void
    {
        $this->executarId($conta->getIdNoMed(), $confirmadoSemRqe);
    }

    private function executarId(int $idNoMed, bool $confirmadoSemRqe = false, ?LockFactory $travas = null): void
    {
        $c = self::getContainer();
        $sut = new MarcarCrmConferidoUseCase(
            $c->get(MedContaRepository::class),
            $c->get(MedInscricaoRepository::class),
            $c->get(EscopoDeAuditoriaDePlataforma::class),
            $this->em,
            $travas ?? new LockFactory(new InMemoryStore()),
            $this->relogio,
        );
        $sut->executar(new ConferenciaDeCrmInput($idNoMed, $this->master, $confirmadoSemRqe));
    }

    private function esperaRecusa(string $codigo, callable $acao): void
    {
        try {
            $acao();
        } catch (ConferenciaDeCrmRecusada $recusa) {
            self::assertSame($codigo, $recusa->codigo);

            return;
        }
        self::fail('esperava a recusa ' . $codigo);
    }

    private function conta(SituacaoDaConta $situacao): MedConta
    {
        $agora = new \DateTimeImmutable('2026-12-10 08:00:00');
        $conta = new MedConta(random_int(100_000, 2_000_000_000), new \DateTimeImmutable('2026-12-01'), $agora, $agora, $agora, nomeDoMedico: 'Dra. Espelho', situacao: $situacao);
        $this->em->persist($conta);
        $this->em->flush();

        return $conta;
    }

    private function inscricao(MedConta $conta, string $numero, TipoDaInscricao $tipo, ?string $rqe, string $uf = 'DF'): MedInscricao
    {
        $agora = new \DateTimeImmutable('2026-12-10 08:00:00');
        $inscricao = new MedInscricao($conta, $uf, $numero, $tipo, $agora, $agora, $agora, rqe: $rqe);
        $this->em->persist($inscricao);
        $this->em->flush();

        return $inscricao;
    }
}
