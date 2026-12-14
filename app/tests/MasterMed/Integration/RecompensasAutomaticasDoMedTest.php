<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Integration;

use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedIndicacao;
use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Entity\MedRecompensaConcedida;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Enum\RecompensaDoMed;
use App\MasterMed\Enum\SituacaoDaConta;
use App\MasterMed\Enum\SituacaoDaIndicacao;
use App\MasterMed\Enum\ViaDoResultado;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Repository\MedIndicacaoRepository;
use App\MasterMed\Repository\MedIntegracaoRepository;
use App\MasterMed\Repository\MedOrdemRepository;
use App\MasterMed\Repository\MedAvisoRepository;
use App\MasterMed\Repository\MedPatrocinioRepository;
use App\MasterMed\Repository\MedRecompensaConcedidaRepository;
use App\MasterMed\Service\AplicadorDoFatoDeOrdem;
use App\MasterMed\Service\AssinaturaDoMed;
use App\MasterMed\Service\CofreDasOrdensDoMed;
use App\MasterMed\Service\ConexaoComOMed;
use App\MasterMed\Service\ConfirmadorDaOrdemDoMed;
use App\MasterMed\Service\EnviadorDeOrdensAoMed;
use App\MasterMed\Service\ListaFechadaDasOrdens;
use App\MasterMed\Service\MontadorDaTrilhaDeAuditoria;
use App\MasterMed\Service\RegistroDeSegurancaDoMed;
use App\MasterMed\MessageHandler\ProcessarOrdensDoMedHandler;
use App\MasterMed\Message\ProcessarOrdensDoMed;
use App\MasterMed\UseCase\ConcederRecompensasDoMedUseCase;
use App\MasterMed\UseCase\PedirOrdemAoMedUseCase;
use App\MasterMed\UseCase\ProcessarOrdensDoMedUseCase;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * P8b: a tarefa que concede as recompensas das indicações convertidas (1ª: vitrine, 3ª: fila, 5ª: identidade). Pedido
 * pelo "Sistema", uma concessão por conta e recompensa, recusa do Med não repete, expirada repete até 5 pedidos, duas
 * execuções ao mesmo tempo não duplicam. O Med é um MockHttpClient. Datas relativas ao relógio simulado.
 */
#[CoversClass(ConcederRecompensasDoMedUseCase::class)]
#[CoversClass(MedRecompensaConcedida::class)]
final class RecompensasAutomaticasDoMedTest extends KernelTestCase
{
    private const URL = 'https://med.teste.invalid';

    private EntityManagerInterface $em;
    private MockClock $relogio;
    private LockFactory $travas;
    private bool $medFora = false;
    private int $proximoId = 0;

    /** @var list<string> */
    private array $chamadas = [];

