<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Integration;

use App\Entity\Auth\User;
use App\MasterMed\DTO\CadastroDeAvisoInput;
use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\DTO\Painel\LinhaDeAuditoriaDoPainel;
use App\MasterMed\Entity\MedAviso;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Exception\CadastroDeAvisoRecusado;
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
use App\MasterMed\Service\InstanteDoMed;
use App\MasterMed\Service\LeitorDosDadosDoAviso;
use App\MasterMed\Service\ListaFechadaDasOrdens;
use App\MasterMed\Service\RegistroDeSegurancaDoMed;
use App\MasterMed\UseCase\CadastrarAvisoUseCase;
use App\MasterMed\UseCase\MontarPainelDoMasterMedUseCase;
use App\MasterMed\UseCase\PedirOrdemAoMedUseCase;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use App\Tests\Factory\Auth\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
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
 * P9b: criar um aviso grava o aviso e a ordem `aviso.publicar` (sem conta) no mesmo flush; o aviso só vira "publicado" quando
 * o Med confirma a ordem dele, pelos dois caminhos (resposta na hora e fato `ordem.confirmada`). O Med é um
 * MockHttpClient; nada sai para a rede. Datas relativas ao relógio simulado.
 */
#[CoversClass(CadastrarAvisoUseCase::class)]
#[CoversClass(ConfirmadorDaOrdemDoMed::class)]
#[CoversClass(MedAviso::class)]
#[CoversClass(MedAvisoRepository::class)]
final class AvisoDoMedTest extends KernelTestCase
{
    use Factories;

    private const URL = 'https://med.teste.invalid';

    private EntityManagerInterface $em;
    private MockClock $relogio;
    private User $master;
    private LockFactory $travas;

    /** A resposta do Med: `executada`, `recusada` ou `fora` (500). */
    private string $med = 'executada';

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

    #[TestDox('criar: grava o aviso e a ordem aviso.publicar sem conta, ligados, com os dados completos (fim do dia em UTC) e auditoria sem escritório')]
    public function testCriarGravaOAvisoEAOrdem(): void
    {
        $aviso = $this->criar(titulo: 'Manutenção', texto: "Hoje à noite.\nObrigado.", expira: '2026-12-20');

        $ordem = $aviso->getUltimaOrdem();
        self::assertNotNull($aviso->getId());
        self::assertNotNull($ordem);
        $expiraEmUtc = (new \DateTimeImmutable('2026-12-20 23:59:59'))->setTimezone(new \DateTimeZone('UTC'))->format(InstanteDoMed::FORMATO_DO_INSTANTE);
        self::assertSame(['aviso.publicar', null, 'Dra. Master Teste'], [$ordem->getTipo(), $ordem->getConta(), $ordem->getPedidaPorNome()]);
        self::assertSame(
            '{"contaNoMed":null,"dados":{"titulo":"Manutenção","texto":"Hoje à noite.\nObrigado.","expiraEm":"' . $expiraEmUtc . '"}}',
            str_replace("\n", '\n', $this->cofre()->decifrar((string) $ordem->getDados())),
        );
        self::assertSame([1, 1], [$this->total('med_aviso'), $this->total('med_ordem')]);
        $auditoria = self::getContainer()->get(Connection::class)->fetchAllAssociative('SELECT action, tenant_id FROM audit_log WHERE entity_class = ? ORDER BY id', [MedAviso::class]);
        self::assertNotSame([], $auditoria, 'o aviso foi auditado');
        self::assertSame('create', $auditoria[0]['action']);
        self::assertNull($auditoria[0]['tenant_id']);
    }

    #[TestDox('sem "Some em": o aviso vai sem prazo (expiraEm nulo na ordem)')]
    public function testSemPrazo(): void
    {
        $aviso = $this->criar();

        self::assertNull($aviso->getExpiraEm());
        self::assertStringContainsString('"expiraEm":null', $this->cofre()->decifrar((string) $aviso->getUltimaOrdem()?->getDados()));
    }

