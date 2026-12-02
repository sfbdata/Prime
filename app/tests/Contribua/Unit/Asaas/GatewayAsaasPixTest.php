<?php

declare(strict_types=1);

namespace App\Tests\Contribua\Unit\Asaas;

use App\Contribua\Gateway\Asaas\GatewayAsaas;
use App\Contribua\Gateway\AutorizacaoDoPix;
use App\Contribua\Gateway\FalhaNoGateway;
use App\Contribua\Gateway\Pagador;
use App\Contribua\Gateway\PedidoDeCheckout;
use App\Contribua\Gateway\PixRecorrenteIndisponivel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** Pix recorrente (Pix Automático) do Asaas: assinatura por Pix, QR, autorização e avisos. */
#[CoversClass(GatewayAsaas::class)]
final class GatewayAsaasPixTest extends TestCase
{
    private const SUB = ApiAsaasFalsa::ID_DA_ASSINATURA_PIX;
    private const COBRANCA = ApiAsaasFalsa::ID_DA_COBRANCA_PIX;

    #[TestDox('Cria o cliente e a assinatura Pix com o corpo exato e devolve o QR da primeira cobrança')]
    public function testAssinarPorPixCriaClienteEAssinatura(): void
    {
        $api = self::apiQueAssina();

        $resultado = $api->gateway()->assinarPorPix(self::pedido());

        self::assertSame([
            'GET /customers', 'POST /customers', 'GET /subscriptions', 'POST /subscriptions',
            'GET /subscriptions/' . self::SUB . '/payments', 'GET /payments/' . self::COBRANCA . '/pixQrCode',
        ], $api->rotasChamadas());
        self::assertSame(['cpfCnpj' => '12345678000195', 'externalReference' => 'BJ000007'], $api->chamadas[0]['query']);
        self::assertSame(['externalReference' => 'BJ000007-essencial-42'], $api->chamadas[2]['query']);
        self::assertSame([
            'name' => 'Escritório de Teste',
            'cpfCnpj' => '12345678000195',
            'email' => 'financeiro@escritorio.test',
            'externalReference' => 'BJ000007',
            'notificationDisabled' => false,
        ], $api->corpoEnviado('POST /customers'));
        self::assertEquals([
            'customer' => ApiAsaasFalsa::ID_DO_CLIENTE,
            'billingType' => 'PIX',
            'value' => 19.9,
            'cycle' => 'MONTHLY',
            'nextDueDate' => '2026-10-19',
            'description' => 'BlueJus Essencial',
            'externalReference' => 'BJ000007-essencial-42',
            'pixAutomaticAuthorizationMode' => 'OPTIONAL',
        ], $api->corpoEnviado('POST /subscriptions'));
        self::assertSame(self::SUB, $resultado->idDaAssinatura);
        self::assertSame(ApiAsaasFalsa::ID_DO_CLIENTE, $resultado->idDoCliente);
        self::assertNotNull($resultado->qr);
        self::assertSame('00020126580014br.gov.bcb.pix0136teste', $resultado->qr->copiaECola);
        self::assertSame('iVBORw0KGgoAAAANSUhEUgAA', $resultado->qr->imagemBase64);
        self::assertSame('2026-10-20 23:59:59', $resultado->qr->expiraEm?->format('Y-m-d H:i:s'));
    }

    #[TestDox('Reaproveita o cliente existente não apagado e não chama POST /customers')]
    public function testReaproveitaClienteExistente(): void
    {
        $api = self::apiQueAssina([ApiAsaasFalsa::cliente('cus_apagado', true), ApiAsaasFalsa::cliente('cus_vivo')]);

        $api->gateway()->assinarPorPix(self::pedido());

        self::assertNotContains('POST /customers', $api->rotasChamadas());
        self::assertSame('cus_vivo', $api->corpoEnviado('POST /subscriptions')['customer']);
    }