    /** @var list<string> o que a tarefa registrou no log */
    private array $avisos = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->relogio = new MockClock(new \DateTimeImmutable('2026-12-14 10:00:00'));
        $this->travas = new LockFactory(new InMemoryStore());
        $this->proximoId = random_int(100_000, 1_000_000_000);
    }

    /** @return iterable<string, array{int, list<string>}> */
    public static function marcos(): iterable
    {
        yield 'nenhuma indicação convertida' => [0, []];
        yield '1 convertida: vitrine' => [1, ['destaque_na_vitrine']];
        yield '2 convertidas: só a vitrine' => [2, ['destaque_na_vitrine']];
        yield '3 convertidas: vitrine e fila' => [3, ['destaque_na_vitrine', 'fila_prioritaria']];
        yield '5 convertidas: as três' => [5, ['destaque_na_vitrine', 'fila_prioritaria', 'identidade_visual_revisada']];
        yield '9 convertidas: as mesmas três' => [9, ['destaque_na_vitrine', 'fila_prioritaria', 'identidade_visual_revisada']];
    }

    /** @param list<string> $esperadas */
    #[DataProvider('marcos')]
    #[TestDox('concede só as recompensas que a conta já merece (1, 3 e 5 convertidas); depois não repete')]
    public function testMarcos(int $convertidas, array $esperadas): void
    {
        $conta = $this->conta();
        $this->indicacoes($conta, $convertidas);

        $pedidos = $this->conceder();

        self::assertSame(\count($esperadas), $pedidos);
        self::assertSame($esperadas, $this->recompensasDa($conta));
        self::assertSame(0, $this->conceder(), 'a segunda volta não pede de novo o que já foi concedido');
        self::assertSame(\count($esperadas), $this->totalDeOrdens());
    }

    #[TestDox('a ordem sai pelo Sistema, sem usuário, com a conta e a recompensa; confirmada na hora fecha a concessão')]
    public function testOrdemDoSistema(): void
    {
        $conta = $this->conta();
        $this->indicacoes($conta, 1);

        $this->conceder();

        $ordem = $this->em->getRepository(MedOrdem::class)->findOneBy([]);
        self::assertInstanceOf(MedOrdem::class, $ordem);
        self::assertSame(['recompensa.conceder', 'Sistema', null, EstadoDaOrdem::Confirmada], [$ordem->getTipo(), $ordem->getPedidaPorNome(), $ordem->getPedidaPor(), $ordem->getEstado()]);
        self::assertSame('{"contaNoMed":' . $conta->getIdNoMed() . ',"dados":{"recompensa":"destaque_na_vitrine"}}', $this->cofre()->decifrar((string) $ordem->getDados()));
        $concessao = $this->concessoes()->todas()[0];
        $this->em->refresh($concessao);
        self::assertSame([1, true, $ordem->getId()], [$concessao->getPedidos(), $concessao->foiConfirmada(), $concessao->getUltimaOrdem()?->getId()]);
    }

    #[TestDox('conta suspensa, em quarentena ou eliminada não ganha; Med não conectado não faz nada')]
    public function testContaForaDoJogoEMedNaoConectado(): void
    {
        foreach ([SituacaoDaConta::Suspensa, SituacaoDaConta::ExcluidaEmQuarentena, SituacaoDaConta::Eliminada] as $situacao) {
            $this->indicacoes($this->conta($situacao), 1);
        }
        self::assertSame(0, $this->conceder());
        $emTeste = $this->conta(SituacaoDaConta::EmTeste);
        $this->indicacoes($emTeste, 1);
        self::assertSame(0, $this->conceder(new ConexaoComOMed('', '', '')), 'sem Med conectado não pede nada');
        self::assertSame(0, $this->totalDeOrdens());

        self::assertSame(1, $this->conceder(), 'conta em teste ganha');
        self::assertSame(['destaque_na_vitrine'], $this->recompensasDa($emTeste));
    }

    #[TestDox('ordem recusada pelo Med não repete: rodar a tarefa várias vezes mantém uma ordem só')]
    public function testRecusadaNaoRepete(): void
    {
        $conta = $this->conta();
        $this->indicacoes($conta, 1);
        $this->medFora = true;
        $this->conceder();
        $ordem = $this->concessoes()->todas()[0]->getUltimaOrdem();
        self::assertNotNull($ordem);
        $ordem->registrarResposta(false, $this->relogio->now(), 'nao_encontrado', ViaDoResultado::Resposta);
        $this->em->flush();

        $this->relogio->sleep(30 * 3600);
        foreach ([1, 2, 3] as $_) {
            self::assertSame(0, $this->conceder());
        }

        self::assertSame(1, $this->totalDeOrdens());
        $this->em->refresh($this->concessoes()->todas()[0]);
        self::assertFalse($this->concessoes()->todas()[0]->foiConfirmada(), 'continua aguardando o Med');
    }

    #[TestDox('ordem aberta com prazo vigente não repete; expirada sem resposta repete até 5 pedidos e para')]
    public function testExpiradaRepeteAteCinco(): void
    {
        $conta = $this->conta();
        $this->indicacoes($conta, 1);
        $this->medFora = true;

        self::assertSame(1, $this->conceder());
        self::assertSame(0, $this->conceder(), 'ordem ainda aberta e dentro do prazo: não repete');

        $pedidos = 1;
        for ($i = 0; $i < 7; ++$i) {
            $this->relogio->sleep(25 * 3600);
            $pedidos += $this->conceder();
        }

        self::assertSame(RecompensaDoMed::MAXIMO_DE_PEDIDOS, $pedidos);
        self::assertSame(RecompensaDoMed::MAXIMO_DE_PEDIDOS, $this->totalDeOrdens());
        $concessao = $this->concessoes()->todas()[0];
        self::assertSame(RecompensaDoMed::MAXIMO_DE_PEDIDOS, $concessao->getPedidos());
    }

    #[TestDox('duas execuções ao mesmo tempo não duplicam: com a trava da concessão tomada o segundo não pede; ao soltar, pede uma vez')]
    public function testDuasExecucoesNaoDuplicam(): void
    {
        $conta = $this->conta();
        $this->indicacoes($conta, 1);
        $outra = $this->travas->createLock(ConcederRecompensasDoMedUseCase::TRAVA . $conta->getId() . '-destaque_na_vitrine', 30.0);
        self::assertTrue($outra->acquire(false));

        self::assertSame(0, $this->conceder());
        self::assertSame(0, $this->totalDeOrdens());

        $outra->release();
        self::assertSame(1, $this->conceder());
        self::assertSame(0, $this->conceder());
        self::assertSame(1, $this->totalDeOrdens());
        self::assertSame(1, (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM med_recompensa_concedida WHERE conta_id = ?', [$conta->getId()]));
    }

    #[TestDox('o índice único (conta, recompensa) recusa a segunda concessão do mesmo par')]
    public function testIndiceUnico(): void
    {
        $conta = $this->conta();
        $this->em->persist(new MedRecompensaConcedida($conta, RecompensaDoMed::FilaPrioritaria, $this->relogio->now()));
        $this->em->flush();

        $this->expectException(\Doctrine\DBAL\Exception\UniqueConstraintViolationException::class);
        $this->em->persist(new MedRecompensaConcedida($conta, RecompensaDoMed::FilaPrioritaria, $this->relogio->now()));
        $this->em->flush();
    }

    #[TestDox('outra execução grava a mesma concessão no meio da volta: o índice recusa, a conta seguinte ganha a dela e o reenvio das ordens ainda sai')]
    public function testCorridaNoIndiceNaoDerrubaATarefa(): void
    {
        $primeira = $this->conta();
        $this->indicacoes($primeira, 1);
        $segunda = $this->conta();
        $this->indicacoes($segunda, 1);
        $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
        $esperando = new MedOrdem(idDaOrdem: '11111111-1111-4111-8111-111111111111', tipo: 'conta.suspender', pedidaPorNome: 'Master', pedidaEm: $agora->modify('-10 minutes'), expiraEm: $agora->modify('+1 day'), conta: $segunda, dados: $this->cofre()->cifrar('{"contaNoMed":' . $segunda->getIdNoMed() . ',"dados":{}}'), proximaTentativaEm: $agora->modify('-5 minutes'));
        $this->em->persist($esperando);
        $this->em->flush();
        $this->gravarAntesAConcessaoDa((int) $primeira->getId());

        ($this->handler())(new ProcessarOrdensDoMed());

        self::assertTrue($this->em->isOpen());
        $banco = self::getContainer()->get(Connection::class);
        self::assertSame([['pedidos' => 1, 'ultima_ordem_id' => null]], $banco->fetchAllAssociative('SELECT pedidos, ultima_ordem_id FROM med_recompensa_concedida WHERE conta_id = ?', [$primeira->getId()]), 'fica só a da outra execução');
        self::assertSame(0, (int) $banco->fetchOne('SELECT COUNT(*) FROM med_ordem WHERE conta_id = ?', [$primeira->getId()]), 'a ordem desta volta voltou atrás junto');
        self::assertSame(['destaque_na_vitrine'], $this->recompensasDa($segunda), 'a volta seguiu com a conta seguinte');
        self::assertSame('confirmada', $banco->fetchOne('SELECT estado FROM med_ordem WHERE id_da_ordem = ?', [$esperando->getIdDaOrdem()]), 'o reenvio rodou depois da falha');
        self::assertSame(['med_api.recompensa_ja_concedida'], $this->avisos);
    }

    #[TestDox('no contêiner a tarefa recebe as recompensas e o envio recebe quem confirma: nenhum dos dois fica nulo em silêncio')]
    public function testOContainerLigaAsPecas(): void
    {
        $handler = self::getContainer()->get(ProcessarOrdensDoMedHandler::class);
        $enviador = self::getContainer()->get(EnviadorDeOrdensAoMed::class);

        self::assertInstanceOf(ConcederRecompensasDoMedUseCase::class, (new \ReflectionProperty($handler, 'recompensas'))->getValue($handler));
        self::assertNotNull((new \ReflectionProperty($handler, 'logger'))->getValue($handler));
        self::assertInstanceOf(ConfirmadorDaOrdemDoMed::class, (new \ReflectionProperty($enviador, 'confirmador'))->getValue($enviador));
    }

    #[TestDox('fato ordem.confirmada fecha a concessão; resposta atrasada de ordem antiga não a fecha')]
    public function testConfirmacaoPeloFatoSoDaUltimaOrdem(): void
    {
        $conta = $this->conta();
        $this->indicacoes($conta, 1);
        $this->medFora = true;
        $this->conceder();
        $antiga = $this->concessoes()->todas()[0]->getUltimaOrdem();
        self::assertNotNull($antiga);
        $this->relogio->sleep(25 * 3600);
        $this->conceder();
        $nova = $this->concessoes()->todas()[0]->getUltimaOrdem();
        self::assertNotNull($nova);
        self::assertNotSame($antiga->getIdDaOrdem(), $nova->getIdDaOrdem());

        $this->aplicarFato($antiga->getIdDaOrdem(), $conta);
        $this->em->refresh($this->concessoes()->todas()[0]);
        self::assertFalse($this->concessoes()->todas()[0]->foiConfirmada(), 'ordem antiga ignorada');

        $this->aplicarFato($nova->getIdDaOrdem(), $conta);
        $this->em->refresh($this->concessoes()->todas()[0]);
        self::assertTrue($this->concessoes()->todas()[0]->foiConfirmada());
    }

    #[TestDox('a trilha de auditoria mostra a recompensa pedida pelo Sistema, com a conta e o nome da recompensa, sem texto fixo')]
    public function testTrilhaMostraOSistema(): void
    {
        $conta = $this->conta();
        $this->indicacoes($conta, 3);
        $this->conceder();

        $linhas = self::getContainer()->get(MontadorDaTrilhaDeAuditoria::class)->montar(\DateTimeImmutable::createFromInterface($this->relogio->now()));

        $dasRecompensas = array_values(array_filter($linhas, static fn ($l): bool => $l->acao === 'Recompensa concedida'));
        self::assertCount(2, $dasRecompensas, 'uma linha por recompensa pedida');
        foreach ($dasRecompensas as $linha) {
            self::assertSame('Sistema', $linha->responsavel);
            self::assertSame('Dra. Espelho', $linha->conta);
        }
        $detalhes = implode(' | ', array_map(static fn ($l): string => (string) $l->detalhe, $dasRecompensas));
        self::assertStringContainsString('Destaque na vitrine', $detalhes);
        self::assertStringContainsString('Fila prioritária', $detalhes);
    }

    private function aplicarFato(string $idDaOrdem, MedConta $conta): void
    {
        $c = self::getContainer();
        $aplicador = new AplicadorDoFatoDeOrdem($c->get(MedOrdemRepository::class), $c->get(MedContaRepository::class), $this->confirmador());
        $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
        $aplicador->aplicar(new FatoDoMed('m', 1, 'ordem.confirmada', $agora, ['ordem' => $idDaOrdem, 'tipo' => 'recompensa.conceder', 'conta' => $conta->getIdNoMed(), 'motivo' => null]), $agora);
        $this->em->flush();
    }

    /** Uma vez só, na hora de gravar a concessão desta conta, outra execução grava a mesma antes. */
    private function gravarAntesAConcessaoDa(int $idDaConta): void
    {
        $this->em->getEventManager()->addEventListener([Events::onFlush], new class ($idDaConta) {
            private bool $feito = false;

            public function __construct(private readonly int $idDaConta)
            {
            }

            public function onFlush(OnFlushEventArgs $args): void
            {
                foreach ($args->getObjectManager()->getUnitOfWork()->getScheduledEntityInsertions() as $nova) {
                    if (!$this->feito && $nova instanceof MedRecompensaConcedida && $nova->getConta()->getId() === $this->idDaConta) {
                        $this->feito = true;
                        $args->getObjectManager()->getConnection()->executeStatement(
                            'INSERT INTO med_recompensa_concedida (conta_id, recompensa, concedida_em, pedidos) VALUES (?, ?, ?, 1)',
                            [$this->idDaConta, $nova->getRecompensa()->value, '2026-12-14 10:00:00'],
                        );
                    }
                }
            }
        });
    }

    private function handler(): ProcessarOrdensDoMedHandler
    {
        $c = self::getContainer();
        $processar = new ProcessarOrdensDoMedUseCase($c->get(MedOrdemRepository::class), $this->conexao(), $this->enviador($this->conexao()), $c->get(EscopoDeAuditoriaDePlataforma::class), $this->em, $this->relogio, new NullLogger());

        return new ProcessarOrdensDoMedHandler($this->travas, $processar, $this->sut($this->conexao()), $this->logger());
    }

    private function logger(): AbstractLogger
    {
        return new class ($this->avisos) extends AbstractLogger {
            /** @param list<string> $avisos */
            public function __construct(private array &$avisos)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->avisos[] = (string) $message;
            }
        };
    }

    private function conexao(): ConexaoComOMed
    {
        return new ConexaoComOMed(self::URL, $this->ambiente('MED_ORDENS_CHAVE_ID'), $this->ambiente('MED_ORDENS_SEGREDO'));
    }

    private function conceder(?ConexaoComOMed $conexao = null): int
    {
        return $this->sut($conexao ?? $this->conexao())->executar();
    }

    private function enviador(ConexaoComOMed $conexao): EnviadorDeOrdensAoMed
    {
        $c = self::getContainer();

        return new EnviadorDeOrdensAoMed(
            $this->http(),
            $conexao,
            new AssinaturaDoMed(),
            $this->cofre(),
            $c->get(MedIntegracaoRepository::class),
            new RegistroDeSegurancaDoMed(new NullLogger()),
            $c->get(EscopoDeAuditoriaDePlataforma::class),
            $this->em,
            $this->relogio,
            $this->confirmador(),
        );
    }

    private function sut(ConexaoComOMed $conexao): ConcederRecompensasDoMedUseCase
    {
        $c = self::getContainer();
        $pedirOrdem = new PedirOrdemAoMedUseCase(
            new ListaFechadaDasOrdens(),
            $c->get(MedContaRepository::class),
            $this->cofre(),
            $this->enviador($conexao),
            $c->get(EscopoDeAuditoriaDePlataforma::class),
            $this->em,
            $this->relogio,
            new NullLogger(),
        );

        return new ConcederRecompensasDoMedUseCase($conexao, $c->get(MedIndicacaoRepository::class), $this->concessoes(), $pedirOrdem, $this->em, $c->get(ManagerRegistry::class), $this->travas, $this->relogio, $this->logger());
    }

    private function confirmador(): ConfirmadorDaOrdemDoMed
    {
        return new ConfirmadorDaOrdemDoMed(self::getContainer()->get(MedPatrocinioRepository::class), $this->concessoes(), self::getContainer()->get(MedAvisoRepository::class));
    }

    private function concessoes(): MedRecompensaConcedidaRepository
    {
        return self::getContainer()->get(MedRecompensaConcedidaRepository::class);
    }

    private function conta(SituacaoDaConta $situacao = SituacaoDaConta::Ativa): MedConta
    {
        $agora = new \DateTimeImmutable('2026-12-10 08:00:00');
        $conta = new MedConta(++$this->proximoId, new \DateTimeImmutable('2026-12-01'), $agora, $agora, $agora, nomeDoMedico: 'Dra. Espelho', situacao: $situacao);
        $this->em->persist($conta);
        $this->em->flush();

        return $conta;
    }

    private function indicacoes(MedConta $conta, int $convertidas): void
    {
        $agora = new \DateTimeImmutable('2026-12-10 08:00:00');
        for ($i = 0; $i < $convertidas; ++$i) {
            $this->em->persist(new MedIndicacao($conta, ++$this->proximoId, 'Indicado ' . $i, $agora->modify('+' . $i . ' days'), SituacaoDaIndicacao::ContaCriada, $agora, $agora, $agora));
        }
        $this->em->persist(new MedIndicacao($conta, ++$this->proximoId, 'Pendente', $agora, SituacaoDaIndicacao::ConviteEnviado, $agora, $agora, $agora));
        $this->em->flush();
    }

    /** @return list<string> as recompensas já gravadas da conta, na ordem do catálogo */
    private function recompensasDa(MedConta $conta): array
    {
        $gravadas = array_map(
            static fn (MedRecompensaConcedida $c): string => $c->getRecompensa()->value,
            array_filter($this->concessoes()->todas(), static fn (MedRecompensaConcedida $c): bool => $c->getConta()->getId() === $conta->getId()),
        );

        return array_values(array_filter(
            array_map(static fn (RecompensaDoMed $r): string => $r->value, RecompensaDoMed::cases()),
            static fn (string $valor): bool => \in_array($valor, $gravadas, true),
        ));
    }

    private function http(): MockHttpClient
    {
        return new MockHttpClient(function (string $metodo, string $url, array $opcoes): MockResponse {
            $this->chamadas[] = (string) $opcoes['body'];

            return $this->medFora ? new MockResponse('', ['http_code' => 500]) : new MockResponse('{"resultado":"executada"}');
        });
    }

    private function totalDeOrdens(): int
    {
        return (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM med_ordem');
    }

    private function cofre(): CofreDasOrdensDoMed
    {
        $segredo = self::getContainer()->getParameter('kernel.secret');
        self::assertIsString($segredo);

        return new CofreDasOrdensDoMed($segredo);
    }

    private function ambiente(string $nome): string
    {
        $valor = $_ENV[$nome] ?? $_SERVER[$nome] ?? getenv($nome);
        self::assertIsString($valor);

        return $valor;
    }
}
