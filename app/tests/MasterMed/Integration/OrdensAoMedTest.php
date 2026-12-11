<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Integration;

use App\Entity\Auth\User;
use App\MasterMed\DTO\OrdemPedidaOutput;
use App\MasterMed\DTO\PedidoDeOrdemInput;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedIntegracao;
use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Enum\EstadoDaIntegracao;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Enum\SentidoDaIntegracao;
use App\MasterMed\Enum\ViaDoResultado;
use App\MasterMed\Exception\ContaDoMedDesconhecida;
use App\MasterMed\Exception\OrdemInvalida;
use App\MasterMed\MessageHandler\ProcessarOrdensDoMedHandler;
use App\MasterMed\Message\ProcessarOrdensDoMed;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Repository\MedIntegracaoRepository;
use App\MasterMed\Repository\MedOrdemRepository;
use App\MasterMed\Service\AssinaturaDoMed;
use App\MasterMed\Service\CofreDasOrdensDoMed;
use App\MasterMed\Service\ConexaoComOMed;
use App\MasterMed\Service\EnviadorDeOrdensAoMed;
use App\MasterMed\Service\ListaFechadaDasOrdens;
use App\MasterMed\Service\RegistroDeSegurancaDoMed;
use App\MasterMed\UseCase\PedirOrdemAoMedUseCase;
use App\MasterMed\UseCase\ProcessarOrdensDoMedUseCase;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use App\Tests\Factory\Auth\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Zenstruck\Foundry\Test\Factories;

/**
 * API 2 do Master Med, o BlueJus manda ordens ao Med (spec master-med 7.0, 7.2(b), 7.3 e 9; testes do PR 5 na seção
 * 13, sem o clique, que chega com a tela). O Med é um MockHttpClient que guarda cada chamada; o relógio é de mentira.
 * A assinatura é recalculada aqui com o segredo do .env.test, sem passar pela AssinaturaDoMed.
 */
#[CoversClass(PedirOrdemAoMedUseCase::class)]
#[CoversClass(ProcessarOrdensDoMedUseCase::class)]
#[CoversClass(EnviadorDeOrdensAoMed::class)]
#[CoversClass(ProcessarOrdensDoMedHandler::class)]
#[CoversClass(MedOrdem::class)]
final class OrdensAoMedTest extends KernelTestCase
{
    use Factories;

    private const URL = 'https://med.teste.invalid';
    private const CAMINHO = '/api/bluejus/v1/ordens';
    private const PADRAO_UUID_V4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    private EntityManagerInterface $em;

    private MockClock $relogio;

    private User $master;

    /** @var list<array{metodo: string, url: string, cabecalhos: array<string, string>, corpo: string, limites: array<mixed>}> */
    private array $chamadas = [];

    /** @var list<MockResponse|\Closure(array<string, mixed>): MockResponse> respostas do Med falso, na ordem; vazia = executada */
    private array $respostas = [];

    /** @var list<array{string, string, array<mixed>}> nível, mensagem e contexto de cada registro de segurança */
    private array $registros = [];