    #[TestDox('Assinatura que o Asaas devolve como BOLETO é apagada e lança PixRecorrenteIndisponivel')]
    public function testTravaDoBoleto(): void
    {
        $api = new ApiAsaasFalsa([
            'GET /customers' => [200, ApiAsaasFalsa::clientes([ApiAsaasFalsa::cliente()])],
            'GET /subscriptions' => [200, ApiAsaasFalsa::assinaturas()],
            'POST /subscriptions' => [200, ApiAsaasFalsa::assinaturaPix('BOLETO')],
            'DELETE /subscriptions/' . self::SUB => [404, ApiAsaasFalsa::naoEncontrado()],
        ]);

        try {
            $api->gateway()->assinarPorPix(self::pedido());
            self::fail('Devia lançar PixRecorrenteIndisponivel.');
        } catch (PixRecorrenteIndisponivel $e) {
            self::assertStringContainsString('BOLETO', $e->getMessage());
        }
        self::assertContains('DELETE /subscriptions/' . self::SUB, $api->rotasChamadas());
        self::assertNotContains('GET /subscriptions/' . self::SUB . '/payments', $api->rotasChamadas());
    }

    #[TestDox('Boleto que não consegue ser apagado: o id sobe na exceção para o Master cancelar no Asaas')]
    public function testTravaDoBoletoSemConseguirApagar(): void
    {
        $api = new ApiAsaasFalsa([
            'GET /customers' => [200, ApiAsaasFalsa::clientes([ApiAsaasFalsa::cliente()])],
            'GET /subscriptions' => [200, ApiAsaasFalsa::assinaturas()],
            'POST /subscriptions' => [200, ApiAsaasFalsa::assinaturaPix('BOLETO')],
            'DELETE /subscriptions/' . self::SUB => [500, ['errors' => [['code' => 'erro']]]],
        ]);

        try {
            $api->gateway()->assinarPorPix(self::pedido());
            self::fail('Devia lançar PixRecorrenteIndisponivel.');
        } catch (PixRecorrenteIndisponivel $e) {
            self::assertSame(self::SUB, $e->assinaturaNaoApagada);
        }
    }

    #[TestDox('O mesmo pedido de novo reaproveita a assinatura Pix viva da referência, sem criar outra')]
    public function testRepeticaoReaproveitaAssinatura(): void
    {
        $api = self::apiQueAssina([ApiAsaasFalsa::cliente()], assinaturas: [ApiAsaasFalsa::assinaturaPix('PIX', 'INACTIVE'), ApiAsaasFalsa::assinaturaPix()]);

        $resultado = $api->gateway()->assinarPorPix(self::pedido());

        self::assertSame(self::SUB, $resultado->idDaAssinatura);
        self::assertNotContains('POST /subscriptions', $api->rotasChamadas());
        self::assertNotNull($resultado->qr);
    }

    #[TestDox('Cliente de outro escritório com o mesmo CPF/CNPJ não é reaproveitado')]
    public function testClienteDeOutroEscritorio(): void
    {
        $outro = array_merge(ApiAsaasFalsa::cliente('cus_outro'), ['externalReference' => 'BJ000099']);
        $api = self::apiQueAssina([$outro]);

        $api->gateway()->assinarPorPix(self::pedido());

        self::assertContains('POST /customers', $api->rotasChamadas());
        self::assertSame(ApiAsaasFalsa::ID_DO_CLIENTE, $api->corpoEnviado('POST /subscriptions')['customer'], 'o cliente novo, não o do outro escritório');
    }

    #[TestDox('Sem documento do pagador lança DomainException antes de chamar o Asaas')]
    public function testDocumentoAusente(): void
    {
        $api = new ApiAsaasFalsa();
        $pedido = self::pedido(new Pagador('Fulano', null, 'f@teste.test'));

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Informe o CPF ou CNPJ do pagador.');
        try {
            $api->gateway()->assinarPorPix($pedido);
        } finally {
            self::assertSame([], $api->chamadas);
        }
    }

    #[TestDox('Assinatura sem cobrança ainda volta com qr nulo')]
    public function testSemCobrancaAindaQrNulo(): void
    {
        $api = self::apiQueAssina(cobrancas: []);

        self::assertNull($api->gateway()->assinarPorPix(self::pedido())->qr);
    }

    #[TestDox('Assinatura criada e QR que falha: devolve a assinatura com qr nulo, sem perder o id')]
    public function testQrQueFalhaNaoPerdeAAssinatura(): void
    {
        $api = new ApiAsaasFalsa([
            'GET /customers' => [200, ApiAsaasFalsa::clientes([])],
            'POST /customers' => [200, ApiAsaasFalsa::cliente()],
            'GET /subscriptions' => [200, ApiAsaasFalsa::assinaturas()],
            'POST /subscriptions' => [200, ApiAsaasFalsa::assinaturaPix()],
            'GET /subscriptions/' . self::SUB . '/payments' => [500, ['errors' => [['code' => 'erro']]]],
        ]);

        $resultado = $api->gateway()->assinarPorPix(self::pedido());

        self::assertSame(self::SUB, $resultado->idDaAssinatura);
        self::assertNull($resultado->qr);
    }

