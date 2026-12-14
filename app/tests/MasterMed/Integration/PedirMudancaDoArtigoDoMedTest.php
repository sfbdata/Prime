<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Integration;

use App\Entity\Auth\User;
use App\MasterMed\DTO\OrdemPedidaOutput;
use App\MasterMed\DTO\PedidoDeMudancaDoArtigoInput;
use App\MasterMed\Entity\MedArtigo;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Enum\AcaoSobreOArtigo;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Enum\SituacaoDaConta;
use App\MasterMed\Enum\SituacaoDoArtigo;
use App\MasterMed\Enum\ViaDoResultado;
use App\MasterMed\Exception\MudancaDoArtigoRecusada;
use App\MasterMed\Repository\MedArtigoRepository;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Repository\MedIntegracaoRepository;
use App\MasterMed\Repository\MedOrdemRepository;
use App\MasterMed\Service\AssinaturaDoMed;
use App\MasterMed\Service\CofreDasOrdensDoMed;
use App\MasterMed\Service\ConexaoComOMed;
use App\MasterMed\Service\EnviadorDeOrdensAoMed;
use App\MasterMed\Service\ListaFechadaDasOrdens;
use App\MasterMed\Service\RegistroDeSegurancaDoMed;
use App\MasterMed\UseCase\PedirMudancaDoArtigoUseCase;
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
 * P9a: liberar e bloquear um artigo pela tela só PEDEM ao Med (spec master-med 4 regra 15 e 7.3). A ordem sai com o tipo e
 * os dados certos, liga ao artigo no mesmo flush, recusa não grava nada, o espelho nunca muda aqui e a ordem do artigo não
 * prende a conta (nem aparece como pedido da conta). O Med é um MockHttpClient; nada sai para a rede.
 */
