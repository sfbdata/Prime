<?php

declare(strict_types=1);

namespace App\Tests\Contribua\Functional;

use App\Contribua\Controller\AssinaturaDeEspacoController;
use App\Contribua\Entity\AssinaturaDeEspaco;
use App\Contribua\Entity\EspacoDoEscritorio;
use App\Contribua\Enum\OrigemDaLiberacao;
use App\Contribua\Gateway\AutorizacaoDoPix;
use App\Contribua\Gateway\SituacaoDaAssinatura;
use App\Contribua\Gateway\SituacaoNoGateway;
use App\Contribua\Repository\ConfiguracaoDePagamentoRepository;
use App\Contribua\Repository\PlanoRepository;
use App\Contribua\UseCase\ConciliarAssinaturasUseCase;
use App\Contribua\UseCase\EncerrarPixVencidoUseCase;
use App\Contribua\UseCase\IniciarAssinaturaUseCase;
use App\Contribua\UseCase\VerQrDoPixUseCase;
use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Tests\Contribua\Doubles\GatewayFalso;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;

/**
 * Tempo limite do Pix recorrente (spec contribua-pix-automatico-m12-1, "Tempo limite do Pix"): 60 minutos de `criada_em`,
 * contagem com os segundos do servidor, encerramento seguro (só cancela sem pagamento), conciliação e posse por escritório.
 * O prazo é envelhecido no banco (`criada_em`); o limite exato e o relógio injetado estão em PrazoDoPixTest.
 */