    #[TestDox('O QR é o da cobrança em aberto de vencimento mais antigo; pagas são ignoradas')]
    public function testQrDaCobrancaAbertaMaisAntiga(): void
    {
        $api = new ApiAsaasFalsa([
            'GET /subscriptions/' . self::SUB . '/payments' => [200, ApiAsaasFalsa::cobrancasDaAssinatura([
                ApiAsaasFalsa::cobrancaPix('pay_paga', 'RECEIVED', '2026-09-19'),
                ApiAsaasFalsa::cobrancaPix('pay_nova', 'PENDING', '2026-12-19'),
                ApiAsaasFalsa::cobrancaPix('pay_velha', 'OVERDUE', '2026-11-19'),
            ])],
            'GET /payments/pay_velha/pixQrCode' => [200, ApiAsaasFalsa::pixQrCode(null)],
        ]);

        $qr = $api->gateway()->qrDoPix(self::SUB);

        self::assertNotNull($qr);
        self::assertNull($qr->expiraEm);
        self::assertSame('GET /payments/pay_velha/pixQrCode', $api->rotasChamadas()[1]);
    }

    #[TestDox('Sem cobrança em aberto, ou com a assinatura inexistente (404), o QR é nulo')]
    public function testQrNuloSemCobrancaAberta(): void
    {
        $api = new ApiAsaasFalsa([
            'GET /subscriptions/' . self::SUB . '/payments' => [200, ApiAsaasFalsa::cobrancasDaAssinatura([ApiAsaasFalsa::cobrancaPix('pay_paga', 'RECEIVED')])],
        ]);
        self::assertNull($api->gateway()->qrDoPix(self::SUB));
        self::assertSame(['GET /subscriptions/' . self::SUB . '/payments'], $api->rotasChamadas());

        $apiSem = new ApiAsaasFalsa(['GET /subscriptions/' . self::SUB . '/payments' => [404, ApiAsaasFalsa::naoEncontrado()]]);
        self::assertNull($apiSem->gateway()->qrDoPix(self::SUB));
    }

    /** @return iterable<string, array{string, AutorizacaoDoPix}> */
    public static function statusDeAutorizacao(): iterable
    {
        yield 'CREATED' => ['CREATED', AutorizacaoDoPix::Criada];
        yield 'ACTIVE' => ['ACTIVE', AutorizacaoDoPix::Ativa];
        yield 'CANCELLED' => ['CANCELLED', AutorizacaoDoPix::Cancelada];
        yield 'REFUSED' => ['REFUSED', AutorizacaoDoPix::Recusada];
        yield 'EXPIRED' => ['EXPIRED', AutorizacaoDoPix::Expirada];
    }

    #[DataProvider('statusDeAutorizacao')]
    #[TestDox('Consultar assinatura Pix traz a autorização $status como $esperada')]
    public function testConsultarPixPreencheAutorizacao(string $status, AutorizacaoDoPix $esperada): void
    {
        $api = self::apiDeConsultaPix([ApiAsaasFalsa::autorizacaoPix($status)]);

        $situacao = $api->gateway()->consultar(self::SUB);

        self::assertSame($esperada, $situacao->autorizacaoPix);
        $chamada = array_values(array_filter($api->chamadas, static fn (array $c): bool => $c['caminho'] === '/pix/automatic/authorizations'))[0];
        self::assertSame(['subscriptionId' => self::SUB, 'limit' => '10'], $chamada['query']);
    }

    #[TestDox('Com várias autorizações vale a mais recente')]
    public function testAutorizacaoMaisRecente(): void
    {
        $api = self::apiDeConsultaPix([
            ApiAsaasFalsa::autorizacaoPix('CANCELLED', '2026-10-01 10:00:00'),
            ApiAsaasFalsa::autorizacaoPix('ACTIVE', '2026-10-10 10:00:00'),
        ]);

        self::assertSame(AutorizacaoDoPix::Ativa, $api->gateway()->consultar(self::SUB)->autorizacaoPix);
    }