    #[TestDox('confirmado na hora: o aviso fica publicado no instante da resposta')]
    public function testConfirmadoNaHora(): void
    {
        $aviso = $this->criar();

        $this->em->refresh($aviso);
        self::assertSame(EstadoDaOrdem::Confirmada, $aviso->getUltimaOrdem()?->getEstado());
        self::assertSame('2026-12-14 10:00:00', $aviso->getPublicadoEm()?->format('Y-m-d H:i:s'));
    }

    #[TestDox('Med fora do ar: o aviso fica não publicado e o fato ordem.confirmada o publica')]
    public function testConfirmadoPeloFato(): void
    {
        $this->med = 'fora';
        $aviso = $this->criar();
        $this->em->refresh($aviso);
        self::assertFalse($aviso->foiPublicado());

        $this->relogio->sleep(60);
        $this->aplicarFato($aviso, 'ordem.confirmada');

        $this->em->refresh($aviso);
        self::assertSame('2026-12-14 10:01:00', $aviso->getPublicadoEm()?->format('Y-m-d H:i:s'));
    }

    #[TestDox('a resposta de OUTRA ordem não publica o aviso: só a ordem dele vale')]
    public function testRespostaDeOutraOrdemNaoMuda(): void
    {
        $this->med = 'fora';
        $primeiro = $this->criar(titulo: 'Primeiro');
        $segundo = $this->criar(titulo: 'Segundo');

        $this->aplicarFato($primeiro, 'ordem.confirmada');

        $this->em->refresh($primeiro);
        $this->em->refresh($segundo);
        self::assertSame([true, false], [$primeiro->foiPublicado(), $segundo->foiPublicado()]);
    }

    #[TestDox('recusado pelo Med: a ordem fica recusada com o motivo e o aviso não é publicado; o fato ordem.recusada também não publica')]
    public function testRecusado(): void
    {
        $this->med = 'recusada';
        $aviso = $this->criar();

        $this->em->refresh($aviso);
        self::assertSame([EstadoDaOrdem::Recusada, 'nao_suportada', false], [$aviso->getUltimaOrdem()?->getEstado(), $aviso->getUltimaOrdem()?->getMotivoDaRecusa(), $aviso->foiPublicado()]);

        $this->med = 'fora';
        $outro = $this->criar(titulo: 'Outro');
        $this->aplicarFato($outro, 'ordem.recusada');
        $this->em->refresh($outro);
        self::assertSame([EstadoDaOrdem::Recusada, false], [$outro->getUltimaOrdem()?->getEstado(), $outro->foiPublicado()]);
    }

    #[TestDox('ordem expirada sem resposta: o aviso não é publicado; se o Med confirmar depois (o Med é o dono da verdade), publica')]
    public function testExpirada(): void
    {
        $this->med = 'fora';
        $aviso = $this->criar();
        $ordem = $aviso->getUltimaOrdem();
        self::assertNotNull($ordem);
        $ordem->expirar();
        $this->em->flush();
        $this->em->refresh($aviso);
        self::assertSame([EstadoDaOrdem::Expirada, false], [$aviso->getUltimaOrdem()?->getEstado(), $aviso->foiPublicado()]);

        $this->relogio->sleep(26 * 3600);
        $this->aplicarFato($aviso, 'ordem.confirmada');

        $this->em->refresh($aviso);
        self::assertTrue($aviso->foiPublicado());
    }

    /** @return iterable<string, array{string, string, string, string}> título, texto, "Some em", código */
    public static function recusas(): iterable
    {
        yield 'título vazio' => ['', 'x', '', CadastroDeAvisoRecusado::TITULO_INVALIDO];
        yield 'título de 81' => [str_repeat('a', 81), 'x', '', CadastroDeAvisoRecusado::TITULO_INVALIDO];
        yield 'texto vazio' => ['t', '  ', '', CadastroDeAvisoRecusado::TEXTO_INVALIDO];
        yield 'texto de 501' => ['t', str_repeat('a', 501), '', CadastroDeAvisoRecusado::TEXTO_INVALIDO];
        yield 'some em hoje' => ['t', 'x', '2026-12-14', CadastroDeAvisoRecusado::EXPIRA_ATE_HOJE];
        yield 'some em ontem' => ['t', 'x', '2026-12-13', CadastroDeAvisoRecusado::EXPIRA_ATE_HOJE];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('recusas')]
    #[TestDox('campo fora do que se aceita: recusa com o código e nada é gravado nem enviado')]
    public function testValidacaoNaoGravaNada(string $titulo, string $texto, string $expira, string $codigo): void
    {
        $this->esperaRecusa($codigo, fn () => $this->criar($titulo, $texto, $expira));

        self::assertSame([0, 0, []], [$this->total('med_aviso'), $this->total('med_ordem'), $this->chamadas]);
    }