    /** @var list<array{string, string, array<mixed>}> o log de erro da volta do reenvio */
    private array $erros = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->relogio = new MockClock(new \DateTimeImmutable('2026-12-11 10:00:00'));
        $this->master = UserFactory::createOne(['fullName' => 'Dra. Master Teste'])->_real();
    }

    #[TestDox('1. pedir ordem grava pendente, com dados cifrados (a coluna não tem o texto puro) e auditoria sem escritório')]
    public function testPedirGravaPendenteCifradaEAuditada(): void
    {
        $saida = $this->pedir('aviso.publicar', null, ['titulo' => 'Aviso sigiloso', 'texto' => "Texto puro do aviso\nlinha 2", 'expiraEm' => null], $this->semConexao());

        self::assertMatchesRegularExpression(self::PADRAO_UUID_V4, $saida->idDaOrdem);
        self::assertSame(EstadoDaOrdem::Pendente, $saida->estado);
        $linha = $this->linhaDaOrdem($saida->idDaOrdem);
        self::assertSame(['pendente', 0, 'aviso.publicar', 'Dra. Master Teste', $this->master->getId()], [$linha['estado'], (int) $linha['tentativas'], $linha['tipo'], $linha['pedida_por_nome'], $linha['pedida_por_id']]);
        self::assertSame(['2026-12-11 10:00:00', '2026-12-12 10:00:00', '2026-12-11 10:02:00'], [$linha['pedida_em'], $linha['expira_em'], $linha['proxima_tentativa_em']], 'o envio na hora é dono da ordem por 2 min');
        self::assertStringNotContainsString('Texto puro', (string) $linha['dados']);
        self::assertStringNotContainsString('sigiloso', (string) $linha['dados']);
        self::assertSame('{"contaNoMed":null,"dados":{"titulo":"Aviso sigiloso","texto":"Texto puro do aviso\nlinha 2","expiraEm":null}}', $this->cofre()->decifrar((string) $linha['dados']));
        $auditoria = $this->auditoria((int) $linha['id'], $saida->idDaOrdem);
        self::assertCount(1, $auditoria);
        self::assertSame(['create', null], [$auditoria[0]['action'], $auditoria[0]['tenant_id']]);
        self::assertStringNotContainsString('Texto puro', (string) $auditoria[0]['changes'], 'a auditoria só vê o cifrado');
        self::assertSame([], $this->chamadas);
    }

    #[TestDox('2. a chamada sai assinada: quatro cabeçalhos, caminho e corpo exato; a assinatura confere com o segredo do .env.test')]
    public function testChamadaAssinada(): void
    {
        $conta = $this->contaNoEspelho();

        $saida = $this->pedir('conta.suspender', $conta->getIdNoMed(), ['motivo' => 'inadimplencia']);
        $this->pedir('conta.reativar', $conta->getIdNoMed(), []);

        self::assertCount(2, $this->chamadas);
        $chamada = $this->chamadas[0];
        $corpo = '{"versao":1,"id":"' . $saida->idDaOrdem . '","tipo":"conta.suspender","conta":' . $conta->getIdNoMed() . ',"dados":{"motivo":"inadimplencia"},"pedidaPor":"Dra. Master Teste","pedidaEm":"' . $this->utc('2026-12-11 10:00:00') . '"}';
        self::assertSame(['POST', self::URL . self::CAMINHO, $corpo], [$chamada['metodo'], $chamada['url'], $chamada['corpo']]);
        $instante = $this->utc('2026-12-11 10:00:00');
        $texto = implode("\n", [$instante, $saida->idDaOrdem, 'POST', self::CAMINHO, hash('sha256', $corpo)]);
        self::assertSame([
            'content-type' => 'application/json',
            'x-bluejus-chave' => $this->ambiente('MED_ORDENS_CHAVE_ID'),
            'x-bluejus-instante' => $instante,
            'x-bluejus-mensagem' => $saida->idDaOrdem,
            'x-bluejus-assinatura' => hash_hmac('sha256', $texto, $this->ambiente('MED_ORDENS_SEGREDO')),
        ], array_intersect_key($chamada['cabecalhos'], array_flip(['content-type', 'x-bluejus-chave', 'x-bluejus-instante', 'x-bluejus-mensagem', 'x-bluejus-assinatura'])));
        self::assertStringContainsString('"tipo":"conta.reativar","conta":' . $conta->getIdNoMed() . ',"dados":{},', $this->chamadas[1]['corpo'], 'dados vazio sai {} e não []');
    }

    #[TestDox('3. executada: confirmada via resposta; recusada: recusada com o motivo e o espelho não muda')]
    public function testExecutadaERecusada(): void
    {
        $conta = $this->contaNoEspelho();
        $antes = [$conta->getSituacao(), $conta->getAtualizadoEm()->format('Y-m-d H:i:s')];
        $this->respostas = [
            new MockResponse('{"resultado":"executada"}'),
            new MockResponse('{"resultado":"recusada","motivo":"em_quarentena"}'),
            new MockResponse('{"resultado":"recusada","motivo":"Motivo Livre!"}'),
        ];

        $executada = $this->ordem($this->pedir('conta.suspender', $conta->getIdNoMed(), ['motivo' => 'inadimplencia'])->idDaOrdem);
        $recusada = $this->ordem($this->pedir('conta.reativar', $conta->getIdNoMed(), [])->idDaOrdem);
        $ilegivel = $this->ordem($this->pedir('site.liberar', $conta->getIdNoMed(), [])->idDaOrdem);

        self::assertSame([EstadoDaOrdem::Confirmada, ViaDoResultado::Resposta, null], [$executada->getEstado(), $executada->getResultadoVia(), $executada->getMotivoDaRecusa()]);
        self::assertSame('2026-12-11 10:00:00', $executada->getRespondidaEm()?->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-11 10:00:00', $executada->getEntregueEm()?->format('Y-m-d H:i:s'));
        self::assertSame([EstadoDaOrdem::Recusada, ViaDoResultado::Resposta, 'em_quarentena'], [$recusada->getEstado(), $recusada->getResultadoVia(), $recusada->getMotivoDaRecusa()]);
        self::assertSame([EstadoDaOrdem::Recusada, 'motivo_ilegivel'], [$ilegivel->getEstado(), $ilegivel->getMotivoDaRecusa()]);
        $this->em->refresh($conta);
        self::assertSame($antes, [$conta->getSituacao(), $conta->getAtualizadoEm()->format('Y-m-d H:i:s')], 'o espelho só muda pelo fato ou pela conferência');
        self::assertSame(['create', 'update'], array_column($this->auditoria((int) $executada->getId(), $executada->getIdDaOrdem()), 'action'), 'o pedido e a resposta são dois registros');
    }

    #[TestDox('4. o reenvio usa o mesmo id e o mesmo corpo (só o instante e a assinatura mudam); repetido:true também fecha a ordem')]
    public function testReenvioMesmoCorpo(): void
    {
        $conta = $this->contaNoEspelho();
        $this->respostas = [new MockResponse('', ['http_code' => 500]), new MockResponse('{"resultado":"executada","repetido":true}')];
        $id = $this->pedir('artigo.bloquear', $conta->getIdNoMed(), ['artigo' => 9, 'motivo' => 'publicidade_proibida'])->idDaOrdem;

        $this->relogio->sleep(61);
        $this->processar();

        self::assertCount(2, $this->chamadas);
        [$primeira, $segunda] = $this->chamadas;
        self::assertSame($primeira['corpo'], $segunda['corpo']);
        self::assertSame([$id, $id], [$primeira['cabecalhos']['x-bluejus-mensagem'], $segunda['cabecalhos']['x-bluejus-mensagem']]);
        self::assertNotSame($primeira['cabecalhos']['x-bluejus-instante'], $segunda['cabecalhos']['x-bluejus-instante']);
        self::assertNotSame($primeira['cabecalhos']['x-bluejus-assinatura'], $segunda['cabecalhos']['x-bluejus-assinatura']);
        self::assertSame(EstadoDaOrdem::Confirmada, $this->ordem($id)->getEstado());
    }

    #[TestDox('5. 500 e falha de transporte: 1 tentativa e +60 s; a segunda falha, +120 s; o 429 respeita o Retry-After')]
    public function testFalhasComEsperaCrescente(): void
    {
        $conta = $this->contaNoEspelho();
        $this->respostas = [new MockResponse('', ['http_code' => 500]), new MockResponse('', ['error' => 'host fora do ar'])];
        $ordem = $this->ordem($this->pedir('conta.excluir', $conta->getIdNoMed(), [])->idDaOrdem);

        self::assertSame([EstadoDaOrdem::Pendente, 1, '2026-12-11 10:01:00'], [$ordem->getEstado(), $ordem->getTentativas(), $ordem->getProximaTentativaEm()?->format('Y-m-d H:i:s')]);

        $this->relogio->sleep(60);
        $this->enviador()->enviar($ordem);
        $this->em->refresh($ordem);
        self::assertSame([EstadoDaOrdem::Pendente, 2, '2026-12-11 10:03:00'], [$ordem->getEstado(), $ordem->getTentativas(), $ordem->getProximaTentativaEm()?->format('Y-m-d H:i:s')]);

        $this->respostas = [new MockResponse('{"erro":"limite_de_pedidos","mensagem":"Muitos pedidos."}', ['http_code' => 429, 'response_headers' => ['Retry-After: 300']])];
        $limitada = $this->ordem($this->pedir('site.liberar', $conta->getIdNoMed(), [])->idDaOrdem);
        self::assertSame([1, '2026-12-11 10:06:00'], [$limitada->getTentativas(), $limitada->getProximaTentativaEm()?->format('Y-m-d H:i:s')]);
        self::assertNull($this->integracaoDasOrdens(), 'sem 200, a ligação não fica ativa');
    }

    #[TestDox('5b. 401: nova tentativa e registro de segurança sem corpo, assinatura nem segredo')]
    public function testNaoAutorizado(): void
    {
        $conta = $this->contaNoEspelho();
        $this->respostas = [new MockResponse('{"erro":"assinatura_invalida","mensagem":"x"}', ['http_code' => 401])];

        $ordem = $this->ordem($this->pedir('conta.suspender', $conta->getIdNoMed(), ['motivo' => 'segredo_no_motivo'])->idDaOrdem);

        self::assertSame([EstadoDaOrdem::Pendente, 1], [$ordem->getEstado(), $ordem->getTentativas()]);
        self::assertCount(1, $this->registros);
        self::assertSame(['warning', 'med_api.ordem_anomalia'], [$this->registros[0][0], $this->registros[0][1]]);
        self::assertSame(['status' => 401, 'motivo' => 'assinatura_recusada_pelo_med', 'idDaOrdem' => $ordem->getIdDaOrdem(), 'tipo' => 'conta.suspender'], $this->registros[0][2]);
        $this->assertRegistrosSemSegredo();
    }

    #[TestDox('6. 422: recusada com o erro, sem reenvio; 200 fora do formato: entregue, com registro de segurança')]
    public function testRecusaDoFormatoEForaDoFormato(): void
    {
        $conta = $this->contaNoEspelho();
        $this->respostas = [
            new MockResponse('{"erro":"id_com_outro_corpo","mensagem":"x"}', ['http_code' => 422]),
            new MockResponse('{"erro":"Erro Livre","mensagem":"x"}', ['http_code' => 422]),
            new MockResponse('{"resultado":"executada","extra":"corpo da resposta"}'),
            new MockResponse('não é json'),
            new MockResponse('{"resultado":"executada","repetido":false}'),
        ];

        $recusada = $this->ordem($this->pedir('chamado.concluir', $conta->getIdNoMed(), ['chamado' => 5])->idDaOrdem);
        $semCodigo = $this->ordem($this->pedir('chamado.concluir', $conta->getIdNoMed(), ['chamado' => 6])->idDaOrdem);
        $entregues = [];
        foreach ([7, 8, 9] as $chamado) {
            $entregues[] = $this->ordem($this->pedir('chamado.concluir', $conta->getIdNoMed(), ['chamado' => $chamado])->idDaOrdem);
        }

        self::assertSame([EstadoDaOrdem::Recusada, 'id_com_outro_corpo', ViaDoResultado::Resposta], [$recusada->getEstado(), $recusada->getMotivoDaRecusa(), $recusada->getResultadoVia()]);
        self::assertSame([EstadoDaOrdem::Recusada, 'recusada_pelo_med'], [$semCodigo->getEstado(), $semCodigo->getMotivoDaRecusa()]);
        foreach ($entregues as $entregue) {
            self::assertSame([EstadoDaOrdem::Entregue, '2026-12-11 10:00:00', null], [$entregue->getEstado(), $entregue->getEntregueEm()?->format('Y-m-d H:i:s'), $entregue->getResultadoVia()]);
        }
        self::assertSame(['id_com_outro_corpo', 'recusada_pelo_med', 'resposta_fora_do_formato', 'resposta_fora_do_formato', 'resposta_fora_do_formato'], array_map(static fn (array $r): mixed => $r[2]['motivo'], $this->registros));
        $this->assertRegistrosSemSegredo();

        $this->relogio->sleep(3600);
        $this->processar();
        self::assertCount(5, $this->chamadas, 'recusada e entregue não são reenviadas');
    }

    #[TestDox('7. sem MED_API_URL ou sem a chave: nada é enviado e a ordem fica pendente')]
    public function testSemConexao(): void
    {
        $conta = $this->contaNoEspelho();
        $semUrl = new ConexaoComOMed('', $this->ambiente('MED_ORDENS_CHAVE_ID'), $this->ambiente('MED_ORDENS_SEGREDO'));
        $semChave = new ConexaoComOMed(self::URL, '', '');

        $a = $this->pedir('conta.suspender', $conta->getIdNoMed(), ['motivo' => 'x'], $semUrl);
        $b = $this->pedir('conta.suspender', $conta->getIdNoMed(), ['motivo' => 'y'], $semChave);
        $this->relogio->sleep(120);
        $this->processar($semUrl);

        self::assertSame([], $this->chamadas);
        foreach ([$a->idDaOrdem, $b->idDaOrdem] as $id) {
            self::assertSame([EstadoDaOrdem::Pendente, 0], [$this->ordem($id)->getEstado(), $this->ordem($id)->getTentativas()]);
        }
        self::assertFalse((new ConexaoComOMed(null, null, null))->configurada(), 'o .env.test não tem MED_API_URL: a suíte não fala com o Med');
    }

    #[TestDox('8. tarefa: vencida vira expirada; pendente vencida é enviada; confirmada não é reenviada; trava ocupada não faz nada')]
    public function testTarefaDeReenvio(): void
    {
        $conta = $this->contaNoEspelho();
        $vencida = $this->ordemNoBanco($conta, '2026-12-10 09:00:00', '2026-12-11 09:00:00');
        $pendente = $this->ordemNoBanco($conta, '2026-12-11 09:50:00', '2026-12-12 09:50:00');
        $confirmada = $this->ordemNoBanco($conta, '2026-12-11 09:40:00', '2026-12-12 09:40:00');
        $confirmada->registrarResposta(true, $this->relogio->now(), null, ViaDoResultado::Fato);
        $this->em->flush();
        $travas = self::getContainer()->get('lock.med_ordens.factory');
        self::assertInstanceOf(LockFactory::class, $travas);

        $ocupada = $travas->createLock(ProcessarOrdensDoMedHandler::TRAVA);
        self::assertTrue($ocupada->acquire());
        ($this->handler($travas))(new ProcessarOrdensDoMed());
        self::assertSame([[], EstadoDaOrdem::Pendente], [$this->chamadas, $this->ordem($vencida->getIdDaOrdem())->getEstado()], 'outra volta rodando');
        $ocupada->release();

        ($this->handler($travas))(new ProcessarOrdensDoMed());

        self::assertSame(EstadoDaOrdem::Expirada, $this->ordem($vencida->getIdDaOrdem())->getEstado());
        self::assertSame([$pendente->getIdDaOrdem()], array_map(static fn (array $c): string => $c['cabecalhos']['x-bluejus-mensagem'], $this->chamadas));
        self::assertSame(EstadoDaOrdem::Confirmada, $this->ordem($pendente->getIdDaOrdem())->getEstado());
        self::assertSame(EstadoDaOrdem::Confirmada, $this->ordem($confirmada->getIdDaOrdem())->getEstado());
        self::assertTrue($travas->createLock(ProcessarOrdensDoMedHandler::TRAVA)->acquire(), 'a volta solta a trava no fim');
    }

    #[TestDox('8b. sem conexão a tarefa só expira; Med fora do ar para a volta na primeira sem resposta')]
    public function testTarefaSemConexaoEMedForaDoAr(): void
    {
        $conta = $this->contaNoEspelho();
        $vencida = $this->ordemNoBanco($conta, '2026-12-10 09:00:00', '2026-12-11 09:00:00');
        $a = $this->ordemNoBanco($conta, '2026-12-11 09:50:00', '2026-12-12 09:50:00');
        $b = $this->ordemNoBanco($conta, '2026-12-11 09:51:00', '2026-12-12 09:51:00');

        $this->processar($this->semConexao());
        self::assertSame([[], EstadoDaOrdem::Expirada], [$this->chamadas, $this->ordem($vencida->getIdDaOrdem())->getEstado()]);

        $this->respostas = [new MockResponse('', ['error' => 'tempo esgotado'])];
        $this->processar();
        self::assertCount(1, $this->chamadas);
        self::assertSame([1, 0], [$this->ordem($a->getIdDaOrdem())->getTentativas(), $this->ordem($b->getIdDaOrdem())->getTentativas()]);
    }

    #[TestDox('8c. ordem que não monta (dados adulterados) expira na hora, sem chamada, com registro de segurança')]
    public function testOrdemQueNaoMonta(): void
    {
        $ordem = $this->ordemNoBanco($this->contaNoEspelho(), '2026-12-11 09:50:00', '2026-12-12 09:50:00', 'não-é-cifrado');

        $this->processar();

        self::assertSame([[], EstadoDaOrdem::Expirada], [$this->chamadas, $this->ordem($ordem->getIdDaOrdem())->getEstado()]);
        self::assertSame('ordem_nao_monta', $this->registros[0][2]['motivo'] ?? null);
    }

    #[TestDox('8d. aviso.publicar para uma conta que saiu do espelho antes do envio (SET NULL): expira, sem chamada')]
    public function testAvisoDeContaApagadaNaoViraAvisoParaTodas(): void
    {
        $conta = $this->contaNoEspelho();
        $id = $this->pedir('aviso.publicar', $conta->getIdNoMed(), ['titulo' => 'Só para esta conta', 'texto' => 'x', 'expiraEm' => null], $this->semConexao())->idDaOrdem;
        $this->conexaoDoBanco()->executeStatement('DELETE FROM med_conta WHERE id = ?', [$conta->getId()]);
        $this->em->clear();
        $this->master = $this->em->find(User::class, $this->master->getId()) ?? throw new \LogicException('sem o Master');
        self::assertNull($this->ordem($id)->getConta(), 'o SET NULL do banco apagou a relação');

        $this->relogio->sleep(121);
        $this->processar();

        self::assertSame([], $this->chamadas);
        self::assertSame(EstadoDaOrdem::Expirada, $this->ordem($id)->getEstado());
        self::assertSame('ordem_nao_monta', $this->registros[0][2]['motivo'] ?? null);
    }

    #[TestDox('8e. corrida: a ordem confirmada por outro caminho durante a chamada não muda com a resposta tardia (5xx ou 200 fora do formato)')]
    public function testRespostaTardiaNaoMexeEmOrdemEncerrada(): void
    {
        $conta = $this->contaNoEspelho();
        $confirmarNoBanco = fn (array $chamada): int => (int) $this->conexaoDoBanco()->executeStatement(
            "UPDATE med_ordem SET estado = 'confirmada', resultado_via = 'fato', respondida_em = '2026-12-11 10:00:00' WHERE id_da_ordem = ?",
            [$chamada['cabecalhos']['x-bluejus-mensagem']],
        );
        $this->respostas = [
            static function (array $chamada) use ($confirmarNoBanco): MockResponse {
                $confirmarNoBanco($chamada);

                return new MockResponse('', ['http_code' => 503]);
            },
            static function (array $chamada) use ($confirmarNoBanco): MockResponse {
                $confirmarNoBanco($chamada);

                return new MockResponse('{"ok":true}');
            },
        ];

        foreach (['chamado.concluir' => ['chamado' => 1], 'artigo.liberar' => ['artigo' => 2]] as $tipo => $dados) {
            $ordem = $this->ordem($this->pedir($tipo, $conta->getIdNoMed(), $dados)->idDaOrdem);
            self::assertSame([EstadoDaOrdem::Confirmada, ViaDoResultado::Fato, 0, null, null], [$ordem->getEstado(), $ordem->getResultadoVia(), $ordem->getTentativas(), $ordem->getEntregueEm(), $ordem->getMotivoDaRecusa()], $tipo);
        }
        self::assertSame([], $this->registros);
        self::assertNull($this->integracaoDasOrdens());
    }

    #[TestDox('8f. ordem envenenada: a que lança vai ao log (só id e classe) e ganha nova tentativa; a seguinte é enviada')]
    public function testOrdemQueLancaNaoParaAVolta(): void
    {
        $conta = $this->contaNoEspelho();
        $envenenada = $this->ordemNoBanco($conta, '2026-12-11 09:50:00', '2026-12-12 09:50:00');
        $seguinte = $this->ordemNoBanco($conta, '2026-12-11 09:51:00', '2026-12-12 09:51:00');
        $this->respostas = [static fn (array $chamada): MockResponse => throw new \LogicException('dado sensível na mensagem')];

        $this->processar();

        $ordem = $this->ordem($envenenada->getIdDaOrdem());
        self::assertSame([EstadoDaOrdem::Pendente, 1, '2026-12-11 10:01:00'], [$ordem->getEstado(), $ordem->getTentativas(), $ordem->getProximaTentativaEm()?->format('Y-m-d H:i:s')]);
        self::assertSame(EstadoDaOrdem::Confirmada, $this->ordem($seguinte->getIdDaOrdem())->getEstado());
        self::assertCount(2, $this->chamadas);
        self::assertSame([['error', 'med_api.envio_da_ordem_falhou', ['idDaOrdem' => $envenenada->getIdDaOrdem(), 'erro' => \LogicException::class]]], $this->erros);
    }

    #[TestDox('8g. envelope que não decodifica (aninhado demais): não monta, expira sem chamada')]
    public function testEnvelopeAninhadoDemais(): void
    {
        $conta = $this->contaNoEspelho();
        $fundo = str_repeat('{"a":', 20) . '1' . str_repeat('}', 20);
        $ordem = $this->ordemNoBanco($conta, '2026-12-11 09:50:00', '2026-12-12 09:50:00', $this->cofre()->cifrar(ListaFechadaDasOrdens::envelope($conta->getIdNoMed(), $fundo)));

        $this->processar();

        self::assertSame([[], EstadoDaOrdem::Expirada], [$this->chamadas, $this->ordem($ordem->getIdDaOrdem())->getEstado()]);
    }

    #[TestDox('8h. Content-Length acima de 4096: fora do formato sem ler o corpo (entregue, não confirmada)')]
    public function testRespostaGrandeDeclarada(): void
    {
        $this->respostas = [new MockResponse(str_pad('{"resultado":"executada"}', 5000), ['response_headers' => ['Content-Length: 5000']])];

        $ordem = $this->ordem($this->pedir('conta.reativar', $this->contaNoEspelho()->getIdNoMed(), [])->idDaOrdem);

        self::assertSame([EstadoDaOrdem::Entregue, null], [$ordem->getEstado(), $ordem->getResultadoVia()]);
        self::assertTrue(EnviadorDeOrdensAoMed::declaradaGrande(['content-length' => ['5000']]), 'nem chega a ler o corpo');
        self::assertSame('resposta_fora_do_formato', $this->registros[0][2]['motivo'] ?? null);
    }

    #[TestDox('8i. orçamento da volta: passados 60 s, as ordens que faltam ficam para a próxima')]
    public function testOrcamentoDaVolta(): void
    {
        $conta = $this->contaNoEspelho();
        $ids = [];
        foreach (['09:50', '09:51', '09:52'] as $hora) {
            $ids[] = $this->ordemNoBanco($conta, '2026-12-11 ' . $hora . ':00', '2026-12-12 09:00:00')->getIdDaOrdem();
        }
        $demorada = function (): MockResponse {
            $this->relogio->sleep(31);

            return new MockResponse('{"resultado":"executada"}');
        };
        $this->respostas = [$demorada, $demorada, $demorada];

        $this->processar();

        self::assertCount(2, $this->chamadas);
        self::assertSame([EstadoDaOrdem::Confirmada, EstadoDaOrdem::Confirmada, EstadoDaOrdem::Pendente], array_map(fn (string $id): EstadoDaOrdem => $this->ordem($id)->getEstado(), $ids));
    }

    #[TestDox('8j. endereço em maiúscula: vai em minúscula e com timeout 10, max_duration 15 e max_redirects 0 na própria chamada')]
    public function testLimitesEmTodaChamada(): void
    {
        $conexao = new ConexaoComOMed('HTTPS://MED.Teste.Invalid/', $this->ambiente('MED_ORDENS_CHAVE_ID'), $this->ambiente('MED_ORDENS_SEGREDO'));

        $this->pedir('conta.reativar', $this->contaNoEspelho()->getIdNoMed(), [], $conexao);

        self::assertCount(1, $this->chamadas);
        self::assertSame(self::URL . self::CAMINHO, $this->chamadas[0]['url']);
        self::assertEquals([10, 15, 0], $this->chamadas[0]['limites']);
        self::assertSame(['timeout' => 10, 'max_duration' => 15, 'max_redirects' => 0], EnviadorDeOrdensAoMed::OPCOES_DA_CHAMADA);
    }

    #[TestDox('8k. resposta em pedaços sem Content-Length: lida até 4096 bytes; passou disso, fora do formato')]
    public function testRespostaEmPedacos(): void
    {
        $conta = $this->contaNoEspelho();
        $this->respostas = [
            new MockResponse(['{"resultado":', '"executada"}']),
            new MockResponse(['{"resultado":"executada"', str_repeat(' ', 5000), '}']),
            new MockResponse(['{"erro":"id_com_outro_corpo"', str_repeat(' ', 5000), '}'], ['http_code' => 422]),
        ];

        $pequena = $this->ordem($this->pedir('chamado.concluir', $conta->getIdNoMed(), ['chamado' => 1])->idDaOrdem);
        $grande = $this->ordem($this->pedir('chamado.concluir', $conta->getIdNoMed(), ['chamado' => 2])->idDaOrdem);
        $grande422 = $this->ordem($this->pedir('chamado.concluir', $conta->getIdNoMed(), ['chamado' => 3])->idDaOrdem);

        self::assertSame(EstadoDaOrdem::Confirmada, $pequena->getEstado());
        self::assertSame([EstadoDaOrdem::Entregue, null], [$grande->getEstado(), $grande->getResultadoVia()]);
        self::assertSame([EstadoDaOrdem::Recusada, 'recusada_pelo_med'], [$grande422->getEstado(), $grande422->getMotivoDaRecusa()], 'o erro de um corpo grande nem é lido');
        self::assertSame(['resposta_fora_do_formato', 'recusada_pelo_med'], array_map(static fn (array $r): mixed => $r[2]['motivo'], $this->registros));
    }

    #[TestDox('8l. pendente com o prazo vencido não ocupa vaga de reenvio')]
    public function testVencidaNaoOcupaVaga(): void
    {
        $conta = $this->contaNoEspelho();
        $this->ordemNoBanco($conta, '2026-12-10 09:00:00', '2026-12-11 09:00:00');
        $valida = $this->ordemNoBanco($conta, '2026-12-11 09:50:00', '2026-12-12 09:50:00');

        $agora = new \DateTimeImmutable('2026-12-11 10:00:00');
        $pendentes = self::getContainer()->get(MedOrdemRepository::class)->pendentesParaReenviar($agora, 1);

        self::assertSame([$valida->getIdDaOrdem()], array_map(static fn (MedOrdem $o): string => $o->getIdDaOrdem(), $pendentes));
    }

    #[TestDox('9. dados inválidos ou conta fora do espelho: exceção e nenhuma linha em med_ordem')]
    public function testDadosInvalidosNaoGravam(): void
    {
        $antes = $this->totalDeOrdens();
        $casos = [
            'chave a mais' => fn () => $this->pedir('conta.suspender', $this->contaNoEspelho()->getIdNoMed(), ['motivo' => 'x', 'nome' => 'Paciente']),
            'conta em patrocínio' => fn () => $this->pedir('patrocinio.pausar', 12, ['id' => 1]),
            'conta desconhecida' => fn () => $this->pedir('conta.reativar', 1_999_999_999, []),
        ];
        foreach ($casos as $nome => $caso) {
            try {
                $caso();
                self::fail($nome . ': devia recusar');
            } catch (OrdemInvalida|ContaDoMedDesconhecida) {
            }
        }

        self::assertSame($antes, $this->totalDeOrdens());
        self::assertSame([], $this->chamadas);
    }

    #[TestDox('9b. falha inesperada no envio não desfaz a ordem: volta pendente')]
    public function testFalhaInesperadaNoEnvio(): void
    {
        $this->respostas = [static fn (array $chamada): MockResponse => throw new \LogicException('defeito no cliente')];

        $saida = $this->pedir('conta.reativar', $this->contaNoEspelho()->getIdNoMed(), []);

        self::assertSame(EstadoDaOrdem::Pendente, $saida->estado);
        self::assertSame(EstadoDaOrdem::Pendente, $this->ordem($saida->idDaOrdem)->getEstado());
    }

    #[TestDox('10. a cada 200, a ligação da chave no sentido das ordens fica ativa com a hora da última entrega')]
    public function testIntegracaoDasOrdens(): void
    {
        $conta = $this->contaNoEspelho();
        $this->pedir('conta.reativar', $conta->getIdNoMed(), []);
        $this->relogio->sleep(30);
        $this->respostas = [new MockResponse('{"resultado":"recusada","motivo":"nao_suportada"}')];
        $this->pedir('site.liberar', $conta->getIdNoMed(), []);

        $integracao = $this->integracaoDasOrdens();
        self::assertNotNull($integracao);
        self::assertSame([EstadoDaIntegracao::Ativa, '2026-12-11 10:00:30'], [$integracao->getEstado(), $integracao->getUltimaOrdemEntregueEm()?->format('Y-m-d H:i:s')]);
        self::assertNull($integracao->getUltimoFatoEm(), 'o sentido das ordens não mexe no dos fatos');
        self::assertCount(1, array_filter(self::getContainer()->get(MedIntegracaoRepository::class)->todasPorChave(), static fn ($i): bool => $i->getSentido() === SentidoDaIntegracao::Ordens));
    }

    /** @param array<array-key, mixed> $dados */
    private function pedir(string $tipo, ?int $conta, array $dados, ?ConexaoComOMed $conexao = null): OrdemPedidaOutput
    {
        $c = self::getContainer();
        $sut = new PedirOrdemAoMedUseCase(
            new ListaFechadaDasOrdens(),
            $c->get(MedContaRepository::class),
            $this->cofre(),
            $this->enviador($conexao),
            $c->get(EscopoDeAuditoriaDePlataforma::class),
            $this->em,
            $this->relogio,
            new NullLogger(),
        );

        return $sut->executar(new PedidoDeOrdemInput($tipo, $conta, $dados, $this->master));
    }

    private function processar(?ConexaoComOMed $conexao = null): void
    {
        $this->processador($conexao)->executar();
    }

    private function processador(?ConexaoComOMed $conexao = null): ProcessarOrdensDoMedUseCase
    {
        $c = self::getContainer();
        $conexao ??= $this->conexao();

        return new ProcessarOrdensDoMedUseCase($c->get(MedOrdemRepository::class), $conexao, $this->enviador($conexao), $c->get(EscopoDeAuditoriaDePlataforma::class), $this->em, $this->relogio, $this->logger($this->erros));
    }

    private function handler(LockFactory $travas): ProcessarOrdensDoMedHandler
    {
        return new ProcessarOrdensDoMedHandler($travas, $this->processador());
    }

    private function enviador(?ConexaoComOMed $conexao = null): EnviadorDeOrdensAoMed
    {
        $c = self::getContainer();

        return new EnviadorDeOrdensAoMed(
            $this->http(),
            $conexao ?? $this->conexao(),
            new AssinaturaDoMed(),
            $this->cofre(),
            $c->get(MedIntegracaoRepository::class),
            new RegistroDeSegurancaDoMed($this->logger($this->registros)),
            $c->get(EscopoDeAuditoriaDePlataforma::class),
            $this->em,
            $this->relogio,
        );
    }

    /** O Med falso: guarda cada chamada (cabeçalho sem o nome repetido) e devolve a próxima resposta da fila. */
    private function http(): MockHttpClient
    {
        return new MockHttpClient(function (string $metodo, string $url, array $opcoes): MockResponse {
            $cabecalhos = [];
            foreach ($opcoes['normalized_headers'] as $nome => $linhas) {
                $cabecalhos[$nome] = substr((string) $linhas[0], \strlen($nome) + 2);
            }
            $limites = [$opcoes['timeout'] ?? null, $opcoes['max_duration'] ?? null, $opcoes['max_redirects'] ?? null];
            $chamada = ['metodo' => $metodo, 'url' => $url, 'cabecalhos' => $cabecalhos, 'corpo' => (string) $opcoes['body'], 'limites' => $limites];
            $this->chamadas[] = $chamada;
            $resposta = array_shift($this->respostas) ?? new MockResponse('{"resultado":"executada"}');

            return $resposta instanceof \Closure ? $resposta($chamada) : $resposta;
        });
    }

    /** @param list<array{string, string, array<mixed>}> $destino */
    private function logger(array &$destino): AbstractLogger
    {
        return new class ($destino) extends AbstractLogger {
            /** @param list<array{string, string, array<mixed>}> $registros */
            public function __construct(private array &$registros)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->registros[] = [(string) $level, (string) $message, $context];
            }
        };
    }

    private function assertRegistrosSemSegredo(): void
    {
        $tudo = json_encode($this->registros, \JSON_THROW_ON_ERROR);
        foreach ([$this->ambiente('MED_ORDENS_SEGREDO'), 'segredo_no_motivo', 'corpo da resposta', 'assinatura_invalida', 'x-bluejus-assinatura'] as $proibido) {
            self::assertStringNotContainsString($proibido, $tudo);
        }
    }

    private function conexao(): ConexaoComOMed
    {
        return new ConexaoComOMed(self::URL, $this->ambiente('MED_ORDENS_CHAVE_ID'), $this->ambiente('MED_ORDENS_SEGREDO'));
    }

    private function semConexao(): ConexaoComOMed
    {
        return new ConexaoComOMed('', '', '');
    }

    private function cofre(): CofreDasOrdensDoMed
    {
        $segredo = self::getContainer()->getParameter('kernel.secret');
        self::assertIsString($segredo);

        return new CofreDasOrdensDoMed($segredo);
    }

    private function contaNoEspelho(): MedConta
    {
        $agora = new \DateTimeImmutable('2026-12-10 08:00:00');
        $conta = new MedConta(random_int(100_000, 2_000_000_000), new \DateTimeImmutable('2026-12-01'), $agora, $agora, $agora, nomeDoMedico: 'Dra. Espelho');
        $this->em->persist($conta);
        $this->em->flush();

        return $conta;
    }

    /** Uma ordem pendente gravada direto, com a próxima tentativa na hora do pedido. */
    private function ordemNoBanco(MedConta $conta, string $pedidaEm, string $expiraEm, ?string $dados = null): MedOrdem
    {
        $pedida = new \DateTimeImmutable($pedidaEm);
        $ordem = new MedOrdem(
            idDaOrdem: self::uuid(),
            tipo: 'conta.reativar',
            pedidaPorNome: 'Dra. Master Teste',
            pedidaEm: $pedida,
            expiraEm: new \DateTimeImmutable($expiraEm),
            conta: $conta,
            dados: $dados ?? $this->cofre()->cifrar(ListaFechadaDasOrdens::envelope($conta->getIdNoMed(), '{}')),
            pedidaPor: $this->master,
            proximaTentativaEm: $pedida,
        );
        $this->em->persist($ordem);
        $this->em->flush();

        return $ordem;
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr((\ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = \chr((\ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private function ordem(string $idDaOrdem): MedOrdem
    {
        $ordem = self::getContainer()->get(MedOrdemRepository::class)->porIdDaOrdem($idDaOrdem);
        self::assertNotNull($ordem);
        $this->em->refresh($ordem);

        return $ordem;
    }

    /** @return array<string, mixed> */
    private function linhaDaOrdem(string $idDaOrdem): array
    {
        $linha = $this->conexaoDoBanco()->fetchAssociative('SELECT * FROM med_ordem WHERE id_da_ordem = ?', [$idDaOrdem]);
        self::assertIsArray($linha);

        return $linha;
    }

    /**
     * As linhas do audit_log da ordem. A de criação sai sem `entity_id` (o id só existe depois do INSERT), então é
     * achada pelo identificador da ordem dentro das mudanças.
     *
     * @return list<array<string, mixed>>
     */
    private function auditoria(int $id, string $idDaOrdem): array
    {
        return $this->conexaoDoBanco()->fetchAllAssociative(
            'SELECT action, tenant_id, CAST(changes AS TEXT) AS changes FROM audit_log WHERE entity_class = ? AND (entity_id = ? OR (entity_id IS NULL AND CAST(changes AS TEXT) LIKE ?)) ORDER BY id',
            [MedOrdem::class, (string) $id, '%' . $idDaOrdem . '%'],
        );
    }

    private function totalDeOrdens(): int
    {
        return (int) $this->conexaoDoBanco()->fetchOne('SELECT COUNT(*) FROM med_ordem');
    }

    private function integracaoDasOrdens(): ?MedIntegracao
    {
        return self::getContainer()->get(MedIntegracaoRepository::class)->daChaveENoSentido($this->ambiente('MED_ORDENS_CHAVE_ID'), SentidoDaIntegracao::Ordens);
    }

    private function conexaoDoBanco(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function utc(string $horaLocal): string
    {
        return (new \DateTimeImmutable($horaLocal))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    private function ambiente(string $nome): string
    {
        $valor = $_ENV[$nome] ?? $_SERVER[$nome] ?? getenv($nome);
        self::assertIsString($valor);
        self::assertNotSame('', $valor);

        return $valor;
    }
}