    #[TestDox('Lista vazia ou status desconhecido deixam autorizacaoPix nula')]
    public function testAutorizacaoVaziaOuDesconhecida(): void
    {
        self::assertNull(self::apiDeConsultaPix([])->gateway()->consultar(self::SUB)->autorizacaoPix);
        self::assertNull(self::apiDeConsultaPix([ApiAsaasFalsa::autorizacaoPix('INVENTADO')])->gateway()->consultar(self::SUB)->autorizacaoPix);
    }

    #[TestDox('Assinatura de cartão não chama /pix/automatic e fica sem autorizacaoPix')]
    public function testCartaoNaoConsultaAutorizacao(): void
    {
        $api = new ApiAsaasFalsa([
            'GET /subscriptions/' . ApiAsaasFalsa::ID_DA_ASSINATURA => [200, ApiAsaasFalsa::assinatura()],
            'GET /subscriptions/' . ApiAsaasFalsa::ID_DA_ASSINATURA . '/payments' => [200, ApiAsaasFalsa::cobrancasDaAssinatura([])],
        ]);

        $situacao = $api->gateway()->consultar(ApiAsaasFalsa::ID_DA_ASSINATURA);

        self::assertNull($situacao->autorizacaoPix);
        self::assertSame([
            'GET /subscriptions/' . ApiAsaasFalsa::ID_DA_ASSINATURA,
            'GET /subscriptions/' . ApiAsaasFalsa::ID_DA_ASSINATURA . '/payments',
        ], $api->rotasChamadas());
    }

    #[TestDox('Falha na consulta das autorizações (403, 500) não impede o consultar: a autorização fica nula')]
    public function testFalhaNaAutorizacaoEhInformativa(): void
    {
        foreach ([403, 500] as $status) {
            $api = new ApiAsaasFalsa([
                'GET /subscriptions/' . self::SUB => [200, ApiAsaasFalsa::assinaturaPix()],
                'GET /subscriptions/' . self::SUB . '/payments' => [200, ApiAsaasFalsa::cobrancasDaAssinatura([])],
                'GET /pix/automatic/authorizations' => [$status, ['errors' => [['code' => 'erro']]]],
            ]);

            $situacao = $api->gateway()->consultar(self::SUB);

            self::assertSame(self::SUB, $situacao->idDaAssinatura);
            self::assertNull($situacao->autorizacaoPix);
        }
    }

    #[TestDox('Gateway fora do ar: assinarPorPix e qrDoPix lançam FalhaNoGateway')]
    public function testForaDoAr(): void
    {
        try {
            ApiAsaasFalsa::gatewayForaDoAr()->assinarPorPix(self::pedido());
            self::fail('Devia lançar FalhaNoGateway.');
        } catch (FalhaNoGateway) {
            self::addToAssertionCount(1);
        }

        $this->expectException(FalhaNoGateway::class);
        ApiAsaasFalsa::gatewayForaDoAr()->qrDoPix(self::SUB);
    }

    /** @return iterable<string, array{string}> */
    public static function eventosDeAutorizacao(): iterable
    {
        foreach (['CREATED', 'ACTIVATED', 'CANCELLED', 'EXPIRED', 'REFUSED'] as $fim) {
            yield $fim => ['PIX_AUTOMATIC_RECURRING_AUTHORIZATION_' . $fim];
        }
    }

    #[DataProvider('eventosDeAutorizacao')]
    #[TestDox('O aviso $evento aponta a assinatura de authorization.subscriptionId')]
    public function testAvisoDeAutorizacaoApontaAssinatura(string $evento): void
    {
        $aviso = (new ApiAsaasFalsa())->gateway()->interpretarAviso(
            ['asaas-access-token' => ApiAsaasFalsa::TOKEN_DO_WEBHOOK],
            ApiAsaasFalsa::avisoDeAutorizacaoPix($evento),
        );

        self::assertNotNull($aviso);
        self::assertSame($evento, $aviso->tipo);
        self::assertSame(self::SUB, $aviso->idDaAssinatura);
    }

    #[TestDox('Aviso de autorização sem subscriptionId é ignorado')]
    public function testAvisoDeAutorizacaoSemAssinatura(): void
    {
        self::assertNull((new ApiAsaasFalsa())->gateway()->interpretarAviso(
            ['asaas-access-token' => ApiAsaasFalsa::TOKEN_DO_WEBHOOK],
            ApiAsaasFalsa::avisoDeAutorizacaoPix('PIX_AUTOMATIC_RECURRING_AUTHORIZATION_ACTIVATED', null),
        ));
    }