#[CoversClass(EncerrarPixVencidoUseCase::class)]
#[CoversClass(IniciarAssinaturaUseCase::class)]
#[CoversClass(VerQrDoPixUseCase::class)]
#[CoversClass(ConciliarAssinaturasUseCase::class)]
#[CoversClass(AssinaturaDeEspacoController::class)]
final class PixTempoLimiteTest extends JusPrimeWebTestCase
{
    private const TOKEN = 'TOKEN_contribua';
    private const DOCUMENTO = '123.456.789-09';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private GatewayFalso $gateway;
    private Tenant $escritorio;
    private User $primario;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->instalarCsrfStorage();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->gateway = static::getContainer()->get(GatewayFalso::class);
        $this->escritorio = $this->tenant();
        $this->primario = $this->pessoa($this->escritorio);
        $config = static::getContainer()->get(ConfiguracaoDePagamentoRepository::class)->atual();
        $config->configurar('falso', null, [], 7);
        $this->liberarOpcoes($this->escritorio);
        $this->em->persist($config);
        $this->em->flush();
    }

    #[TestDox('A resposta do POST leva os segundos restantes do servidor; reabrir o QR e pedir de novo (mesmo pedido) continuam a contagem')]
    public function testContagemContinuaAoReabrir(): void
    {
        $inicio = $this->assinarPorPix();
        self::assertEqualsWithDelta(3600, $inicio['segundosRestantes'], 5);

        $this->envelhecer($inicio['id'], 10);
        $this->client->request('GET', '/contribua/assinatura/' . $inicio['id'] . '/pix');
        $reaberto = (array) json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertEqualsWithDelta(3000, $reaberto['segundosRestantes'], 5, 'reabrir não recomeça');
        self::assertSame($inicio['qr'], $reaberto['qr']);

        $denovo = $this->assinarPorPix();
        self::assertSame($inicio['id'], $denovo['id'], 'dentro do prazo reaproveita o mesmo QR');
        self::assertEqualsWithDelta(3000, $denovo['segundosRestantes'], 5);
        self::assertSame($inicio['qr'], $denovo['qr']);
        self::assertSame(1, $this->contarAssinaturas());
    }

    #[TestDox('Dentro do prazo (59 minutos): encerrar não cancela nada e devolve no_prazo com os segundos do servidor')]
    public function testDentroDoPrazoNaoEncerra(): void
    {
        $inicio = $this->assinarPorPix();
        $this->envelhecer($inicio['id'], 59);

        $resposta = $this->encerrar($inicio['id']);

        self::assertResponseIsSuccessful();
        self::assertSame('no_prazo', $resposta['estado']);
        self::assertEqualsWithDelta(60, $resposta['segundosRestantes'], 5);
        self::assertSame([], $this->gateway->canceladas);
        self::assertSame(SituacaoDaAssinatura::Aguardando, $this->situacao($inicio['id']));
    }

    #[TestDox('Vencido sem pagamento: o gateway é consultado, o Pix é cancelado lá e aqui, e a resposta é encerrado')]
    public function testVencidoSemPagamento(): void
    {
        $inicio = $this->assinarPorPix();
        $this->envelhecer($inicio['id'], 61);

        $resposta = $this->encerrar($inicio['id']);

        self::assertResponseIsSuccessful();
        self::assertSame(['ok' => true, 'estado' => 'encerrado', 'segundosRestantes' => null], $resposta);
        self::assertSame(['sub_pix_1'], $this->gateway->canceladas);
        self::assertSame(SituacaoDaAssinatura::Cancelada, $this->situacao($inicio['id']));
        self::assertSame('free', $this->planoDoEscritorio());
    }

    #[TestDox('Encerrar duas vezes é seguro: a segunda vê o pedido já cancelado sem pagamento e não chama o gateway de novo')]
    public function testEncerrarDuasVezes(): void
    {
        $inicio = $this->assinarPorPix();
        $this->envelhecer($inicio['id'], 61);
        $this->encerrar($inicio['id']);

        $segunda = $this->encerrar($inicio['id']);

        self::assertSame('encerrado', $segunda['estado']);
        self::assertSame(['sub_pix_1'], $this->gateway->canceladas);
    }

    #[TestDox('Pix já pago ou autorizado nunca é cancelado por prazo: vira Ativa e a resposta é pago')]
    public function testPagoNuncaCancela(): void
    {
        $inicio = $this->assinarPorPix();
        $this->envelhecer($inicio['id'], 120);
        $this->gateway->marcarComoPaga('sub_pix_1', new \DateTimeImmutable('+1 month'));

        $resposta = $this->encerrar($inicio['id']);

        self::assertSame('pago', $resposta['estado']);
        self::assertSame([], $this->gateway->canceladas);
        self::assertSame(SituacaoDaAssinatura::Ativa, $this->situacao($inicio['id']));
        self::assertSame('essencial', $this->planoDoEscritorio());
    }

    #[TestDox('Pago na corrida (entre a consulta e o cancelamento): a leitura depois do DELETE aplica o mês pago e a resposta é pago')]
    public function testPagoNaCorrida(): void
    {
        $inicio = $this->assinarPorPix();
        $this->envelhecer($inicio['id'], 61);
        $this->gateway->pagaNoCancelamento = new \DateTimeImmutable('+1 month');

        $resposta = $this->encerrar($inicio['id']);

        self::assertSame('pago', $resposta['estado']);
        $this->em->clear();
        self::assertNotNull($this->em->find(AssinaturaDeEspaco::class, $inicio['id'])?->getPagaAte(), 'o mês pago não se perde');
    }

    #[TestDox('Gateway fora do ar: nada muda, a resposta é indefinido (a tela não diz "Nada foi cobrado") e a tentativa seguinte encerra')]
    public function testGatewayForaDoAr(): void
    {
        $inicio = $this->assinarPorPix();
        $this->envelhecer($inicio['id'], 61);
        $this->gateway->foraDoAr = true;

        $resposta = $this->encerrar($inicio['id']);

        self::assertResponseIsSuccessful();
        self::assertSame('indefinido', $resposta['estado']);
        self::assertSame([], $this->gateway->canceladas);
        self::assertSame(SituacaoDaAssinatura::Aguardando, $this->situacao($inicio['id']));

        $this->gateway->foraDoAr = false;
        self::assertSame('encerrado', $this->encerrar($inicio['id'])['estado']);
    }

    #[TestDox('Gateway cai depois do cancelamento: sem saber se houve pagamento, o pedido segue Aguardando e a resposta é indefinido')]
    public function testLeituraDepoisDoCancelamentoFalha(): void
    {
        $inicio = $this->assinarPorPix();
        $this->envelhecer($inicio['id'], 61);
        $this->gateway->caiDepoisDoCancelamento = true;

        $resposta = $this->encerrar($inicio['id']);

        self::assertSame('indefinido', $resposta['estado']);
        self::assertSame(SituacaoDaAssinatura::Aguardando, $this->situacao($inicio['id']));
    }

    #[TestDox('Outro escritório e pedido de cartão: 404 sem tocar o gateway; sem CSRF válido: 403; quem não é primário: 422')]
    public function testPosseCsrfEPrimario(): void
    {
        $inicio = $this->assinarPorPix();
        $this->envelhecer($inicio['id'], 61);
        $pedidoDeCartao = new AssinaturaDeEspaco($this->em->find(Tenant::class, $this->escritorio->getId()), $this->plano('essencial'), 'falso', 1990, $this->em->find(User::class, $this->primario->getId()));
        $this->em->persist($pedidoDeCartao);
        $this->em->flush();

        $this->post('/contribua/assinatura/' . $inicio['id'] . '/pix/encerrar', ['_token' => 'errado']);
        self::assertResponseStatusCodeSame(403);
        $this->post('/contribua/assinatura/' . $pedidoDeCartao->getId() . '/pix/encerrar');
        self::assertResponseStatusCodeSame(404, 'pedido de cartão');
        $this->post('/contribua/assinatura/99999999/pix/encerrar');
        self::assertResponseStatusCodeSame(404, 'inexistente');

        $outro = $this->tenant();
        $this->liberarOpcoes($outro);
        $outroPrimario = $this->pessoa($outro);
        $this->logarComTenant($this->client, $outroPrimario, $outro);
        $this->post('/contribua/assinatura/' . $inicio['id'] . '/pix/encerrar');
        self::assertResponseStatusCodeSame(404, 'o pedido é de outro escritório');

        $secundario = $this->pessoa($this->em->find(Tenant::class, $this->escritorio->getId()), false);
        $this->logarComTenant($this->client, $secundario, $this->escritorio);
        $this->post('/contribua/assinatura/' . $inicio['id'] . '/pix/encerrar');
        self::assertResponseStatusCodeSame(422);

        self::assertSame([], $this->gateway->canceladas, 'nenhuma dessas chamadas chegou ao gateway');
        self::assertSame(SituacaoDaAssinatura::Aguardando, $this->situacao($inicio['id']));
    }

    #[TestDox('Pedir de novo com o Pix vencido não devolve o QR antigo: encerra o vencido e cria outro pedido')]
    public function testPedirDeNovoComVencido(): void
    {
        $inicio = $this->assinarPorPix();
        $this->envelhecer($inicio['id'], 61);

        $novo = $this->assinarPorPix();

        self::assertTrue($novo['ok'], json_encode($novo) ?: '');
        self::assertNotSame($inicio['id'], $novo['id']);
        self::assertEqualsWithDelta(3600, $novo['segundosRestantes'], 5, 'a contagem do novo começa do zero');
        self::assertSame(['sub_pix_1'], $this->gateway->canceladas);
        self::assertSame(SituacaoDaAssinatura::Cancelada, $this->situacao($inicio['id']));
        self::assertSame(SituacaoDaAssinatura::Aguardando, $this->situacao($novo['id']));
        self::assertSame(2, $this->contarAssinaturas());
    }

    #[TestDox('Pedir de novo com o Pix vencido e já pago: barra com JA_ASSINA e não cancela nada')]
    public function testPedirDeNovoVencidoMasPago(): void
    {
        $inicio = $this->assinarPorPix();
        $this->envelhecer($inicio['id'], 61);
        $this->gateway->marcarComoPaga('sub_pix_1', new \DateTimeImmutable('+1 month'));

        $resposta = $this->assinarPorPix();

        self::assertResponseStatusCodeSame(422);
        self::assertSame(IniciarAssinaturaUseCase::JA_ASSINA, $resposta['erro']);
        self::assertSame([], $this->gateway->canceladas);
        self::assertSame(1, $this->contarAssinaturas());
    }

    #[TestDox('Pedir de novo com o Pix vencido e o gateway fora do ar: nada novo é criado e nada é cancelado')]
    public function testPedirDeNovoVencidoGatewayFora(): void
    {
        $inicio = $this->assinarPorPix();
        $this->envelhecer($inicio['id'], 61);
        $this->gateway->foraDoAr = true;

        $resposta = $this->assinarPorPix();

        self::assertResponseStatusCodeSame(422);
        self::assertSame(IniciarAssinaturaUseCase::PIX_ANTERIOR_NAO_CANCELADO, $resposta['erro']);
        self::assertSame(1, $this->contarAssinaturas());
        self::assertSame(SituacaoDaAssinatura::Aguardando, $this->situacao($inicio['id']));
    }

    #[TestDox('Cartão não muda: pedido de cartão com mais de 60 minutos não entra na conciliação do Pix')]
    public function testCartaoNaoEntraNoPrazoDoPix(): void
    {
        $pedidoDeCartao = new AssinaturaDeEspaco($this->escritorio, $this->plano('essencial'), 'falso', 1990, $this->primario);
        $pedidoDeCartao->vincularNoGateway('sub_cartao', 'cus_cartao');
        $this->em->persist($pedidoDeCartao);
        $this->em->flush();
        $this->envelhecer((int) $pedidoDeCartao->getId(), 120);
        $this->gateway->assinaturas['sub_cartao'] = new SituacaoNoGateway('sub_cartao', SituacaoDaAssinatura::Aguardando, null, $pedidoDeCartao->referencia(), null, 1990);

        $resultado = $this->conciliar();

        self::assertSame(0, $resultado['pixEncerrados']);
        self::assertSame([], $this->gateway->canceladas);
        self::assertSame(SituacaoDaAssinatura::Aguardando, $this->situacao((int) $pedidoDeCartao->getId()));
    }

    #[TestDox('Conciliação: quem fechou a tela tem o Pix vencido encerrado por escritório; um falhando não para os outros; o dentro do prazo fica')]
    public function testConciliacaoComUmFalhando(): void
    {
        $falha = $this->assinarPorPix();
        $this->envelhecer($falha['id'], 61);
        unset($this->gateway->assinaturas['sub_pix_1']);

        $segundo = $this->escritorioComPix(61);
        $terceiro = $this->escritorioComPix(10);

        $resultado = $this->conciliar();

        self::assertSame(1, $resultado['pixEncerrados'], json_encode($resultado) ?: '');
        self::assertGreaterThanOrEqual(1, $resultado['falhas']);
        self::assertSame(SituacaoDaAssinatura::Aguardando, $this->situacao($falha['id']), 'o que falhou fica para a próxima rodada');
        self::assertSame(SituacaoDaAssinatura::Cancelada, $this->situacao($segundo));
        self::assertSame(SituacaoDaAssinatura::Aguardando, $this->situacao($terceiro), 'dentro do prazo, não é tocado');
        self::assertSame(['sub_pix_2'], $this->gateway->canceladas);
    }

    #[TestDox('Conciliação: Pix vencido que foi pago vira Ativa e não é cancelado')]
    public function testConciliacaoNaoCancelaPago(): void
    {
        $inicio = $this->assinarPorPix();
        $this->envelhecer($inicio['id'], 61);
        $this->gateway->marcarComoPaga('sub_pix_1', new \DateTimeImmutable('+1 month'));

        $resultado = $this->conciliar();

        self::assertSame(0, $resultado['pixEncerrados']);
        self::assertSame([], $this->gateway->canceladas);
        self::assertSame(SituacaoDaAssinatura::Ativa, $this->situacao($inicio['id']));
    }

    #[TestDox('Autorizado no banco (valor local) e vencido: nada é cancelado, a resposta é autorizado e o gateway nem é consultado')]
    public function testAutorizadoLocalmenteNaoVence(): void
    {
        $inicio = $this->assinarPorPix();
        $this->envelhecer($inicio['id'], 61);
        $this->autorizarLocalmente($inicio['id']);

        $resposta = $this->encerrar($inicio['id']);

        self::assertSame('autorizado', $resposta['estado']);
        self::assertSame([], $this->gateway->canceladas);
        self::assertSame(SituacaoDaAssinatura::Aguardando, $this->situacao($inicio['id']));
    }

    #[TestDox('Autorização que só aparece na reconsulta (o valor local estava velho): nada é cancelado e o pedido guarda a autorização')]
    public function testAutorizacaoSoNaReconsulta(): void
    {
        $inicio = $this->assinarPorPix();
        $this->envelhecer($inicio['id'], 61);
        $this->autorizarNoGateway();

        $resposta = $this->encerrar($inicio['id']);

        self::assertSame('autorizado', $resposta['estado']);
        self::assertSame([], $this->gateway->canceladas);
        $this->em->clear();
        self::assertSame(AutorizacaoDoPix::Ativa, $this->em->find(AssinaturaDeEspaco::class, $inicio['id'])?->getAutorizacaoPix());
    }

    #[TestDox('Conciliação: Pix vencido autorizado (local ou só no gateway) não é cancelado nem conta como falha')]
    public function testConciliacaoComAutorizada(): void
    {
        $inicio = $this->assinarPorPix();
        $this->envelhecer($inicio['id'], 61);
        $this->autorizarNoGateway();

        $resultado = $this->conciliar();

        self::assertSame(0, $resultado['pixEncerrados']);
        self::assertSame(0, $resultado['falhas']);
        self::assertSame([], $this->gateway->canceladas);
        self::assertSame(SituacaoDaAssinatura::Aguardando, $this->situacao($inicio['id']));
    }

    #[TestDox('Pedir de novo o MESMO plano depois do prazo com Pix autorizado: volta o mesmo pedido, sem cancelar e sem outra cobrança')]
    public function testMesmoPlanoDepoisDoPrazoComAutorizada(): void
    {
        $inicio = $this->assinarPorPix();
        $this->envelhecer($inicio['id'], 61);
        $this->autorizarNoGateway();

        $denovo = $this->assinarPorPix();

        self::assertTrue($denovo['ok'], json_encode($denovo) ?: '');
        self::assertSame($inicio['id'], $denovo['id']);
        self::assertNull($denovo['qr']);
        self::assertSame(0, $denovo['segundosRestantes']);
        self::assertSame([], $this->gateway->canceladas);
        self::assertSame(1, $this->contarAssinaturas());
        self::assertCount(1, $this->gateway->assinaturas, 'nenhuma assinatura nova no gateway');
    }

    #[TestDox('Q5 não muda: outro plano com o Pix vencido e autorizado continua cancelando o anterior e criando o novo')]
    public function testOutroPlanoContinuaComoNaQ5(): void
    {
        $inicio = $this->assinarPorPix();
        $this->envelhecer($inicio['id'], 61);
        $this->autorizarLocalmente($inicio['id']);

        $this->logarComTenant($this->client, $this->primario, $this->escritorio);
        $novo = $this->post('/contribua/assinatura', ['plano' => 'profissional', 'forma' => 'pix', 'documento' => self::DOCUMENTO]);

        self::assertTrue($novo['ok'], json_encode($novo) ?: '');
        self::assertNotSame($inicio['id'], $novo['id']);
        self::assertSame(['sub_pix_1'], $this->gateway->canceladas);
    }

    #[TestDox('Conciliação com a trava do escritório ocupada: pula o pedido (sem esperar nem falhar) e o pega na rodada seguinte')]
    public function testTravaOcupadaNaConciliacao(): void
    {
        $inicio = $this->assinarPorPix();
        $this->envelhecer($inicio['id'], 61);
        $outra = DriverManager::getConnection(static::getContainer()->get(Connection::class)->getParams());
        $outra->executeStatement('SELECT pg_advisory_lock(?, ?)', [IniciarAssinaturaUseCase::TRAVA, $this->escritorio->getId()]);
        try {
            $ocupada = $this->conciliar();
            self::assertSame(0, $ocupada['pixEncerrados']);
            self::assertSame([], $this->gateway->canceladas);
            self::assertSame(SituacaoDaAssinatura::Aguardando, $this->situacao($inicio['id']));
        } finally {
            $outra->executeStatement('SELECT pg_advisory_unlock(?, ?)', [IniciarAssinaturaUseCase::TRAVA, $this->escritorio->getId()]);
            $outra->close();
        }

        self::assertSame(1, $this->conciliar()['pixEncerrados']);
        self::assertSame(SituacaoDaAssinatura::Cancelada, $this->situacao($inicio['id']));
    }

    private function autorizarLocalmente(int $pedidoId): void
    {
        static::getContainer()->get(Connection::class)->executeStatement("UPDATE contribua_assinatura SET autorizacao_pix = 'ativa' WHERE id = ?", [$pedidoId]);
        $this->em->clear();
    }

    /** O banco do pagador autorizou, mas a primeira cobrança segue sem pagamento (o Asaas ainda diz "aguardando"). */
    private function autorizarNoGateway(): void
    {
        $atual = $this->gateway->assinaturas['sub_pix_1'];
        $this->gateway->assinaturas['sub_pix_1'] = new SituacaoNoGateway('sub_pix_1', SituacaoDaAssinatura::Aguardando, null, $atual->referencia, $atual->idDoCliente, $atual->valorCentavos, autorizacaoPix: AutorizacaoDoPix::Ativa);
    }

    /** A conciliação roda no console, sem escritório logado: o filtro de tenant do navegador é desligado. */
    /** @return array{avisos: int, reconsultadas: int, falhas: int, escritorios: int, pixEncerrados: int} */
    private function conciliar(): array
    {
        if ($this->em->getFilters()->isEnabled('tenant')) {
            $this->em->getFilters()->disable('tenant');
        }

        return static::getContainer()->get(ConciliarAssinaturasUseCase::class)->executar(new \DateTimeImmutable());
    }

    /** Outro escritório com um Pix aguardando, criado há `$minutos` minutos; devolve o id do pedido. */
    private function escritorioComPix(int $minutos): int
    {
        $tenant = $this->tenant();
        $this->liberarOpcoes($tenant);
        $this->logarComTenant($this->client, $this->pessoa($tenant), $tenant);
        $resposta = $this->post('/contribua/assinatura', ['plano' => 'essencial', 'forma' => 'pix', 'documento' => self::DOCUMENTO]);
        self::assertTrue($resposta['ok'], json_encode($resposta) ?: '');
        $this->envelhecer($resposta['id'], $minutos);

        return $resposta['id'];
    }

    /** @return array<string, mixed> */
    private function assinarPorPix(): array
    {
        $this->logarComTenant($this->client, $this->primario, $this->escritorio);

        return $this->post('/contribua/assinatura', ['plano' => 'essencial', 'forma' => 'pix', 'documento' => self::DOCUMENTO]);
    }

    /** @return array<string, mixed> */
    private function encerrar(int $id): array
    {
        $this->logarComTenant($this->client, $this->primario, $this->escritorio);

        return $this->post('/contribua/assinatura/' . $id . '/pix/encerrar');
    }

    /**
     * @param array<string, mixed> $campos
     *
     * @return array<string, mixed>
     */
    private function post(string $url, array $campos = []): array
    {
        $this->client->request('POST', $url, $campos + ['_token' => self::TOKEN], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    /** Recua `criada_em`: o prazo do Pix sai dela. */
    private function envelhecer(int $pedidoId, int $minutos): void
    {
        static::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE contribua_assinatura SET criada_em = ? WHERE id = ?',
            [(new \DateTimeImmutable('-' . $minutos . ' minutes'))->format('Y-m-d H:i:s'), $pedidoId],
        );
        $this->em->clear();
    }

    private function situacao(int $pedidoId): SituacaoDaAssinatura
    {
        $this->em->clear();

        return $this->em->find(AssinaturaDeEspaco::class, $pedidoId)?->getSituacao() ?? throw new \LogicException('Pedido sumiu.');
    }

    private function contarAssinaturas(): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM contribua_assinatura WHERE tenant_id = ?', [$this->escritorio->getId()]);
    }

    private function planoDoEscritorio(): string
    {
        $this->em->clear();
        $espaco = static::getContainer()->get(\App\Contribua\Repository\EspacoDoEscritorioRepository::class)->doTenant((int) $this->escritorio->getId());

        return $espaco === null ? 'free' : $espaco->getPlano()->getCodigo();
    }

    private function plano(string $codigo): \App\Contribua\Entity\Plano
    {
        return static::getContainer()->get(PlanoRepository::class)->findOneBy(['codigo' => $codigo]) ?? throw new \LogicException('Plano ' . $codigo . ' não existe.');
    }

    private function liberarOpcoes(Tenant $escritorio): void
    {
        $espaco = new EspacoDoEscritorio($escritorio, static::getContainer()->get(PlanoRepository::class)->free());
        $espaco->liberarOpcoes(OrigemDaLiberacao::Master, new \DateTimeImmutable());
        $this->em->persist($espaco);
        $this->em->flush();
    }

    private function tenant(): Tenant
    {
        $tenant = new Tenant();
        $tenant->setName('Escritório PIX prazo ' . uniqid());
        $this->em->persist($tenant);
        $this->em->flush();

        return $tenant;
    }

    private function pessoa(Tenant $escritorio, bool $primario = true): User
    {
        $user = new User();
        $user->setEmail('pixprazo_' . uniqid() . '@test.com');
        $user->setFullName('Pessoa Pix Prazo');
        $user->setRoles(['ROLE_USER']);
        $user->setIsActive(true);
        $user->setPassword('x');
        $this->em->persist($user);

        $papel = new TenantRole();
        $papel->setTenant($escritorio);
        $papel->setName(($primario ? 'Primário ' : 'Equipe ') . uniqid());
        $papel->setIsSystem($primario);
        $this->em->persist($papel);

        $vinculo = new UserTenant($user, $escritorio);
        $vinculo->setTenantRole($papel);
        $this->em->persist($vinculo);
        $this->em->flush();

        return $user;
    }

    private function instalarCsrfStorage(): void
    {
        $storage = new class () implements ClearableTokenStorageInterface {
            public function getToken(string $tokenId): string
            {
                return 'TOKEN_' . $tokenId;
            }

            public function setToken(string $tokenId, string $token): void
            {
            }

            public function removeToken(string $tokenId): ?string
            {
                return null;
            }

            public function hasToken(string $tokenId): bool
            {
                return true;
            }

            public function clear(): void
            {
            }
        };

        static::getContainer()->set('security.csrf.token_storage', $storage);
    }
}