#[CoversClass(PedirMudancaDoArtigoUseCase::class)]
final class PedirMudancaDoArtigoDoMedTest extends KernelTestCase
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

    #[TestDox('bloquear: ordem artigo.bloquear com artigo e motivo, ligada ao artigo, enviada ao Med, espelho intacto, auditoria sem escritório e sem o título')]
    public function testBloquearGravaOrdemCerta(): void
    {
        $artigo = $this->artigo();
        $antes = [$artigo->getSituacao(), $artigo->getMotivo(), $artigo->getAtualizadoEm()->format('c')];

        $saida = $this->pedir(AcaoSobreOArtigo::Bloquear, $artigo, 'sensacionalismo');

        $ordem = $this->ordem($saida->idDaOrdem);
        self::assertSame(['artigo.bloquear', EstadoDaOrdem::Confirmada, $this->master->getId()], [$ordem->getTipo(), $ordem->getEstado(), $ordem->getPedidaPor()?->getId()]);
        self::assertSame(
            '{"contaNoMed":' . $artigo->getConta()->getIdNoMed() . ',"dados":{"artigo":' . $artigo->getIdNoMed() . ',"motivo":"sensacionalismo"}}',
            $this->cofre()->decifrar((string) $ordem->getDados()),
        );
        self::assertCount(1, $this->chamadas);
        self::assertStringContainsString('"tipo":"artigo.bloquear"', $this->chamadas[0]['corpo']);
        self::assertStringNotContainsString('Segredo do título', $this->chamadas[0]['corpo'], 'o título não vai na ordem');
        $this->em->refresh($artigo);
        self::assertSame($ordem->getId(), $artigo->getUltimaOrdem()?->getId(), 'a ordem foi ligada ao artigo no mesmo flush');
        self::assertSame($antes, [$artigo->getSituacao(), $artigo->getMotivo(), $artigo->getAtualizadoEm()->format('c')], 'só o fato do Med muda o artigo');
        $auditoria = $this->auditoria($saida->idDaOrdem);
        self::assertSame('create', $auditoria[0]['action']);
        self::assertNull($auditoria[0]['tenant_id']);
        foreach ($this->auditoria($saida->idDaOrdem) as $linha) {
            self::assertStringNotContainsString('Segredo do título', json_encode($linha, \JSON_THROW_ON_ERROR));
        }
    }

    #[TestDox('liberar: ordem artigo.liberar só com o artigo, mesmo quando a análise é "a revisar" (a decisão é do Master); o motivo enviado é ignorado')]
    public function testLiberar(): void
    {
        $artigo = $this->artigo(SituacaoDoArtigo::Bloqueado, 'a_revisar');

        $saida = $this->pedir(AcaoSobreOArtigo::Liberar, $artigo, 'superlativo');

        self::assertSame('{"contaNoMed":' . $artigo->getConta()->getIdNoMed() . ',"dados":{"artigo":' . $artigo->getIdNoMed() . '}}', $this->cofre()->decifrar((string) $this->ordem($saida->idDaOrdem)->getDados()));
        self::assertStringContainsString('"tipo":"artigo.liberar"', $this->chamadas[0]['corpo']);
    }

    /** @return iterable<string, array{AcaoSobreOArtigo, SituacaoDoArtigo, bool}> */
    public static function regrasDaSituacao(): iterable
    {
        yield 'bloquear publicado' => [AcaoSobreOArtigo::Bloquear, SituacaoDoArtigo::Publicado, true];
        yield 'liberar publicado' => [AcaoSobreOArtigo::Liberar, SituacaoDoArtigo::Publicado, false];
        yield 'liberar bloqueado' => [AcaoSobreOArtigo::Liberar, SituacaoDoArtigo::Bloqueado, true];
        yield 'bloquear bloqueado' => [AcaoSobreOArtigo::Bloquear, SituacaoDoArtigo::Bloqueado, false];
        yield 'liberar em conferência' => [AcaoSobreOArtigo::Liberar, SituacaoDoArtigo::EmConferencia, true];
        yield 'bloquear em conferência' => [AcaoSobreOArtigo::Bloquear, SituacaoDoArtigo::EmConferencia, true];
    }

    #[DataProvider('regrasDaSituacao')]
    #[TestDox('a ação só cabe na situação certa; fora dela recusa situacao_nao_permite e não grava nem envia nada')]
    public function testRegraDaSituacao(AcaoSobreOArtigo $acao, SituacaoDoArtigo $situacao, bool $cabe): void
    {
        $artigo = $this->artigo($situacao);
        if ($cabe) {
            $this->pedir($acao, $artigo);
            self::assertSame(1, $this->totalDeOrdens());

            return;
        }
        $this->esperaRecusa(MudancaDoArtigoRecusada::SITUACAO_NAO_PERMITE, fn () => $this->pedir($acao, $artigo));
        self::assertSame([0, []], [$this->totalDeOrdens(), $this->chamadas]);
    }

    #[TestDox('artigo que não existe, rascunho (é do médico) ou de conta fora do ar (quarentena/eliminada): recusa artigo_desconhecido')]
    public function testArtigoDesconhecidoRascunhoOuDeContaMorta(): void
    {
        $this->esperaRecusa(MudancaDoArtigoRecusada::ARTIGO_DESCONHECIDO, fn () => $this->pedirPorId(1_999_999_999));
        $rascunho = $this->artigo(SituacaoDoArtigo::Rascunho);
        $this->esperaRecusa(MudancaDoArtigoRecusada::ARTIGO_DESCONHECIDO, fn () => $this->pedir(AcaoSobreOArtigo::Bloquear, $rascunho));
        $morto = $this->artigo(situacaoDaConta: SituacaoDaConta::ExcluidaEmQuarentena);
        $this->esperaRecusa(MudancaDoArtigoRecusada::ARTIGO_DESCONHECIDO, fn () => $this->pedir(AcaoSobreOArtigo::Bloquear, $morto));
        self::assertSame(0, $this->totalDeOrdens());
    }

    #[TestDox('Med não conectado: recusa med_nao_conectado, sem ordem e sem chamada')]
    public function testMedNaoConectado(): void
    {
        $artigo = $this->artigo();

        $this->esperaRecusa(MudancaDoArtigoRecusada::MED_NAO_CONECTADO, fn () => $this->pedir(AcaoSobreOArtigo::Bloquear, $artigo, conexao: new ConexaoComOMed('', '', '')));

        self::assertSame([0, []], [$this->totalDeOrdens(), $this->chamadas]);
    }

    /** @return iterable<string, array{string}> */
    public static function motivosRuins(): iterable
    {
        yield 'vazio' => [''];
        yield 'fora da lista' => ['publicidade_proibida'];
        yield 'em maiúsculas' => ['SUPERLATIVO'];
        yield 'com quebra de linha' => ["superlativo\n"];
    }

    #[DataProvider('motivosRuins')]
    #[TestDox('motivo do bloqueio fora da lista: recusa motivo_invalido, nada gravado nem enviado e o artigo não fica preso')]
    public function testMotivoRuim(string $motivo): void
    {
        $artigo = $this->artigo();

        $this->esperaRecusa(MudancaDoArtigoRecusada::MOTIVO_INVALIDO, fn () => $this->pedir(AcaoSobreOArtigo::Bloquear, $artigo, $motivo));

        self::assertSame([0, []], [$this->totalDeOrdens(), $this->chamadas]);
        $this->em->refresh($artigo);
        self::assertNull($artigo->getUltimaOrdem());
        $this->pedir(AcaoSobreOArtigo::Bloquear, $artigo);
        self::assertSame(1, $this->totalDeOrdens(), 'a recusa não prendeu o artigo');
    }

    #[TestDox('segundo pedido com o primeiro aberto, ou confirmado e ainda sem fato novo: recusa pedido_aberto; fato do Med mais novo ou prazo de 24 h solta')]
    public function testPedidoAbertoSeguraOArtigo(): void
    {
        $this->medFora = true;
        $artigo = $this->artigo(SituacaoDoArtigo::EmConferencia);
        $this->pedir(AcaoSobreOArtigo::Bloquear, $artigo);

        $this->esperaRecusa(MudancaDoArtigoRecusada::PEDIDO_ABERTO, fn () => $this->pedir(AcaoSobreOArtigo::Bloquear, $artigo));
        $this->esperaRecusa(MudancaDoArtigoRecusada::PEDIDO_ABERTO, fn () => $this->pedir(AcaoSobreOArtigo::Liberar, $artigo));
        self::assertSame([1, 1], [$this->totalDeOrdens(), \count($this->chamadas)]);

        $this->relogio->sleep(25 * 3600);
        $this->pedir(AcaoSobreOArtigo::Bloquear, $artigo);
        self::assertSame(2, $this->totalDeOrdens(), 'o prazo da ordem vencido solta o artigo');

        $this->medFora = false;
        $outro = $this->artigo(SituacaoDoArtigo::EmConferencia);
        $primeira = $this->ordem($this->pedir(AcaoSobreOArtigo::Liberar, $outro)->idDaOrdem);
        self::assertSame(EstadoDaOrdem::Confirmada, $primeira->getEstado());
        $this->esperaRecusa(MudancaDoArtigoRecusada::PEDIDO_ABERTO, fn () => $this->pedir(AcaoSobreOArtigo::Bloquear, $outro));
        $this->em->getConnection()->executeStatement('UPDATE med_artigo SET instante_do_ultimo_fato = ? WHERE id = ?', [$this->relogio->now()->modify('+1 minute')->format('Y-m-d H:i:s'), $outro->getId()]);
        $this->em->refresh($outro);
        $this->pedir(AcaoSobreOArtigo::Bloquear, $outro);
        self::assertSame(4, $this->totalDeOrdens(), 'o Med já mandou fato novo do artigo: aceita o próximo pedido');
    }

    #[TestDox('ordem recusada pelo Med não segura o artigo')]
    public function testOrdemRecusadaNaoSegura(): void
    {
        $this->medFora = true;
        $artigo = $this->artigo();
        $primeira = $this->ordem($this->pedir(AcaoSobreOArtigo::Bloquear, $artigo)->idDaOrdem);
        $primeira->registrarResposta(false, new \DateTimeImmutable('2026-12-14 10:00:05'), 'nao_encontrado', ViaDoResultado::Resposta);
        $this->em->flush();

        $this->pedir(AcaoSobreOArtigo::Bloquear, $artigo);

        self::assertSame(2, $this->totalDeOrdens());
    }

    #[TestDox('resposta atrasada de uma ordem antiga (já substituída por outra) não muda o artigo nem a ordem que o liga')]
    public function testRespostaAtrasadaDeOrdemAntigaNaoMudaNada(): void
    {
        $this->medFora = true;
        $artigo = $this->artigo();
        $antiga = $this->ordem($this->pedir(AcaoSobreOArtigo::Bloquear, $artigo)->idDaOrdem);
        $this->relogio->sleep(25 * 3600);
        $antiga->expirar();
        $this->em->flush();
        $nova = $this->ordem($this->pedir(AcaoSobreOArtigo::Bloquear, $artigo)->idDaOrdem);
        $this->em->refresh($artigo);
        $antes = [$artigo->getSituacao(), $artigo->getMotivo(), $artigo->getInstanteDoUltimoFato()->format('c'), $artigo->getUltimaOrdem()?->getId()];

        $antiga->registrarResposta(true, $this->relogio->now(), null, ViaDoResultado::Fato);
        $this->em->flush();
        $this->em->refresh($artigo);

        self::assertSame($antes, [$artigo->getSituacao(), $artigo->getMotivo(), $artigo->getInstanteDoUltimoFato()->format('c'), $artigo->getUltimaOrdem()?->getId()]);
        self::assertSame($nova->getId(), $artigo->getUltimaOrdem()?->getId());
        $this->esperaRecusa(MudancaDoArtigoRecusada::PEDIDO_ABERTO, fn () => $this->pedir(AcaoSobreOArtigo::Bloquear, $artigo));
    }

    #[TestDox('trava do artigo tomada por outro clique: recusa pedido_aberto; solta no fim')]
    public function testTravaTomada(): void
    {
        $this->medFora = true;
        $artigo = $this->artigo();
        $outroClique = $this->travas->createLock(PedirMudancaDoArtigoUseCase::TRAVA . $artigo->getIdNoMed(), 30.0);
        self::assertTrue($outroClique->acquire(false));

        $this->esperaRecusa(MudancaDoArtigoRecusada::PEDIDO_ABERTO, fn () => $this->pedir(AcaoSobreOArtigo::Bloquear, $artigo));
        self::assertSame(0, $this->totalDeOrdens());

        $outroClique->release();
        $this->pedir(AcaoSobreOArtigo::Bloquear, $artigo);
        self::assertSame(1, $this->totalDeOrdens());
    }

    #[TestDox('o pedido do artigo não aparece como pedido da conta: fica fora das duas leituras do último pedido da conta')]
    public function testOrdemDoArtigoNaoPrendeAConta(): void
    {
        $artigo = $this->artigo();
        $this->pedir(AcaoSobreOArtigo::Bloquear, $artigo);
        $ordens = self::getContainer()->get(MedOrdemRepository::class);

        self::assertNull($ordens->ultimaDeContaDaTela($artigo->getConta()), 'a ordem artigo.bloquear fica fora da lista de pedidos da conta');
        self::assertArrayNotHasKey((int) $artigo->getConta()->getId(), $ordens->ultimaDeContaDaTelaPorContaViva());
    }

    private function pedir(AcaoSobreOArtigo $acao, MedArtigo $artigo, string $motivo = 'superlativo', ?ConexaoComOMed $conexao = null): OrdemPedidaOutput
    {
        return $this->pedirPorId($artigo->getIdNoMed(), $acao, $motivo, $conexao);
    }

    private function pedirPorId(int $idNoMed, AcaoSobreOArtigo $acao = AcaoSobreOArtigo::Bloquear, string $motivo = 'superlativo', ?ConexaoComOMed $conexao = null): OrdemPedidaOutput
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
        $sut = new PedirMudancaDoArtigoUseCase($conexao, $c->get(MedArtigoRepository::class), $pedirOrdem, $this->travas, $this->relogio);

        return $sut->executar(new PedidoDeMudancaDoArtigoInput($acao, $idNoMed, $this->master, $motivo));
    }

    private function esperaRecusa(string $codigo, callable $acao): void
    {
        try {
            $acao();
        } catch (MudancaDoArtigoRecusada $recusa) {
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

    private function artigo(SituacaoDoArtigo $situacao = SituacaoDoArtigo::Publicado, ?string $resultado = 'aprovado', SituacaoDaConta $situacaoDaConta = SituacaoDaConta::Ativa): MedArtigo
    {
        $agora = new \DateTimeImmutable('2026-12-10 08:00:00');
        $conta = new MedConta(random_int(100_000, 2_000_000_000), new \DateTimeImmutable('2026-12-01'), $agora, $agora, $agora, nomeDoMedico: 'Dra. Espelho', situacao: $situacaoDaConta);
        $artigo = new MedArtigo($conta, random_int(1, 2_000_000_000), 'Segredo do título', 'Dra. Autora', new \DateTimeImmutable('2026-12-06'), $situacao, $agora, $agora, $agora, $resultado);
        $this->em->persist($conta);
        $this->em->persist($artigo);
        $this->em->flush();

        return $artigo;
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