    /** @return iterable<string, array{string}> */
    public static function eventosSemUso(): iterable
    {
        foreach ([
            'PIX_AUTOMATIC_RECURRING_PAYMENT_INSTRUCTION_CREATED',
            'PIX_AUTOMATIC_RECURRING_PAYMENT_INSTRUCTION_SCHEDULED',
            'PIX_AUTOMATIC_RECURRING_PAYMENT_INSTRUCTION_REFUSED',
            'PIX_AUTOMATIC_RECURRING_PAYMENT_INSTRUCTION_CANCELLED',
            'PIX_AUTOMATIC_RECURRING_ELIGIBILITY_UPDATED',
        ] as $evento) {
            yield $evento => [$evento];
        }
    }

    #[DataProvider('eventosSemUso')]
    #[TestDox('O aviso $evento é ignorado')]
    public function testInstrucaoEElegibilidadeIgnoradas(string $evento): void
    {
        self::assertNull((new ApiAsaasFalsa())->gateway()->interpretarAviso(
            ['asaas-access-token' => ApiAsaasFalsa::TOKEN_DO_WEBHOOK],
            ApiAsaasFalsa::avisoDePixAutomaticoSemUso($evento),
        ));
    }

    #[TestDox('Cobrança Pix (PAYMENT_RECEIVED) aponta a assinatura por payment.subscription')]
    public function testPagamentoPixApontaAssinatura(): void
    {
        $aviso = (new ApiAsaasFalsa())->gateway()->interpretarAviso(
            ['asaas-access-token' => ApiAsaasFalsa::TOKEN_DO_WEBHOOK],
            ApiAsaasFalsa::avisoDeCobranca('PAYMENT_RECEIVED', self::SUB, ApiAsaasFalsa::ID_DO_CLIENTE),
        );

        self::assertNotNull($aviso);
        self::assertSame(self::SUB, $aviso->idDaAssinatura);
    }

    /**
     * @param list<array<mixed>>      $clientes
     * @param list<array<mixed>>|null $cobrancas
     * @param list<array<mixed>>      $assinaturas
     */
    private static function apiQueAssina(array $clientes = [], ?array $cobrancas = null, array $assinaturas = []): ApiAsaasFalsa
    {
        $rotas = [
            'GET /customers' => [200, ApiAsaasFalsa::clientes($clientes)],
            'POST /customers' => [200, ApiAsaasFalsa::cliente()],
            'GET /subscriptions' => [200, ApiAsaasFalsa::assinaturas($assinaturas)],
            'POST /subscriptions' => [200, ApiAsaasFalsa::assinaturaPix()],
            'GET /subscriptions/' . self::SUB . '/payments' => [200, ApiAsaasFalsa::cobrancasDaAssinatura($cobrancas ?? [ApiAsaasFalsa::cobrancaPix()])],
            'GET /payments/' . self::COBRANCA . '/pixQrCode' => [200, ApiAsaasFalsa::pixQrCode()],
        ];

        return new ApiAsaasFalsa($rotas);
    }

    /** @param list<array<mixed>> $autorizacoes */
    private static function apiDeConsultaPix(array $autorizacoes): ApiAsaasFalsa
    {
        return new ApiAsaasFalsa([
            'GET /subscriptions/' . self::SUB => [200, ApiAsaasFalsa::assinaturaPix()],
            'GET /subscriptions/' . self::SUB . '/payments' => [200, ApiAsaasFalsa::cobrancasDaAssinatura([])],
            'GET /pix/automatic/authorizations' => [200, ApiAsaasFalsa::autorizacoesPix($autorizacoes)],
        ]);
    }

    private static function pedido(?Pagador $pagador = null): PedidoDeCheckout
    {
        return new PedidoDeCheckout(
            'BJ000007-essencial-42',
            7,
            'essencial',
            'Essencial',
            1990,
            $pagador ?? new Pagador('Escritório de Teste', '12345678000195', 'financeiro@escritorio.test'),
            'https://bluejus.com.br/contribua?assinatura=ok',
            'https://bluejus.com.br/contribua#espaco',
        );
    }
}
