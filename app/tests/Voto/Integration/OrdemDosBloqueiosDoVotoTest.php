<?php

declare(strict_types=1);

namespace App\Tests\Voto\Integration;

use App\Entity\Tenant\Tenant;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\LiberacaoDoVoto;
use App\Voto\Entity\OpcaoDaPauta;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\PesoDoVoto;
use App\Voto\Service\TokenDaUnidade;
use App\Voto\UseCase\ArquivarAssembleiaUseCase;
use App\Voto\UseCase\EncerrarPautaPorPrazoVencidoUseCase;
use App\Voto\UseCase\EnviarMensagemAMesaPeloLinkUseCase;
use App\Voto\UseCase\RegistrarOcorrenciaDaVotacaoUseCase;
use App\Voto\UseCase\RegistrarPresencaUseCase;
use App\Voto\UseCase\ReiniciarSimulacaoDaAssembleiaUseCase;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A mesma unidade vota e, no mesmo instante, manda uma ocorrência ou uma mensagem à mesa sobre aquela pauta. O voto
 * trava a pauta e depois a unidade. Se o outro fluxo trava a unidade primeiro, o INSERT dele pede a pauta pela chave
 * estrangeira (FOR KEY SHARE, que o FOR UPDATE do voto barra), cada um espera o outro e o PostgreSQL recusa um deles.
 *
 * Duas conexões de verdade, fora do DAMA (o modelo do `AutorizacaoConcorrenteTest`): o cenário é confirmado por fora e
 * apagado no fim, e o voto roda em `Support/voto_concorrente.php`.
 */
#[CoversClass(RegistrarOcorrenciaDaVotacaoUseCase::class)]
#[CoversClass(EnviarMensagemAMesaPeloLinkUseCase::class)]
#[CoversClass(RegistrarPresencaUseCase::class)]
#[Group('voto')]
final class OrdemDosBloqueiosDoVotoTest extends KernelTestCase
{
    /** @var array<string, mixed> */
    private array $parametros = [];

    protected function setUp(): void
    {
        self::bootKernel();
    }

    /** @param class-string<RegistrarOcorrenciaDaVotacaoUseCase|EnviarMensagemAMesaPeloLinkUseCase> $fluxo */
    #[TestDox('voto e envio da mesma unidade no mesmo instante: um espera o outro e os dois são gravados')]
    #[DataProvider('fluxos')]
    public function testVotoEEnvioNaoSeTravam(string $fluxo, string $tabela): void
    {
        $cenario = $this->cenarioConfirmadoPorFora();
        $conexao = $this->em()->getConnection();
        $conexao->beginTransaction();
        try {
            $conexao->executeStatement("SET LOCAL lock_timeout = '15s'");
            $voto = $this->votarEmOutroProcesso($cenario + ['pid' => (int) $conexao->fetchOne('SELECT pg_backend_pid()')], $canais);
            try {
                self::assertSame('pauta', trim((string) fgets($canais[1])), 'o voto travou a pauta');
                $recusa = $this->enviar($fluxo, $cenario);
            } finally {
                $fimDoVoto = trim((string) stream_get_contents($canais[1]) . (string) stream_get_contents($canais[2]));
                proc_close($voto);
            }

            self::assertSame([null, 'confirmou'], [$recusa, $fimDoVoto], 'nenhum dos dois pode ser recusado (40P01 = deadlock)');
            self::assertSame(1, (int) $conexao->fetchOne("SELECT count(*) FROM {$tabela} WHERE unidade_id = ? AND pauta_id = ?", [$cenario['unidadeId'], $cenario['pautaId']]));
        } finally {
            // Desfaz o savepoint para soltar as linhas: o DAMA só desfaz a transação dele no fim da execução inteira.
            try {
                $conexao->rollBack();
            } finally {
                $this->apagarPorFora($cenario['tenantId']);
            }
        }
    }

