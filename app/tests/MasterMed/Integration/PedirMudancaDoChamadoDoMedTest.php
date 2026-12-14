<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Integration;

use App\Entity\Auth\User;
use App\MasterMed\DTO\OrdemPedidaOutput;
use App\MasterMed\DTO\PedidoDeMudancaDoChamadoInput;
use App\MasterMed\Entity\MedChamado;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Enum\AcaoSobreOChamado;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Enum\SituacaoDaConta;
use App\MasterMed\Enum\SituacaoDoChamado;
use App\MasterMed\Enum\TipoDoChamado;
use App\MasterMed\Enum\ViaDoResultado;
use App\MasterMed\Exception\MudancaDoChamadoRecusada;
use App\MasterMed\Repository\MedChamadoRepository;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Repository\MedIntegracaoRepository;
use App\MasterMed\Repository\MedOrdemRepository;
use App\MasterMed\Service\AssinaturaDoMed;
use App\MasterMed\Service\CofreDasOrdensDoMed;
use App\MasterMed\Service\ConexaoComOMed;
use App\MasterMed\Service\EnviadorDeOrdensAoMed;
use App\MasterMed\Service\LeitorDoOrcamentoDoChamado;
use App\MasterMed\Service\ListaFechadaDasOrdens;
use App\MasterMed\Service\RegistroDeSegurancaDoMed;
use App\MasterMed\UseCase\PedirMudancaDoChamadoUseCase;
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
 * P8a: orçar e concluir um chamado pela tela só PEDEM ao Med (spec master-med 4 regra 11 e 7.3). A ordem sai com o tipo
 * e os dados certos, liga ao chamado no mesmo flush, recusa não grava nada, o espelho nunca muda aqui e a ordem do
 * chamado não prende a conta (nem aparece como pedido da conta). O Med é um MockHttpClient; nada sai para a rede.
 */
#[CoversClass(PedirMudancaDoChamadoUseCase::class)]
#[CoversClass(LeitorDoOrcamentoDoChamado::class)]
final class PedirMudancaDoChamadoDoMedTest extends KernelTestCase
{
    use Factories;

    private const URL = 'https://med.teste.invalid';

    private EntityManagerInterface $em;
    private MockClock $relogio;
    private User $master;
    private LockFactory $travas;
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

    #[TestDox('orçar: ordem chamado.orcar com minutos e valor da hora, ligada ao chamado, enviada ao Med, espelho intacto, auditoria sem escritório')]
    public function testOrcarGravaOrdemCerta(): void
    {
        $chamado = $this->chamado();
        $antes = [$chamado->getSituacao(), $chamado->getMinutos(), $chamado->getAtualizadoEm()->format('c')];

        $saida = $this->pedir(AcaoSobreOChamado::Orcar, $chamado, horas: '4,5', valor: '180,00');

        $ordem = $this->ordem($saida->idDaOrdem);
        self::assertSame(['chamado.orcar', EstadoDaOrdem::Confirmada, $this->master->getId()], [$ordem->getTipo(), $ordem->getEstado(), $ordem->getPedidaPor()?->getId()]);
        self::assertSame(
            '{"contaNoMed":' . $chamado->getConta()->getIdNoMed() . ',"dados":{"chamado":' . $chamado->getIdNoMed() . ',"minutos":270,"valorDaHoraCentavos":18000}}',
            $this->cofre()->decifrar((string) $ordem->getDados()),
        );
        self::assertCount(1, $this->chamadas);
        self::assertStringContainsString('"tipo":"chamado.orcar"', $this->chamadas[0]['corpo']);
        $this->em->refresh($chamado);
        self::assertSame($ordem->getId(), $chamado->getUltimaOrdem()?->getId(), 'a ordem foi ligada ao chamado no mesmo flush');
        self::assertSame($antes, [$chamado->getSituacao(), $chamado->getMinutos(), $chamado->getAtualizadoEm()->format('c')], 'só o fato do Med muda o chamado');
        $auditoria = $this->auditoria($saida->idDaOrdem);
        self::assertSame('create', $auditoria[0]['action']);
        self::assertNull($auditoria[0]['tenant_id']);
    }

