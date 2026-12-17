<?php

declare(strict_types=1);

namespace App\Tests\Voto\Integration;

use App\Entity\Tenant\Tenant;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\OpcaoDaPauta;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\OrdemDasCandidaturas;
use App\Voto\Enum\PesoDoVoto;
use App\Voto\Enum\SigiloDoVoto;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Service\TokenDaUnidade;
use App\Voto\UseCase\AbrirPautaUseCase;
use App\Voto\UseCase\DevolverPautaUseCase;
use App\Voto\UseCase\ExecutarProgramacaoDasPautasUseCase;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A assembleia é arquivada no mesmo instante em que uma pauta dela abre ou volta à ordem do dia. São duas conexões de
 * verdade: a abertura leu a assembleia ainda ativa, espera a trava da pauta e tem de decidir com a assembleia já
 * arquivada, senão a votação ficaria aberta numa assembleia que ninguém mais conduz.
 */
#[CoversNothing]
#[Group('voto')]
final class AberturaContraArquivamentoTest extends KernelTestCase
{
    /** @var array<string, mixed> */
    private array $parametros = [];

    protected function setUp(): void
    {
        self::bootKernel();
    }

    #[TestDox('A mesa abre a pauta durante o arquivamento: a abertura é recusada')]
    public function testAberturaPelaMesa(): void
    {
        $cenario = $this->cenarioConfirmadoPorFora();

        $this->duranteOArquivamento($cenario, fn (Tenant $tenant) => $this->recusa(
            'Votação arquivada: desarquive antes de abrir.',
            static fn () => static::getContainer()->get(AbrirPautaUseCase::class)->executar($tenant, $cenario['assembleiaId'], $cenario['pautaId'], 1, null, 'Mesa'),
        ), ['estado' => 'aguardando', 'retirada' => false]);
    }

    #[TestDox('O horário programado chega durante o arquivamento: a pauta não abre')]
    public function testAberturaPorProgramacao(): void
    {
        $cenario = $this->cenarioConfirmadoPorFora(static fn (PautaDaAssembleia $pauta) => $pauta->definirParticipacao(
            new \DateTimeImmutable('-1 hour'),
            new \DateTimeImmutable('+1 hour'),
            [],
            OrdemDasCandidaturas::cases()[0],
            SigiloDoVoto::cases()[0],
        ));

        $this->duranteOArquivamento($cenario, static function (): void {
            static::getContainer()->get(ExecutarProgramacaoDasPautasUseCase::class)->executar();
        }, ['estado' => 'aguardando', 'retirada' => false]);
    }

    #[TestDox('A mesa devolve uma pauta retirada durante o arquivamento: a devolução é recusada')]
    public function testDevolucao(): void
    {
        $cenario = $this->cenarioConfirmadoPorFora(null, static fn (PautaDaAssembleia $pauta) => $pauta->retirarDePauta('Falta de documento', 'Mesa'));

        $this->duranteOArquivamento($cenario, fn (Tenant $tenant) => $this->recusa(
            'Votação arquivada: desarquive antes de devolver a pauta.',
            static fn () => static::getContainer()->get(DevolverPautaUseCase::class)->executar($tenant, $cenario['assembleiaId'], $cenario['pautaId'], 'Mesa'),
        ), ['estado' => 'aguardando', 'retirada' => true]);
    }

    private function recusa(string $mensagem, callable $acao): void
    {
        try {
            $acao();
        } catch (OperacaoInvalidaNaAssembleiaException $recusa) {
            self::assertSame($mensagem, $recusa->getMessage());

            return;
        }
        self::fail('A ação passou com a assembleia já arquivada.');
    }