    #[TestDox('presença no mesmo instante de $_dataName: espera a pauta, ninguém é recusado, e a última pauta encerrada não ganha presença')]
    #[DataProvider('presencas')]
    public function testPresencaEsperaAPauta(bool $encerra, bool $presente): void
    {
        $cenario = $this->cenarioConfirmadoPorFora(aberta: true);
        $conexao = $this->em()->getConnection();
        $conexao->beginTransaction();
        try {
            $conexao->executeStatement("SET LOCAL lock_timeout = '15s'");
            $outro = $this->votarEmOutroProcesso($cenario + ['encerra' => $encerra, 'pid' => (int) $conexao->fetchOne('SELECT pg_backend_pid()')], $canais);
            try {
                self::assertSame('pauta', trim((string) fgets($canais[1])), 'o outro processo travou a pauta');
                $saida = static::getContainer()->get(RegistrarPresencaUseCase::class)->executar($cenario['token']);
            } finally {
                $fim = trim((string) stream_get_contents($canais[1]) . (string) stream_get_contents($canais[2]));
                proc_close($outro);
            }

            self::assertSame(['confirmou', $presente], [$fim, $saida->registrada]);
            self::assertSame($presente, null !== $conexao->fetchOne('SELECT presente_em FROM voto.assembleia_unidade WHERE id = ?', [$cenario['unidadeId']]));
        } finally {
            try {
                $conexao->rollBack();
            } finally {
                $this->apagarPorFora($cenario['tenantId']);
            }
        }
    }

    /** A mesa moveu a segunda pauta para cima: a ordem da tela é o contrário da ordem dos ids, que é a da presença. */
    #[TestDox('$_dataName no mesmo instante de uma presença, com as pautas fora da ordem dos ids: nenhum dos dois é recusado')]
    #[DataProvider('fluxosDeVariasPautas')]
    public function testFluxoDeVariasPautasTravaNaOrdemDaPresenca(string $fluxo): void
    {
        $vencidas = EncerrarPautaPorPrazoVencidoUseCase::class === $fluxo;
        $cenario = $this->cenarioConfirmadoPorFora(aberta: $vencidas, vencida: $vencidas, simulacao: ReiniciarSimulacaoDaAssembleiaUseCase::class === $fluxo, segundaPauta: true);
        self::assertLessThan($cenario['segundaPautaId'], $cenario['pautaId']);
        $conexao = $this->em()->getConnection();
        $conexao->beginTransaction();
        try {
            $conexao->executeStatement("SET LOCAL lock_timeout = '15s'");
            $presenca = $this->votarEmOutroProcesso($cenario + ['pid' => (int) $conexao->fetchOne('SELECT pg_backend_pid()')], $canais);
            try {
                self::assertSame('pauta', trim((string) fgets($canais[1])), 'a presença travou a primeira pauta');
                $recusa = null;
                try {
                    $this->executarFluxo($fluxo, $cenario);
                } catch (DriverException $erro) {
                    $recusa = $erro->getSQLState();
                }
            } finally {
                $fim = trim((string) stream_get_contents($canais[1]) . (string) stream_get_contents($canais[2]));
                proc_close($presenca);
            }

            self::assertSame([null, 'confirmou'], [$recusa, $fim], 'nenhum dos dois pode ser recusado (40P01 = deadlock)');
        } finally {
            try {
                $conexao->rollBack();
            } finally {
                $this->apagarPorFora($cenario['tenantId']);
            }
        }
    }

    /** @return iterable<string, array{class-string}> */
    public static function fluxosDeVariasPautas(): iterable
    {
        yield 'arquivar' => [ArquivarAssembleiaUseCase::class];
        yield 'reiniciar a simulação' => [ReiniciarSimulacaoDaAssembleiaUseCase::class];
        yield 'encerrar por prazo vencido' => [EncerrarPautaPorPrazoVencidoUseCase::class];
    }

