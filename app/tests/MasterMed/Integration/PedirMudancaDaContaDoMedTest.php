<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Integration;

use App\Entity\Auth\User;
use App\MasterMed\DTO\PedidoDeMudancaDaContaInput;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Enum\AcaoSobreAConta;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Enum\SituacaoDaConta;
use App\MasterMed\Exception\MudancaDaContaRecusada;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Repository\MedIntegracaoRepository;
use App\MasterMed\Repository\MedOrdemRepository;
use App\MasterMed\Service\AssinaturaDoMed;
use App\MasterMed\Service\CofreDasOrdensDoMed;
use App\MasterMed\Service\ConexaoComOMed;
use App\MasterMed\Service\EnviadorDeOrdensAoMed;
use App\MasterMed\Service\ListaFechadaDasOrdens;
use App\MasterMed\Service\RegistroDeSegurancaDoMed;
use App\MasterMed\UseCase\PedirMudancaDaContaDoMedUseCase;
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
 * P5b: suspender, reativar e excluir pela tela só PEDEM ao Med (spec master-med 2 D4 e D6; 4 regra 2; 7.3). Cada regra
 * liga e desliga; a ordem sai com o tipo e o motivo certos; recusa não grava nada; o espelho nunca muda aqui. O Med é
 * um MockHttpClient que guarda as chamadas; nada sai para a rede.
 */
#[CoversClass(PedirMudancaDaContaDoMedUseCase::class)]
#[CoversClass(AcaoSobreAConta::class)]
final class PedirMudancaDaContaDoMedTest extends KernelTestCase
{
    use Factories;

    private const URL = 'https://med.teste.invalid';

    private EntityManagerInterface $em;
    private MockClock $relogio;
    private User $master;
    private LockFactory $travas;

    /** Med fora do ar (500): a ordem fica pendente, aberta. Sem isso o Med falso executa na hora (ordem confirmada). */
    private bool $medFora = false;

