<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Integration;

use App\Entity\Auth\User;
use App\MasterMed\DTO\CadastroDePatrocinioInput;
use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\DTO\OrdemPedidaOutput;
use App\MasterMed\DTO\PedidoDeMudancaDoPatrocinioInput;
use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Entity\MedPatrocinio;
use App\MasterMed\Enum\AcaoSobreOPatrocinio;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Exception\CadastroDePatrocinioRecusado;
use App\MasterMed\Exception\MudancaDoPatrocinioRecusada;
use App\MasterMed\Repository\MedAvisoRepository;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Repository\MedIntegracaoRepository;
use App\MasterMed\Repository\MedOrdemRepository;
use App\MasterMed\Repository\MedPatrocinioRepository;
use App\MasterMed\Repository\MedRecompensaConcedidaRepository;
use App\MasterMed\Service\AplicadorDoFatoDeOrdem;
use App\MasterMed\Service\AssinaturaDoMed;
use App\MasterMed\Service\CofreDasOrdensDoMed;
use App\MasterMed\Service\ConexaoComOMed;
use App\MasterMed\Service\ConfirmadorDaOrdemDoMed;
use App\MasterMed\Service\EnviadorDeOrdensAoMed;
use App\MasterMed\Service\LeitorDosDadosDoPatrocinio;
use App\MasterMed\Service\ListaFechadaDasOrdens;
use App\MasterMed\Service\RegistroDeSegurancaDoMed;
use App\MasterMed\UseCase\CadastrarPatrocinioUseCase;
use App\MasterMed\UseCase\PedirMudancaDoPatrocinioUseCase;
use App\MasterMed\UseCase\PedirOrdemAoMedUseCase;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use App\Tests\Factory\Auth\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Zenstruck\Foundry\Test\Factories;

/**
 * P8b: cadastrar, ligar e desligar o patrocínio. Cadastrar nunca manda ordem; ligar e desligar só PEDEM ao Med e o espelho
 * (`noAr`) só muda com a confirmação (pela resposta na hora ou pelo fato `ordem.confirmada`), e só da ÚLTIMA ordem do
 * patrocínio. O Med é um MockHttpClient; nada sai para a rede. Datas relativas ao relógio simulado.
 */
#[CoversClass(CadastrarPatrocinioUseCase::class)]
#[CoversClass(PedirMudancaDoPatrocinioUseCase::class)]
#[CoversClass(ConfirmadorDaOrdemDoMed::class)]
#[CoversClass(AplicadorDoFatoDeOrdem::class)]
#[CoversClass(MedPatrocinio::class)]
final class PatrocinioDoMedTest extends KernelTestCase
{
    use Factories;

    private const URL = 'https://med.teste.invalid';

    private EntityManagerInterface $em;
    private MockClock $relogio;
    private User $master;
    private LockFactory $travas;
    private bool $medFora = false;