    #[TestDox('Med não conectado: recusa med_nao_conectado e nada é gravado')]
    public function testSemMed(): void
    {
        $this->esperaRecusa(CadastroDeAvisoRecusado::MED_NAO_CONECTADO, fn () => $this->criar(conexao: new ConexaoComOMed('', '', '')));

        self::assertSame([0, 0, []], [$this->total('med_aviso'), $this->total('med_ordem'), $this->chamadas]);
    }

    #[TestDox('duplo clique ou recarregar: o mesmo título e texto nos últimos 5 minutos é recusado; passados 5 minutos, ou com outro texto, cria')]
    public function testDuplicado(): void
    {
        $this->criar(titulo: 'Manutenção', texto: 'Hoje.');

        $this->esperaRecusa(CadastroDeAvisoRecusado::REPETIDO, fn () => $this->criar(titulo: 'Manutenção', texto: 'Hoje.'));
        $this->relogio->sleep(4 * 60 + 59);
        $this->esperaRecusa(CadastroDeAvisoRecusado::REPETIDO, fn () => $this->criar(titulo: ' Manutenção ', texto: 'Hoje.'));
        self::assertSame([1, 1], [$this->total('med_aviso'), $this->total('med_ordem')]);

        $this->criar(titulo: 'Manutenção', texto: 'Hoje, outro texto.');
        $this->relogio->sleep(2);
        $this->criar(titulo: 'Manutenção', texto: 'Hoje.');
        self::assertSame([3, 3], [$this->total('med_aviso'), $this->total('med_ordem')]);
    }

    #[TestDox('aviso igual ao que ainda espera o Med é recusado mesmo depois de 5 minutos; expirado o pedido, pode de novo')]
    public function testDuplicadoEnquantoOMedNaoResponde(): void
    {
        $this->med = 'fora';
        $aviso = $this->criar(titulo: 'Manutenção', texto: 'Hoje.');
        $this->relogio->sleep(3600);

        $this->esperaRecusa(CadastroDeAvisoRecusado::REPETIDO, fn () => $this->criar(titulo: 'Manutenção', texto: 'Hoje.'));
        self::assertSame(1, $this->total('med_aviso'));

        $aviso->getUltimaOrdem()?->expirar();
        $this->em->flush();
        $this->criar(titulo: 'Manutenção', texto: 'Hoje.');
        self::assertSame(2, $this->total('med_aviso'));
    }

    #[TestDox('aviso que o Med recusou não segura o igual: o Master pede o mesmo de novo na hora')]
    public function testRecusadoPeloMedPodeSerPedidoDeNovo(): void
    {
        $this->med = 'recusada';
        $recusado = $this->criar(titulo: 'Manutenção', texto: 'Hoje.');
        $this->em->refresh($recusado);
        self::assertSame(EstadoDaOrdem::Recusada, $recusado->getUltimaOrdem()?->getEstado());

        $this->med = 'fora';
        $this->criar(titulo: 'Manutenção', texto: 'Hoje.');

        self::assertSame([2, 2], [$this->total('med_aviso'), $this->total('med_ordem')]);
    }