    #[TestDox('concluir confirmado: ordem chamado.concluir só com o chamado; sem a confirmação recusa e não grava nem chama o Med')]
    public function testConcluir(): void
    {
        $chamado = $this->chamado(TipoDoChamado::Duvida, SituacaoDoChamado::EmAnalise);

        $this->esperaRecusa(MudancaDoChamadoRecusada::CONCLUIR_SEM_CONFIRMACAO, fn () => $this->pedir(AcaoSobreOChamado::Concluir, $chamado, confirmada: false));
        self::assertSame([0, []], [$this->totalDeOrdens(), $this->chamadas]);

        $saida = $this->pedir(AcaoSobreOChamado::Concluir, $chamado);
        self::assertSame('{"contaNoMed":' . $chamado->getConta()->getIdNoMed() . ',"dados":{"chamado":' . $chamado->getIdNoMed() . '}}', $this->cofre()->decifrar((string) $this->ordem($saida->idDaOrdem)->getDados()));
        self::assertStringContainsString('"tipo":"chamado.concluir"', $this->chamadas[0]['corpo']);
    }

    /** @return iterable<string, array{AcaoSobreOChamado, TipoDoChamado, SituacaoDoChamado, bool}> */
    public static function regrasDaSituacao(): iterable
    {
        yield 'orçar ajuste aguardando' => [AcaoSobreOChamado::Orcar, TipoDoChamado::AjustePersonalizado, SituacaoDoChamado::AguardandoOrcamento, true];
        yield 'revisar orçamento enviado' => [AcaoSobreOChamado::Orcar, TipoDoChamado::AjustePersonalizado, SituacaoDoChamado::OrcamentoEnviado, true];
        yield 'orçar dúvida' => [AcaoSobreOChamado::Orcar, TipoDoChamado::Duvida, SituacaoDoChamado::EmAnalise, false];
        yield 'orçar problema' => [AcaoSobreOChamado::Orcar, TipoDoChamado::Problema, SituacaoDoChamado::EmAnalise, false];
        yield 'orçar concluído' => [AcaoSobreOChamado::Orcar, TipoDoChamado::AjustePersonalizado, SituacaoDoChamado::Concluido, false];
        yield 'concluir respondido' => [AcaoSobreOChamado::Concluir, TipoDoChamado::Duvida, SituacaoDoChamado::Respondido, true];
        yield 'concluir concluído' => [AcaoSobreOChamado::Concluir, TipoDoChamado::Duvida, SituacaoDoChamado::Concluido, false];
    }

    #[DataProvider('regrasDaSituacao')]
    #[TestDox('a ação só cabe no chamado certo; fora dele recusa situacao_nao_permite e não grava nem envia nada')]
    public function testRegraDaSituacao(AcaoSobreOChamado $acao, TipoDoChamado $tipo, SituacaoDoChamado $situacao, bool $cabe): void
    {
        $chamado = $this->chamado($tipo, $situacao);
        if ($cabe) {
            $this->pedir($acao, $chamado);
            self::assertSame(1, $this->totalDeOrdens());

            return;
        }
        $this->esperaRecusa(MudancaDoChamadoRecusada::SITUACAO_NAO_PERMITE, fn () => $this->pedir($acao, $chamado));
        self::assertSame([0, []], [$this->totalDeOrdens(), $this->chamadas]);
    }

    #[TestDox('chamado que não existe, ou de conta fora do ar (quarentena/eliminada): recusa chamado_desconhecido')]
    public function testChamadoDesconhecidoOuDeContaMorta(): void
    {
        $this->esperaRecusa(MudancaDoChamadoRecusada::CHAMADO_DESCONHECIDO, fn () => $this->pedirPorId(1_999_999_999));
        $morto = $this->chamado(situacaoDaConta: SituacaoDaConta::ExcluidaEmQuarentena);
        $this->esperaRecusa(MudancaDoChamadoRecusada::CHAMADO_DESCONHECIDO, fn () => $this->pedir(AcaoSobreOChamado::Orcar, $morto));
        self::assertSame(0, $this->totalDeOrdens());
    }