    /**
     * @param array{assembleiaId: int, pautaId: int, tenantId: int} $cenario
     * @param callable(Tenant): void                                $acao
     * @param array{estado: string, retirada: bool}                 $esperada
     */
    private function duranteOArquivamento(array $cenario, callable $acao, array $esperada): void
    {
        $conexao = $this->em()->getConnection();
        $conexao->beginTransaction();
        try {
            $conexao->executeStatement("SET LOCAL lock_timeout = '15s'");
            $tenant = $this->em()->find(Tenant::class, $cenario['tenantId']);
            self::assertInstanceOf(Tenant::class, $tenant);
            $mesa = $this->arquivarEmOutroProcesso($cenario + ['pid' => (int) $conexao->fetchOne('SELECT pg_backend_pid()')], $canais);
            try {
                self::assertSame('pauta', trim((string) fgets($canais[1])), 'o arquivamento travou a pauta');
                $acao($tenant);
            } finally {
                $fim = trim((string) stream_get_contents($canais[1]) . (string) stream_get_contents($canais[2]));
                proc_close($mesa);
            }

            self::assertSame('confirmou', $fim);
            $pauta = $conexao->fetchAssociative('SELECT estado, retirada_em IS NOT NULL AS retirada FROM voto.assembleia_pauta WHERE id = ?', [$cenario['pautaId']]);
            self::assertSame($esperada, $pauta);
        } finally {
            // Desfaz o savepoint para soltar as linhas antes do DELETE: o DAMA só desfaz a transação dele depois deste teste.
            try {
                $conexao->rollBack();
            } finally {
                $this->apagarPorFora($cenario['tenantId']);
            }
        }
    }

    /**
     * @param array<string, mixed>      $cenario
     * @param array<int, resource>|null $canais
     *
     * @return resource
     */
    private function arquivarEmOutroProcesso(array $cenario, ?array &$canais)
    {
        $mesa = proc_open(
            [\PHP_BINARY, __DIR__ . '/../Support/encerramento_concorrente.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $canais,
            null,
            array_merge(getenv(), ['VOTO_TRAVA' => json_encode($this->parametros + $cenario + ['arquivar' => true], \JSON_THROW_ON_ERROR)]),
        );
        self::assertIsResource($mesa);

        return $mesa;
    }

    /**
     * Uma assembleia publicada com uma pauta aguardando, gravada por outra conexão para o outro processo enxergar.
     *
     * @param (callable(PautaDaAssembleia): void)|null $emRascunho
     * @param (callable(PautaDaAssembleia): void)|null $publicada
     *
     * @return array{assembleiaId: int, pautaId: int, tenantId: int}
     */
    private function cenarioConfirmadoPorFora(?callable $emRascunho = null, ?callable $publicada = null): array
    {
        $doTeste = $this->em();
        $this->parametros = array_intersect_key($doTeste->getConnection()->getParams(), array_flip(['driver', 'host', 'port', 'dbname', 'user', 'password', 'charset', 'serverVersion']));
        $conexao = DriverManager::getConnection($this->parametros);
        $em = new EntityManager($conexao, $doTeste->getConfiguration());

        $tokens = static::getContainer()->get(TokenDaUnidade::class);
        $semente = $tokens->novaSemente();
        $tenant = (new Tenant())->setName('Escritório do arquivamento ' . uniqid())->setIsActive(true);
        $assembleia = new Assembleia($tenant, 'Assembleia do arquivamento', PesoDoVoto::Unidade, 'Gestor');
        $pauta = new PautaDaAssembleia($assembleia, 1, 'Pauta');
        $entidades = [$tenant, $assembleia, $pauta, new OpcaoDaPauta($pauta, 1, 'Sim', false), new OpcaoDaPauta($pauta, 2, 'Não', false)];
        $entidades[] = new UnidadeDaAssembleia($assembleia, '101', $semente, $tokens->hash($tokens->token($semente)), 'A');
        if (null !== $emRascunho) {
            $emRascunho($pauta);
        }
        $assembleia->publicar(new \DateTimeImmutable('-2 hours'));
        if (null !== $publicada) {
            $publicada($pauta);
        }
        foreach ($entidades as $entidade) {
            $em->persist($entidade);
        }
        $em->flush();
        $conexao->close();

        return ['assembleiaId' => (int) $assembleia->getId(), 'pautaId' => (int) $pauta->getId(), 'tenantId' => (int) $tenant->getId()];
    }

    /** O resto do cenário cai em cascata com o escritório. */
    private function apagarPorFora(int $tenantId): void
    {
        $conexao = DriverManager::getConnection($this->parametros);
        $conexao->executeStatement('DELETE FROM tenant WHERE id = ?', [$tenantId]);
        $conexao->close();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