    #[TestDox('a trava tomada por outro clique ao mesmo tempo recusa como repetido, sem gravar')]
    public function testTravaTomada(): void
    {
        $outroClique = $this->travas->createLock(CadastrarAvisoUseCase::TRAVA . substr(hash('sha256', "Manutenção\0Hoje."), 0, 32), 30.0);
        self::assertTrue($outroClique->acquire(false));

        $this->esperaRecusa(CadastroDeAvisoRecusado::REPETIDO, fn () => $this->criar(titulo: 'Manutenção', texto: 'Hoje.'));

        self::assertSame(0, $this->total('med_aviso'));
        $outroClique->release();
        $this->criar(titulo: 'Manutenção', texto: 'Hoje.');
        self::assertSame(1, $this->total('med_aviso'));
    }

    #[TestDox('trilha: "Aviso criado" com o responsável, "Todas as contas" e o título; depois a confirmação; o texto nunca aparece')]
    public function testTrilha(): void
    {
        $this->criar(titulo: 'Manutenção', texto: 'Texto secreto do aviso.');
        $this->em->clear();

        $linhas = self::getContainer()->get(MontarPainelDoMasterMedUseCase::class)->executar(new \DateTimeImmutable('2026-12-14 12:00:00'))->auditoria;

        $linhas = array_values(array_filter($linhas, static fn (LinhaDeAuditoriaDoPainel $l): bool => $l->conta === 'Todas as contas'));
        $porAcao = array_map(static fn (LinhaDeAuditoriaDoPainel $l): array => [$l->acao, $l->responsavel, $l->detalhe], $linhas);
        sort($porAcao);
        self::assertSame(
            [['Aviso criado', 'Dra. Master Teste', 'Manutenção'], ['Aviso publicado, confirmado pelo Med', 'Med BlueJus', 'Manutenção']],
            $porAcao,
        );
        foreach ($linhas as $linha) {
            self::assertStringNotContainsString('secreto', $linha->busca);
        }
    }

    private function criar(string $titulo = 'Manutenção', string $texto = 'Hoje à noite.', string $expira = '', ?ConexaoComOMed $conexao = null): MedAviso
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
        $sut = new CadastrarAvisoUseCase($conexao, new LeitorDosDadosDoAviso(), $c->get(MedAvisoRepository::class), $pedirOrdem, $this->travas, $this->relogio);

        return $sut->executar(new CadastroDeAvisoInput($titulo, $texto, $expira, $this->master));
    }

    private function confirmador(): ConfirmadorDaOrdemDoMed
    {
        $c = self::getContainer();

        return new ConfirmadorDaOrdemDoMed($c->get(MedPatrocinioRepository::class), $c->get(MedRecompensaConcedidaRepository::class), $c->get(MedAvisoRepository::class));
    }

    private function aplicarFato(MedAviso $aviso, string $tipo): void
    {
        $c = self::getContainer();
        $agora = $this->relogio->now();
        $ordem = $aviso->getUltimaOrdem();
        self::assertNotNull($ordem);
        $aplicador = new AplicadorDoFatoDeOrdem($c->get(MedOrdemRepository::class), $c->get(MedContaRepository::class), $this->confirmador());
        $dados = ['ordem' => $ordem->getIdDaOrdem(), 'tipo' => 'aviso.publicar', 'conta' => null, 'motivo' => $tipo === 'ordem.recusada' ? 'nao_suportada' : null];
        $aplicador->aplicar(new FatoDoMed('m', 1, $tipo, $agora, $dados), \DateTimeImmutable::createFromInterface($agora));
        $this->em->flush();
    }

    private function esperaRecusa(string $codigo, callable $acao): void
    {
        try {
            $acao();
        } catch (CadastroDeAvisoRecusado $recusa) {
            self::assertSame($codigo, $recusa->codigo);

            return;
        }
        self::fail('esperava a recusa ' . $codigo);
    }

    private function http(): MockHttpClient
    {
        return new MockHttpClient(function (string $metodo, string $url, array $opcoes): MockResponse {
            $this->chamadas[] = (string) $opcoes['body'];

            return match ($this->med) {
                'fora' => new MockResponse('', ['http_code' => 500]),
                'recusada' => new MockResponse('{"resultado":"recusada","motivo":"nao_suportada"}'),
                default => new MockResponse('{"resultado":"executada"}'),
            };
        });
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