    /** @var list<array{metodo: string, corpo: string}> */
    private array $chamadas = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->relogio = new MockClock(new \DateTimeImmutable('2026-12-14 10:00:00'));
        $this->master = UserFactory::createOne(['fullName' => 'Dra. Master Teste'])->_real();
        $this->travas = new LockFactory(new InMemoryStore());
    }

    #[TestDox('suspender: ordem conta.suspender com o motivo decisao_do_master, enviada ao Med (que executa), espelho intacto e auditoria sem escritório')]
    public function testSuspenderGravaOrdemCerta(): void
    {
        $conta = $this->conta(SituacaoDaConta::Ativa);
        $antes = [$conta->getSituacao(), $conta->getAtualizadoEm()->format('c')];

        $saida = $this->pedir(AcaoSobreAConta::Suspender, $conta);

        $ordem = $this->ordem($saida->idDaOrdem);
        self::assertSame(['conta.suspender', EstadoDaOrdem::Confirmada, $this->master->getId()], [$ordem->getTipo(), $ordem->getEstado(), $ordem->getPedidaPor()?->getId()]);
        self::assertSame(
            '{"contaNoMed":' . $conta->getIdNoMed() . ',"dados":{"motivo":"decisao_do_master"}}',
            $this->cofre()->decifrar((string) $ordem->getDados()),
        );
        self::assertCount(1, $this->chamadas);
        self::assertStringContainsString('"tipo":"conta.suspender","conta":' . $conta->getIdNoMed() . ',"dados":{"motivo":"decisao_do_master"}', $this->chamadas[0]['corpo']);
        $this->em->refresh($conta);
        self::assertSame($antes, [$conta->getSituacao(), $conta->getAtualizadoEm()->format('c')], 'só a confirmação do Med muda a conta');
        $auditoria = $this->auditoria($saida->idDaOrdem);
        self::assertSame('create', $auditoria[0]['action']);
        self::assertNull($auditoria[0]['tenant_id']);
    }

    #[TestDox('reativar (da suspensa) e excluir (de qualquer viva) saem com dados vazios {}')]
    public function testReativarEExcluir(): void
    {
        $suspensa = $this->conta(SituacaoDaConta::Suspensa);
        $emTeste = $this->conta(SituacaoDaConta::EmTeste);

        $this->pedir(AcaoSobreAConta::Reativar, $suspensa);
        $this->pedir(AcaoSobreAConta::Excluir, $emTeste);

        self::assertCount(2, $this->chamadas);
        self::assertStringContainsString('"tipo":"conta.reativar","conta":' . $suspensa->getIdNoMed() . ',"dados":{},', $this->chamadas[0]['corpo']);
        self::assertStringContainsString('"tipo":"conta.excluir","conta":' . $emTeste->getIdNoMed() . ',"dados":{},', $this->chamadas[1]['corpo']);
    }

    /** @return iterable<string, array{AcaoSobreAConta, SituacaoDaConta, bool}> */
    public static function regrasDaSituacao(): iterable
    {
        yield 'suspender ativa' => [AcaoSobreAConta::Suspender, SituacaoDaConta::Ativa, true];
        yield 'suspender em teste' => [AcaoSobreAConta::Suspender, SituacaoDaConta::EmTeste, true];
        yield 'suspender suspensa' => [AcaoSobreAConta::Suspender, SituacaoDaConta::Suspensa, false];
        yield 'suspender em quarentena' => [AcaoSobreAConta::Suspender, SituacaoDaConta::ExcluidaEmQuarentena, false];
        yield 'reativar suspensa' => [AcaoSobreAConta::Reativar, SituacaoDaConta::Suspensa, true];
        yield 'reativar ativa' => [AcaoSobreAConta::Reativar, SituacaoDaConta::Ativa, false];
        yield 'reativar em teste' => [AcaoSobreAConta::Reativar, SituacaoDaConta::EmTeste, false];
        yield 'excluir ativa' => [AcaoSobreAConta::Excluir, SituacaoDaConta::Ativa, true];
        yield 'excluir suspensa' => [AcaoSobreAConta::Excluir, SituacaoDaConta::Suspensa, true];
        yield 'excluir em quarentena' => [AcaoSobreAConta::Excluir, SituacaoDaConta::ExcluidaEmQuarentena, false];
        yield 'excluir eliminada' => [AcaoSobreAConta::Excluir, SituacaoDaConta::Eliminada, false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('regrasDaSituacao')]
    #[TestDox('a ação só cabe na situação certa; fora dela recusa e não grava nem envia nada')]
    public function testRegraDaSituacao(AcaoSobreAConta $acao, SituacaoDaConta $situacao, bool $cabe): void
    {
        $conta = $this->conta($situacao);
        $antes = $this->totalDeOrdens();

        if ($cabe) {
            $this->pedir($acao, $conta);
            self::assertSame($antes + 1, $this->totalDeOrdens());

            return;
        }
        $this->esperaRecusa(MudancaDaContaRecusada::SITUACAO_NAO_PERMITE, fn () => $this->pedir($acao, $conta));
        self::assertSame($antes, $this->totalDeOrdens());
        self::assertSame([], $this->chamadas);
    }

    #[TestDox('conta fora do espelho: recusa conta_desconhecida, sem ordem')]
    public function testContaDesconhecida(): void
    {
        $antes = $this->totalDeOrdens();

        $this->esperaRecusa(MudancaDaContaRecusada::CONTA_DESCONHECIDA, fn () => $this->pediIdSolto(1_999_999_999));

        self::assertSame($antes, $this->totalDeOrdens());
    }

    #[TestDox('Med não conectado: recusa med_nao_conectado, nenhuma ordem gravada e nenhuma chamada')]
    public function testMedNaoConectado(): void
    {
        $conta = $this->conta(SituacaoDaConta::Ativa);
        $antes = $this->totalDeOrdens();

        $this->esperaRecusa(MudancaDaContaRecusada::MED_NAO_CONECTADO, fn () => $this->pedir(AcaoSobreAConta::Suspender, $conta, new ConexaoComOMed('', '', '')));

        self::assertSame($antes, $this->totalDeOrdens());
        self::assertSame([], $this->chamadas);
    }

    #[TestDox('segunda chamada com ordem aberta: recusa pedido_aberto e não grava outra ordem')]
    public function testSegundaChamadaComOrdemAberta(): void
    {
        $this->medFora = true;
        $conta = $this->conta(SituacaoDaConta::Ativa);
        $this->pedir(AcaoSobreAConta::Suspender, $conta);
        $depoisDoPrimeiro = $this->totalDeOrdens();

        $this->esperaRecusa(MudancaDaContaRecusada::PEDIDO_ABERTO, fn () => $this->pedir(AcaoSobreAConta::Excluir, $conta));

        self::assertSame($depoisDoPrimeiro, $this->totalDeOrdens());
        self::assertCount(1, $this->chamadas, 'a segunda não chegou a enviar');
    }

    #[TestDox('trava da conta tomada por outro clique ao mesmo tempo: recusa pedido_aberto e não grava ordem')]
    public function testTravaDaContaTomada(): void
    {
        $this->medFora = true;
        $conta = $this->conta(SituacaoDaConta::Ativa);
        $outroClique = $this->travas->createLock(PedirMudancaDaContaDoMedUseCase::TRAVA . $conta->getIdNoMed(), 30.0);
        self::assertTrue($outroClique->acquire(false));
        $antes = $this->totalDeOrdens();

        $this->esperaRecusa(MudancaDaContaRecusada::PEDIDO_ABERTO, fn () => $this->pedir(AcaoSobreAConta::Suspender, $conta));
        self::assertSame($antes, $this->totalDeOrdens());

        $outroClique->release();
        $this->pedir(AcaoSobreAConta::Suspender, $conta);
        self::assertSame($antes + 1, $this->totalDeOrdens(), 'a trava é solta no fim: o clique seguinte passa');
    }

    #[TestDox('ordem recusada ou com o prazo vencido não bloqueia um pedido novo')]
    public function testOrdemEncerradaNaoBloqueia(): void
    {
        $this->medFora = true;
        $conta = $this->conta(SituacaoDaConta::Ativa);
        $primeira = $this->ordem($this->pedir(AcaoSobreAConta::Suspender, $conta)->idDaOrdem);
        $primeira->registrarResposta(false, new \DateTimeImmutable('2026-12-14 10:00:05'), 'em_quarentena', \App\MasterMed\Enum\ViaDoResultado::Resposta);
        $this->em->flush();

        $this->pedir(AcaoSobreAConta::Suspender, $conta);
        self::assertSame(2, $this->totalDeOrdens(), 'recusada libera');

        $this->relogio->sleep(25 * 3600);
        $this->pedir(AcaoSobreAConta::Excluir, $conta);
        self::assertSame(3, $this->totalDeOrdens(), 'a pendente de mais de 24 h (prazo vencido) não segura o clique');
    }

    #[TestDox('ordem confirmada segura a conta até a mudança chegar ao espelho; a situação nova da conta ou o prazo de 24 h solta')]
    public function testConfirmadaSeguraAteOEspelhoMudar(): void
    {
        $conta = $this->conta(SituacaoDaConta::Ativa);
        $primeira = $this->ordem($this->pedir(AcaoSobreAConta::Suspender, $conta)->idDaOrdem);
        self::assertSame(EstadoDaOrdem::Confirmada, $primeira->getEstado());

        $this->esperaRecusa(MudancaDaContaRecusada::PEDIDO_ABERTO, fn () => $this->pedir(AcaoSobreAConta::Suspender, $conta));
        $this->esperaRecusa(MudancaDaContaRecusada::PEDIDO_ABERTO, fn () => $this->pedir(AcaoSobreAConta::Excluir, $conta));
        self::assertSame(1, $this->totalDeOrdens());

        $this->relogio->sleep(25 * 3600);
        $this->pedir(AcaoSobreAConta::Suspender, $conta);
        self::assertSame(2, $this->totalDeOrdens(), 'o fato nunca veio: o prazo da ordem solta a conta');

        $suspensa = $this->conta(SituacaoDaConta::Suspensa);
        $this->pedir(AcaoSobreAConta::Reativar, $suspensa);
        $this->em->getConnection()->executeStatement("UPDATE med_conta SET situacao = 'ativa' WHERE id = ?", [$suspensa->getId()]);
        $this->em->refresh($suspensa);
        $this->pedir(AcaoSobreAConta::Suspender, $suspensa);
        self::assertSame(4, $this->totalDeOrdens(), 'o espelho mudou: a conta aceita o próximo pedido na hora');
    }

    #[TestDox('excluir sem a confirmação da janela: recusa, não grava e não chama o Med')]
    public function testExcluirSemConfirmacao(): void
    {
        $conta = $this->conta(SituacaoDaConta::Ativa);

        $this->esperaRecusa(MudancaDaContaRecusada::EXCLUIR_SEM_CONFIRMACAO, fn () => $this->pediIdSolto($conta->getIdNoMed(), AcaoSobreAConta::Excluir, confirmada: false));

        self::assertSame(0, $this->totalDeOrdens());
        self::assertSame([], $this->chamadas);
    }

    #[TestDox('suspender sem a confirmação da janela: recusa com motivo próprio, não grava e não chama o Med; com a confirmação, pede')]
    public function testSuspenderSemConfirmacao(): void
    {
        $conta = $this->conta(SituacaoDaConta::Ativa);

        $this->esperaRecusa(MudancaDaContaRecusada::SUSPENDER_SEM_CONFIRMACAO, fn () => $this->pediIdSolto($conta->getIdNoMed(), AcaoSobreAConta::Suspender, confirmada: false));

        self::assertSame(0, $this->totalDeOrdens());
        self::assertSame([], $this->chamadas);
        $this->pediIdSolto($conta->getIdNoMed(), AcaoSobreAConta::Suspender, confirmada: true);
        self::assertSame(1, $this->totalDeOrdens());
    }

    #[TestDox('reativar segue com um clique: não exige a confirmação da janela')]
    public function testReativarSemConfirmacaoSegue(): void
    {
        $conta = $this->conta(SituacaoDaConta::Suspensa);

        $this->pediIdSolto($conta->getIdNoMed(), AcaoSobreAConta::Reativar, confirmada: false);

        self::assertSame(1, $this->totalDeOrdens());
    }

    #[TestDox('número maior do que a coluna guarda é conta desconhecida, não erro do banco')]
    public function testIdAcimaDoInteiro(): void
    {
        $this->esperaRecusa(MudancaDaContaRecusada::CONTA_DESCONHECIDA, fn () => $this->pediIdSolto(9_999_999_999));
    }

    private function pedir(AcaoSobreAConta $acao, MedConta $conta, ?ConexaoComOMed $conexao = null): \App\MasterMed\DTO\OrdemPedidaOutput
    {
        return $this->pediIdSolto($conta->getIdNoMed(), $acao, $conexao);
    }

    private function pediIdSolto(int $idNoMed, AcaoSobreAConta $acao = AcaoSobreAConta::Suspender, ?ConexaoComOMed $conexao = null, bool $confirmada = true): \App\MasterMed\DTO\OrdemPedidaOutput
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
        $sut = new PedirMudancaDaContaDoMedUseCase($conexao, $c->get(MedContaRepository::class), $c->get(MedOrdemRepository::class), $pedirOrdem, $this->travas, $this->relogio);

        return $sut->executar(new PedidoDeMudancaDaContaInput($acao, $idNoMed, $this->master, $confirmada));
    }

    private function esperaRecusa(string $codigo, callable $acao): void
    {
        try {
            $acao();
        } catch (MudancaDaContaRecusada $recusa) {
            self::assertSame($codigo, $recusa->codigo);

            return;
        }
        self::fail('esperava a recusa ' . $codigo);
    }

    private function http(): MockHttpClient
    {
        return new MockHttpClient(function (string $metodo, string $url, array $opcoes): MockResponse {
            $this->chamadas[] = ['metodo' => $metodo, 'corpo' => (string) $opcoes['body']];

            return $this->medFora ? new MockResponse('', ['http_code' => 500]) : new MockResponse('{"resultado":"executada"}');
        });
    }

    private function conta(SituacaoDaConta $situacao): MedConta
    {
        $agora = new \DateTimeImmutable('2026-12-10 08:00:00');
        $conta = new MedConta(random_int(100_000, 2_000_000_000), new \DateTimeImmutable('2026-12-01'), $agora, $agora, $agora, nomeDoMedico: 'Dra. Espelho', situacao: $situacao);
        $this->em->persist($conta);
        $this->em->flush();

        return $conta;
    }

    private function ordem(string $idDaOrdem): MedOrdem
    {
        $ordem = self::getContainer()->get(MedOrdemRepository::class)->porIdDaOrdem($idDaOrdem);
        self::assertNotNull($ordem);
        $this->em->refresh($ordem);

        return $ordem;
    }

    /** @return list<array<string, mixed>> */
    private function auditoria(string $idDaOrdem): array
    {
        return self::getContainer()->get(Connection::class)->fetchAllAssociative(
            'SELECT action, tenant_id FROM audit_log WHERE entity_class = ? AND CAST(changes AS TEXT) LIKE ? ORDER BY id',
            [MedOrdem::class, '%' . $idDaOrdem . '%'],
        );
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