    /** @param array{tenantId: int, assembleiaId: int} $cenario */
    private function executarFluxo(string $fluxo, array $cenario): void
    {
        $container = static::getContainer();
        $assembleia = $this->em()->find(Assembleia::class, $cenario['assembleiaId']);
        self::assertInstanceOf(Assembleia::class, $assembleia);
        match ($fluxo) {
            ArquivarAssembleiaUseCase::class => $container->get(ArquivarAssembleiaUseCase::class)->executar($assembleia->getTenant(), $cenario['assembleiaId'], 'Assembleia terminada', 'Mesa'),
            ReiniciarSimulacaoDaAssembleiaUseCase::class => $container->get(ReiniciarSimulacaoDaAssembleiaUseCase::class)->executar($assembleia->getTenant(), $cenario['assembleiaId']),
            EncerrarPautaPorPrazoVencidoUseCase::class => self::assertSame(2, $container->get(EncerrarPautaPorPrazoVencidoUseCase::class)->executar($assembleia)),
            default => self::fail($fluxo),
        };
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function presencas(): iterable
    {
        yield 'um voto da mesma unidade' => [false, true];
        yield 'o encerramento da última pauta' => [true, false];
    }

    /** @return iterable<string, array{class-string, string}> */
    public static function fluxos(): iterable
    {
        yield 'ocorrência' => [RegistrarOcorrenciaDaVotacaoUseCase::class, 'voto.ocorrencia_da_votacao'];
        yield 'mensagem à mesa' => [EnviarMensagemAMesaPeloLinkUseCase::class, 'voto.mensagem_da_mesa'];
    }

    /**
     * @param class-string<RegistrarOcorrenciaDaVotacaoUseCase|EnviarMensagemAMesaPeloLinkUseCase> $fluxo
     * @param array{token: string, pautaId: int, unidadeId: int, tenantId: int}                    $cenario
     *
     * @return string|null o SQLSTATE, se o banco recusou
     */
    private function enviar(string $fluxo, array $cenario): ?string
    {
        try {
            static::getContainer()->get($fluxo)->executar($cenario['token'], $cenario['pautaId'], 'No mesmo instante do voto');

            return null;
        } catch (DriverException $erro) {
            return $erro->getSQLState();
        }
    }

    /**
     * @param array<string, mixed>      $cenario
     * @param array<int, resource>|null $canais
     *
     * @return resource
     */
    private function votarEmOutroProcesso(array $cenario, ?array &$canais)
    {
        $voto = proc_open(
            [\PHP_BINARY, __DIR__ . '/../Support/voto_concorrente.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $canais,
            null,
            array_merge(getenv(), ['VOTO_TRAVA' => json_encode($this->parametros + $cenario, \JSON_THROW_ON_ERROR)]),
        );
        self::assertIsResource($voto);

        return $voto;
    }

    /** @return array{token: string, pautaId: int, segundaPautaId: int|null, unidadeId: int, assembleiaId: int, tenantId: int} */
    private function cenarioConfirmadoPorFora(bool $aberta = false, bool $vencida = false, bool $simulacao = false, bool $segundaPauta = false): array
    {
        $doTeste = $this->em();
        $this->parametros = array_intersect_key($doTeste->getConnection()->getParams(), array_flip(['driver', 'host', 'port', 'dbname', 'user', 'password', 'charset', 'serverVersion']));
        $conexao = DriverManager::getConnection($this->parametros);
        $em = new EntityManager($conexao, $doTeste->getConfiguration());

        $tokens = static::getContainer()->get(TokenDaUnidade::class);
        $semente = bin2hex(random_bytes(16));
        $token = $tokens->token($semente);
        $tenant = (new Tenant())->setName('Escritório dos bloqueios ' . uniqid())->setIsActive(true);
        $liberacao = new LiberacaoDoVoto($tenant);
        $liberacao->liberar();
        $assembleia = new Assembleia($tenant, 'Assembleia dos bloqueios', PesoDoVoto::Unidade, 'Gestor');
        $pauta = new PautaDaAssembleia($assembleia, 1, 'Aprovação das contas');
        $opcoes = [new OpcaoDaPauta($pauta, 1, 'Sim', false), new OpcaoDaPauta($pauta, 2, 'Não', false)];
        $unidade = new UnidadeDaAssembleia($assembleia, '101', $semente, $tokens->hash($token), 'A', null, null, 'Pessoa de teste');
        $pautas = [$pauta];
        if ($segundaPauta) {
            $pautas[] = new PautaDaAssembleia($assembleia, 1, 'Obras');
            $pauta->reposicionar(2);
            array_push($opcoes, new OpcaoDaPauta($pautas[1], 1, 'Sim', false), new OpcaoDaPauta($pautas[1], 2, 'Não', false));
        }
        if ($simulacao) {
            $assembleia->definirSimulacao(true);
        }
        $assembleia->publicar(new \DateTimeImmutable('-1 hour'));
        foreach ($aberta ? $pautas : [] as $item) {
            $item->abrir('Gestor', 1, $vencida ? new \DateTimeImmutable('-5 minutes') : null, new \DateTimeImmutable('-30 minutes'));
        }
        foreach ([$tenant, $liberacao, $assembleia, ...$pautas, ...$opcoes, $unidade] as $entidade) {
            $em->persist($entidade);
        }
        $em->flush();
        $conexao->close();

        return ['token' => $token, 'pautaId' => (int) $pauta->getId(), 'segundaPautaId' => isset($pautas[1]) ? (int) $pautas[1]->getId() : null, 'unidadeId' => (int) $unidade->getId(), 'assembleiaId' => (int) $assembleia->getId(), 'tenantId' => (int) $tenant->getId()];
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