    #[TestDox('Med não conectado: recusa med_nao_conectado, sem ordem e sem chamada')]
    public function testMedNaoConectado(): void
    {
        $chamado = $this->chamado();

        $this->esperaRecusa(MudancaDoChamadoRecusada::MED_NAO_CONECTADO, fn () => $this->pedir(AcaoSobreOChamado::Orcar, $chamado, conexao: new ConexaoComOMed('', '', '')));

        self::assertSame([0, []], [$this->totalDeOrdens(), $this->chamadas]);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function orcamentosRuins(): iterable
    {
        yield 'sem horas' => ['', '180,00', MudancaDoChamadoRecusada::HORAS_INVALIDAS];
        yield 'horas zero' => ['0', '180,00', MudancaDoChamadoRecusada::HORAS_INVALIDAS];
        yield 'sem valor' => ['4', '', MudancaDoChamadoRecusada::VALOR_INVALIDO];
        yield 'valor 1.000' => ['4', '1.000', MudancaDoChamadoRecusada::VALOR_INVALIDO];
    }

    #[DataProvider('orcamentosRuins')]
    #[TestDox('orçamento com horas ou valor ruins: recusa e nada é gravado nem enviado')]
    public function testOrcamentoRuim(string $horas, string $valor, string $codigo): void
    {
        $chamado = $this->chamado();

        $this->esperaRecusa($codigo, fn () => $this->pedir(AcaoSobreOChamado::Orcar, $chamado, horas: $horas, valor: $valor));

        self::assertSame([0, []], [$this->totalDeOrdens(), $this->chamadas]);
        $this->em->refresh($chamado);
        self::assertNull($chamado->getUltimaOrdem());
    }

    #[TestDox('segundo pedido com o primeiro aberto, ou confirmado e ainda sem fato novo: recusa pedido_aberto; fato do Med mais novo ou prazo de 24 h solta')]
    public function testPedidoAbertoSeguraOChamado(): void
    {
        $this->medFora = true;
        $chamado = $this->chamado();
        $this->pedir(AcaoSobreOChamado::Orcar, $chamado);

        $this->esperaRecusa(MudancaDoChamadoRecusada::PEDIDO_ABERTO, fn () => $this->pedir(AcaoSobreOChamado::Orcar, $chamado));
        $this->esperaRecusa(MudancaDoChamadoRecusada::PEDIDO_ABERTO, fn () => $this->pedir(AcaoSobreOChamado::Concluir, $chamado));
        self::assertSame([1, 1], [$this->totalDeOrdens(), \count($this->chamadas)]);

        $this->relogio->sleep(25 * 3600);
        $this->pedir(AcaoSobreOChamado::Orcar, $chamado);
        self::assertSame(2, $this->totalDeOrdens(), 'o prazo da ordem vencido solta o chamado');

        $this->medFora = false;
        $outro = $this->chamado();
        $primeira = $this->ordem($this->pedir(AcaoSobreOChamado::Orcar, $outro)->idDaOrdem);
        self::assertSame(EstadoDaOrdem::Confirmada, $primeira->getEstado());
        $this->esperaRecusa(MudancaDoChamadoRecusada::PEDIDO_ABERTO, fn () => $this->pedir(AcaoSobreOChamado::Concluir, $outro));
        $this->em->getConnection()->executeStatement('UPDATE med_chamado SET instante_do_ultimo_fato = ? WHERE id = ?', [$this->relogio->now()->modify('+1 minute')->format('Y-m-d H:i:s'), $outro->getId()]);
        $this->em->refresh($outro);
        $this->pedir(AcaoSobreOChamado::Concluir, $outro);
        self::assertSame(4, $this->totalDeOrdens(), 'o Med já mandou fato novo do chamado: aceita o próximo pedido');
    }

    #[TestDox('ordem recusada pelo Med não segura o chamado')]
    public function testOrdemRecusadaNaoSegura(): void
    {
        $this->medFora = true;
        $chamado = $this->chamado();
        $primeira = $this->ordem($this->pedir(AcaoSobreOChamado::Orcar, $chamado)->idDaOrdem);
        $primeira->registrarResposta(false, new \DateTimeImmutable('2026-12-14 10:00:05'), 'nao_encontrado', ViaDoResultado::Resposta);
        $this->em->flush();

        $this->pedir(AcaoSobreOChamado::Orcar, $chamado);

        self::assertSame(2, $this->totalDeOrdens());
    }

    #[TestDox('trava do chamado tomada por outro clique: recusa pedido_aberto; solta no fim')]
    public function testTravaTomada(): void
    {
        $this->medFora = true;
        $chamado = $this->chamado();
        $outroClique = $this->travas->createLock(PedirMudancaDoChamadoUseCase::TRAVA . $chamado->getIdNoMed(), 30.0);
        self::assertTrue($outroClique->acquire(false));

        $this->esperaRecusa(MudancaDoChamadoRecusada::PEDIDO_ABERTO, fn () => $this->pedir(AcaoSobreOChamado::Orcar, $chamado));
        self::assertSame(0, $this->totalDeOrdens());

        $outroClique->release();
        $this->pedir(AcaoSobreOChamado::Orcar, $chamado);
        self::assertSame(1, $this->totalDeOrdens());
    }

    #[TestDox('o pedido do chamado não aparece como pedido da conta nem segura as ações da conta')]
    public function testOrdemDoChamadoNaoPrendeAConta(): void
    {
        $chamado = $this->chamado();
        $this->pedir(AcaoSobreOChamado::Orcar, $chamado);
        $conta = $chamado->getConta();

        $c = self::getContainer();
        $ultima = $c->get(MedOrdemRepository::class)->ultimaDeContaDaTela($conta);
        self::assertNull($ultima, 'a ordem chamado.orcar fica fora da lista de pedidos da conta');
    }

    private function pedir(AcaoSobreOChamado $acao, MedChamado $chamado, ?ConexaoComOMed $conexao = null, bool $confirmada = true, string $horas = '4', string $valor = '180,00'): OrdemPedidaOutput
    {
        return $this->pedirPorId($chamado->getIdNoMed(), $acao, $conexao, $confirmada, $horas, $valor);
    }

    private function pedirPorId(int $idNoMed, AcaoSobreOChamado $acao = AcaoSobreOChamado::Orcar, ?ConexaoComOMed $conexao = null, bool $confirmada = true, string $horas = '4', string $valor = '180,00'): OrdemPedidaOutput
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
        $sut = new PedirMudancaDoChamadoUseCase($conexao, $c->get(MedChamadoRepository::class), new LeitorDoOrcamentoDoChamado(), $pedirOrdem, $this->travas, $this->relogio);

        return $sut->executar(new PedidoDeMudancaDoChamadoInput($acao, $idNoMed, $this->master, $confirmada, $horas, $valor));
    }

    private function esperaRecusa(string $codigo, callable $acao): void
    {
        try {
            $acao();
        } catch (MudancaDoChamadoRecusada $recusa) {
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

    private function chamado(TipoDoChamado $tipo = TipoDoChamado::AjustePersonalizado, SituacaoDoChamado $situacao = SituacaoDoChamado::AguardandoOrcamento, SituacaoDaConta $situacaoDaConta = SituacaoDaConta::Ativa): MedChamado
    {
        $agora = new \DateTimeImmutable('2026-12-10 08:00:00');
        $conta = new MedConta(random_int(100_000, 2_000_000_000), new \DateTimeImmutable('2026-12-01'), $agora, $agora, $agora, nomeDoMedico: 'Dra. Espelho', situacao: $situacaoDaConta);
        $chamado = new MedChamado($conta, random_int(1, 2_000_000_000), $tipo, 'Trocar a foto', $agora, $situacao, $agora, $agora, $agora);
        $this->em->persist($conta);
        $this->em->persist($chamado);
        $this->em->flush();

        return $chamado;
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