    /** @var list<string> */
    private array $chamadas = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->relogio = new MockClock(new \DateTimeImmutable('2026-12-14 10:00:00'));
        $this->master = UserFactory::createOne(['fullName' => 'Dra. Master Teste'])->_real();
        $this->travas = new LockFactory(new InMemoryStore());
    }

    #[TestDox('cadastrar: nasce desligado, sem ordem, sem chamada ao Med, com quem cadastrou e auditoria sem escritório')]
    public function testCadastrarNasceDesligado(): void
    {
        $p = $this->cadastrar();

        self::assertNotNull($p->getId());
        self::assertSame([false, null, [], 'Dra. Master Teste', 150000], [$p->isNoAr(), $p->getUltimaOrdem(), $this->chamadas, $p->getCriadoPorNome(), $p->getValorMensalCentavos()]);
        self::assertSame(0, $this->total('med_ordem'));
        $auditoria = self::getContainer()->get(Connection::class)->fetchAllAssociative('SELECT action, tenant_id FROM audit_log WHERE entity_class = ? AND CAST(changes AS TEXT) LIKE ? ORDER BY id', [MedPatrocinio::class, '%Lab Vida%']);
        self::assertNotSame([], $auditoria, 'o cadastro foi auditado');
        self::assertSame('create', $auditoria[0]['action']);
        self::assertNull($auditoria[0]['tenant_id']);
    }

    #[TestDox('cadastro recusado não grava nada')]
    public function testCadastroRecusadoNaoGrava(): void
    {
        $antes = $this->total('med_patrocinio');

        try {
            $this->cadastrar(valor: '0');
            self::fail('esperava recusa');
        } catch (CadastroDePatrocinioRecusado $r) {
            self::assertSame(CadastroDePatrocinioRecusado::VALOR_INVALIDO, $r->codigo);
        }

        self::assertSame($antes, $this->total('med_patrocinio'));
    }

    #[TestDox('ligar: ordem patrocinio.publicar com os dados completos, ligada ao patrocínio; confirmada na hora liga o espelho')]
    public function testLigarConfirmadoNaHora(): void
    {
        $p = $this->cadastrar(ufs: 'DF, GO');

        $saida = $this->pedir(AcaoSobreOPatrocinio::Publicar, $p);

        $ordem = $this->ordem($saida->idDaOrdem);
        self::assertSame(['patrocinio.publicar', EstadoDaOrdem::Confirmada, null], [$ordem->getTipo(), $ordem->getEstado(), $ordem->getConta()]);
        self::assertSame(
            '{"contaNoMed":null,"dados":{"id":' . $p->getId() . ',"patrocinador":"Lab Vida","segmento":"Laboratório","peca":"Banner da home","inicio":"2026-12-14","fim":null,"ufs":["DF","GO"]}}',
            $this->cofre()->decifrar((string) $ordem->getDados()),
        );
        $this->em->refresh($p);
        self::assertSame([$ordem->getId(), true], [$p->getUltimaOrdem()?->getId(), $p->isNoAr()]);

        $this->pedir(AcaoSobreOPatrocinio::Pausar, $p);
        $this->em->refresh($p);
        self::assertFalse($p->isNoAr(), 'desligar confirmado desliga o espelho');
    }

    #[TestDox('Med fora do ar: a ordem fica pendente e o espelho não muda; o fato ordem.confirmada liga')]
    public function testLigarConfirmadoPeloFato(): void
    {
        $this->medFora = true;
        $p = $this->cadastrar();
        $saida = $this->pedir(AcaoSobreOPatrocinio::Publicar, $p);
        $this->em->refresh($p);
        self::assertFalse($p->isNoAr());

        $this->aplicarFatoConfirmado($saida->idDaOrdem);

        $this->em->refresh($p);
        self::assertTrue($p->isNoAr());
    }

    #[TestDox('resposta atrasada de ordem antiga não muda o estado: só a última ordem do patrocínio vale')]
    public function testRespostaAtrasadaDeOrdemAntigaNaoMuda(): void
    {
        $this->medFora = true;
        $p = $this->cadastrar();
        $antiga = $this->pedir(AcaoSobreOPatrocinio::Publicar, $p);
        $this->relogio->sleep(25 * 3600);
        $nova = $this->pedir(AcaoSobreOPatrocinio::Publicar, $p);
        self::assertNotSame($antiga->idDaOrdem, $nova->idDaOrdem);

        $this->aplicarFatoConfirmado($antiga->idDaOrdem);
        $this->em->refresh($p);
        self::assertFalse($p->isNoAr(), 'a confirmação da ordem antiga é ignorada');

        $this->aplicarFatoConfirmado($nova->idDaOrdem);
        $this->em->refresh($p);
        self::assertTrue($p->isNoAr());
    }

    /** @return iterable<string, array{AcaoSobreOPatrocinio, bool, ?string}> ação, já no ar, fim */
    public static function situacoes(): iterable
    {
        yield 'pausar o desligado' => [AcaoSobreOPatrocinio::Pausar, false, null];
        yield 'ligar o que já está no ar' => [AcaoSobreOPatrocinio::Publicar, true, null];
        yield 'ligar o encerrado' => [AcaoSobreOPatrocinio::Publicar, false, 'ontem'];
    }

    #[DataProvider('situacoes')]
    #[TestDox('a ação que não cabe na situação recusa situacao_nao_permite e nada é gravado nem enviado')]
    public function testSituacaoNaoPermite(AcaoSobreOPatrocinio $acao, bool $noAr, ?string $fim): void
    {
        $p = $this->cadastrar();
        if ($noAr) {
            $this->pedir(AcaoSobreOPatrocinio::Publicar, $p);
        }
        if ($fim === 'ontem') {
            $this->em->getConnection()->executeStatement('UPDATE med_patrocinio SET inicio = ?, fim = ? WHERE id = ?', ['2026-11-01', '2026-12-13', $p->getId()]);
            $this->em->clear();
        }
        $ordensAntes = $this->total('med_ordem');
        $chamadasAntes = \count($this->chamadas);

        $this->esperaRecusa(MudancaDoPatrocinioRecusada::SITUACAO_NAO_PERMITE, fn () => $this->pedirPorId($acao, (int) $p->getId()));

        self::assertSame([$ordensAntes, $chamadasAntes], [$this->total('med_ordem'), \count($this->chamadas)]);
    }

    #[TestDox('patrocínio que não existe: recusa patrocinio_desconhecido; Med não conectado: med_nao_conectado')]
    public function testDesconhecidoEMedNaoConectado(): void
    {
        $this->esperaRecusa(MudancaDoPatrocinioRecusada::PATROCINIO_DESCONHECIDO, fn () => $this->pedirPorId(AcaoSobreOPatrocinio::Publicar, 1_999_999_999));
        $p = $this->cadastrar();
        $this->esperaRecusa(MudancaDoPatrocinioRecusada::MED_NAO_CONECTADO, fn () => $this->pedirPorId(AcaoSobreOPatrocinio::Publicar, (int) $p->getId(), new ConexaoComOMed('', '', '')));
        self::assertSame([0, []], [$this->total('med_ordem'), $this->chamadas]);
    }

    #[TestDox('pedido aberto segura o patrocínio (pedido_aberto); a trava tomada por outro clique também; o prazo de 24 h solta')]
    public function testPedidoAbertoETrava(): void
    {
        $this->medFora = true;
        $p = $this->cadastrar();
        $this->pedir(AcaoSobreOPatrocinio::Publicar, $p);

        $this->esperaRecusa(MudancaDoPatrocinioRecusada::PEDIDO_ABERTO, fn () => $this->pedir(AcaoSobreOPatrocinio::Publicar, $p));
        self::assertSame(1, $this->total('med_ordem'));

        $outroClique = $this->travas->createLock(PedirMudancaDoPatrocinioUseCase::TRAVA . $p->getId(), 30.0);
        self::assertTrue($outroClique->acquire(false));
        $this->relogio->sleep(25 * 3600);
        $this->esperaRecusa(MudancaDoPatrocinioRecusada::PEDIDO_ABERTO, fn () => $this->pedir(AcaoSobreOPatrocinio::Publicar, $p));
        $outroClique->release();

        $this->pedir(AcaoSobreOPatrocinio::Publicar, $p);
        self::assertSame(2, $this->total('med_ordem'));
    }

    private function cadastrar(string $valor = '1.500,00', string $ufs = ''): MedPatrocinio
    {
        $c = self::getContainer();
        $sut = new CadastrarPatrocinioUseCase(new LeitorDosDadosDoPatrocinio(), $c->get(EscopoDeAuditoriaDePlataforma::class), $this->em, $this->relogio);

        return $sut->executar(new CadastroDePatrocinioInput('Lab Vida', 'Laboratório', 'Banner da home', $valor, '2026-12-14', '', $ufs, $this->master));
    }

    private function pedir(AcaoSobreOPatrocinio $acao, MedPatrocinio $p): OrdemPedidaOutput
    {
        return $this->pedirPorId($acao, (int) $p->getId());
    }

    private function pedirPorId(AcaoSobreOPatrocinio $acao, int $id, ?ConexaoComOMed $conexao = null): OrdemPedidaOutput
    {
        $c = self::getContainer();
        $conexao ??= new ConexaoComOMed(self::URL, $this->ambiente('MED_ORDENS_CHAVE_ID'), $this->ambiente('MED_ORDENS_SEGREDO'));
        $enviador = new EnviadorDeOrdensAoMed(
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
        $pedirOrdem = new PedirOrdemAoMedUseCase(
            new ListaFechadaDasOrdens(),
            $c->get(MedContaRepository::class),
            $this->cofre(),
            $enviador,
            $c->get(EscopoDeAuditoriaDePlataforma::class),
            $this->em,
            $this->relogio,
            new NullLogger(),
        );
        $sut = new PedirMudancaDoPatrocinioUseCase($conexao, $c->get(MedPatrocinioRepository::class), $pedirOrdem, $this->travas, $this->relogio);

        return $sut->executar(new PedidoDeMudancaDoPatrocinioInput($acao, $id, $this->master));
    }

    private function confirmador(): ConfirmadorDaOrdemDoMed
    {
        $c = self::getContainer();

        return new ConfirmadorDaOrdemDoMed($c->get(MedPatrocinioRepository::class), $c->get(MedRecompensaConcedidaRepository::class), $c->get(MedAvisoRepository::class));
    }

    private function aplicarFatoConfirmado(string $idDaOrdem): void
    {
        $c = self::getContainer();
        $agora = $this->relogio->now();
        $aplicador = new AplicadorDoFatoDeOrdem($c->get(MedOrdemRepository::class), $c->get(MedContaRepository::class), $this->confirmador());
        $aplicador->aplicar(new FatoDoMed('m', 1, 'ordem.confirmada', $agora, ['ordem' => $idDaOrdem, 'tipo' => 'patrocinio.publicar', 'conta' => null, 'motivo' => null]), \DateTimeImmutable::createFromInterface($agora));
        $this->em->flush();
    }

    private function esperaRecusa(string $codigo, callable $acao): void
    {
        try {
            $acao();
        } catch (MudancaDoPatrocinioRecusada $recusa) {
            self::assertSame($codigo, $recusa->codigo);

            return;
        }
        self::fail('esperava a recusa ' . $codigo);
    }

    private function http(): MockHttpClient
    {
        return new MockHttpClient(function (string $metodo, string $url, array $opcoes): MockResponse {
            $this->chamadas[] = (string) $opcoes['body'];

            return $this->medFora ? new MockResponse('', ['http_code' => 500]) : new MockResponse('{"resultado":"executada"}');
        });
    }

    private function ordem(string $idDaOrdem): MedOrdem
    {
        $ordem = self::getContainer()->get(MedOrdemRepository::class)->porIdDaOrdem($idDaOrdem);
        self::assertNotNull($ordem);
        $this->em->refresh($ordem);

        return $ordem;
    }

    private function total(string $tabela): int
    {
        return (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM ' . $tabela);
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
