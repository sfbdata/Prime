<?php

declare(strict_types=1);

namespace App\Tests\Contribua\Functional;

use App\Contribua\Controller\AssinaturaDeEspacoController;
use App\Contribua\DTO\InicioDaAssinatura;
use App\Contribua\DTO\Solicitante;
use App\Contribua\Entity\AssinaturaDeEspaco;
use App\Contribua\Entity\EspacoDoEscritorio;
use App\Contribua\Enum\FormaDePagamentoDoEspaco;
use App\Contribua\Enum\OrigemDaLiberacao;
use App\Contribua\Gateway\AutorizacaoDoPix;
use App\Contribua\Gateway\AvisoDoGateway;
use App\Contribua\Gateway\GatewayDeAssinatura;
use App\Contribua\Gateway\GatewaysDeAssinatura;
use App\Contribua\Gateway\InicioDoCheckout;
use App\Contribua\Gateway\PedidoDeCheckout;
use App\Contribua\Gateway\PixRecorrenteIndisponivel;
use App\Contribua\Gateway\SituacaoDaAssinatura;
use App\Contribua\Gateway\SituacaoNoGateway;
use App\Contribua\Repository\AssinaturaDeEspacoRepository;
use App\Contribua\Repository\ConfiguracaoDePagamentoRepository;
use App\Contribua\Repository\ConfiguracaoDoEspacoRepository;
use App\Contribua\Repository\EspacoDoEscritorioRepository;
use App\Contribua\Repository\PlanoRepository;
use App\Contribua\Service\AtualizacaoDaAssinatura;
use App\Contribua\Service\AvisoAoMaster;
use App\Contribua\Service\EncerramentoDoPix;
use App\Contribua\Service\LiberacaoDasOpcoesDeEspaco;
use App\Contribua\Service\PrazoDoPix;
use App\Contribua\Service\SituacaoDoEspaco;
use App\Contribua\UseCase\AmpliarEspacoAutomaticamenteUseCase;
use App\Contribua\UseCase\DefinirAmpliacaoAutomaticaUseCase;
use App\Contribua\UseCase\IniciarAssinaturaUseCase;
use App\Contribua\UseCase\MontarPagamentoDoContribuaUseCase;
use App\Contribua\UseCase\VerQrDoPixUseCase;
use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Tests\Contribua\Doubles\GatewayFalso;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;

/**
 * Pix recorrente na assinatura de espaço (spec contribua-pix-automatico-m12-1, PR 2): a escolha da forma no checkout,
 * a trava da chave do Master e do gateway, o pedido ligado ao gateway com o QR, a reabertura do QR por escritório e a
 * tela. O cartão segue coberto por AssinaturaDeEspacoFluxoTest, sem alteração de expectativa.
 */
#[CoversClass(IniciarAssinaturaUseCase::class)]
#[CoversClass(VerQrDoPixUseCase::class)]
#[CoversClass(AssinaturaDeEspacoController::class)]
#[CoversClass(InicioDaAssinatura::class)]
final class AssinaturaDeEspacoPorPixTest extends JusPrimeWebTestCase
{
    private const TOKEN = 'TOKEN_contribua';
    private const DOCUMENTO = '123.456.789-09';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private GatewayFalso $gateway;
    private Tenant $escritorio;
    private User $primario;
    private User $master;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->instalarCsrfStorage();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->gateway = static::getContainer()->get(GatewayFalso::class);
        $this->escritorio = $this->tenant();
        $this->primario = $this->pessoa($this->escritorio, true);
        $this->master = $this->pessoa($this->escritorio, false, ['ROLE_SUPER_ADMIN']);
        $config = static::getContainer()->get(ConfiguracaoDePagamentoRepository::class)->atual();
        $config->configurar('falso', null, [], 7);
        $this->liberarOpcoes($this->escritorio);
        $this->em->persist($config);
        $this->em->flush();
    }

    #[TestDox('Pix: grava o pedido Pix ligado ao gateway e devolve {modo, id, qr}; o gateway recebe o CPF e a referência do pedido')]
    public function testPixFeliz(): void
    {
        $resposta = $this->assinarPorPix();

        self::assertResponseIsSuccessful();
        self::assertTrue($resposta['ok'], json_encode($resposta) ?: '');
        self::assertSame('pix', $resposta['modo']);
        self::assertSame(['copiaECola' => '00020126580014br.gov.bcb.pix-falso', 'imagem' => 'iVBORw0KGgo=', 'expiraEm' => null], $resposta['qr']);
        $pedido = $this->pedido();
        self::assertSame((int) $pedido->getId(), $resposta['id']);
        self::assertSame(FormaDePagamentoDoEspaco::Pix, $pedido->getFormaDePagamento());
        self::assertSame(SituacaoDaAssinatura::Aguardando, $pedido->getSituacao());
        self::assertSame(1990, $pedido->getValorCentavos());
        self::assertSame('sub_pix_1', $pedido->getIdDaAssinatura());
        self::assertSame('cus_pix_falso', $pedido->getIdDoCliente());
        self::assertNotNull($this->gateway->ultimoPedidoPix);
        self::assertSame('12345678909', $this->gateway->ultimoPedidoPix->pagador->documento);
        self::assertSame($pedido->referencia(), $this->gateway->ultimoPedidoPix->referencia);
        self::assertNull($this->gateway->ultimoPedido, 'o caminho do cartão (iniciar) não é chamado no Pix');
        self::assertSame('free', $this->planoDoEscritorio(), 'o espaço só vale quando o pagamento confirma');
    }

    #[TestDox('Pix: o CNPJ de 14 dígitos também vale; com máscara ou sem')]
    public function testPixComCnpj(): void
    {
        $resposta = $this->assinarPorPix('11.222.333/0001-81');

        self::assertTrue($resposta['ok'], json_encode($resposta) ?: '');
        self::assertSame('11222333000181', $this->gateway->ultimoPedidoPix?->pagador->documento);
    }

    #[TestDox('Pix com a chave do Master desligada: 422 "O Pix recorrente não está disponível." e nada é gravado nem enviado')]
    public function testChaveDesligada(): void
    {
        $this->chavePix(false);

        $resposta = $this->assinarPorPix();

        self::assertResponseStatusCodeSame(422);
        self::assertSame('O Pix recorrente não está disponível.', $resposta['erro']);
        self::assertSame(0, $this->contarAssinaturas());
        self::assertNull($this->gateway->ultimoPedidoPix);
    }

    #[TestDox('Pix com gateway que não assina por Pix: "O Pix recorrente não está disponível."')]
    public function testGatewaySemPix(): void
    {
        $semPix = $this->gatewaySemPix();

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('O Pix recorrente não está disponível.');
        try {
            $this->iniciarCom($semPix)->executar($this->solicitante(), 'essencial', self::DOCUMENTO, null, 1, 'pix');
        } finally {
            self::assertSame(0, $this->contarAssinaturas());
        }
    }

    #[TestDox('Pix sem CPF/CNPJ válido (vazio, 10 ou 12 dígitos): "Informe o CPF ou CNPJ do pagador." e nada é gravado')]
    public function testDocumentoInvalido(): void
    {
        $this->logarComTenant($this->client, $this->primario, $this->escritorio);
        foreach (['', '1234567890', '123456789012', 'abc'] as $documento) {
            $resposta = $this->post('/contribua/assinatura', ['plano' => 'essencial', 'forma' => 'pix', 'documento' => $documento]);
            self::assertResponseStatusCodeSame(422, 'documento: ' . $documento);
            self::assertSame('Informe o CPF ou CNPJ do pagador.', $resposta['erro']);
        }
        self::assertSame(0, $this->contarAssinaturas());
    }

    #[TestDox('CNPJ com letras (formato novo), no Pix e no cartão: recusa com mensagem clara, sem chamar o gateway e sem gravar nada')]
    public function testCnpjComLetrasERecusado(): void
    {
        $this->logarComTenant($this->client, $this->primario, $this->escritorio);
        foreach (['pix', 'cartao'] as $forma) {
            foreach (['12.ABC.345/01DE-35', '12abc34501de35'] as $documento) {
                $resposta = $this->post('/contribua/assinatura', ['plano' => 'essencial', 'forma' => $forma, 'documento' => $documento]);
                self::assertResponseStatusCodeSame(422, $forma . ' ' . $documento);
                self::assertSame('O pagamento ainda não aceita CNPJ com letras. Use o CPF do responsável pelo escritório.', $resposta['erro']);
            }
        }
        self::assertNull($this->gateway->ultimoPedidoPix, 'o gateway não foi chamado');
        self::assertSame(0, $this->contarAssinaturas());
    }

    #[TestDox('Pix com CPF ou CNPJ de dígito verificador errado: "CPF ou CNPJ inválido. Confira os números." e nada é gravado')]
    public function testDocumentoComDigitoErrado(): void
    {
        $this->logarComTenant($this->client, $this->primario, $this->escritorio);
        foreach (['123.456.789-10', '12345678908', '11.222.333/0001-82', '11111111111'] as $documento) {
            $resposta = $this->post('/contribua/assinatura', ['plano' => 'essencial', 'forma' => 'pix', 'documento' => $documento]);
            self::assertResponseStatusCodeSame(422, 'documento: ' . $documento);
            self::assertSame('CPF ou CNPJ inválido. Confira os números.', $resposta['erro']);
        }
        self::assertSame(0, $this->contarAssinaturas());
    }

    #[TestDox('Pix: só o primário assina, como no cartão')]
    public function testSoOPrimario(): void
    {
        $secundario = $this->pessoa($this->escritorio, false);
        $this->logarComTenant($this->client, $secundario, $this->escritorio);

        $resposta = $this->post('/contribua/assinatura', ['plano' => 'essencial', 'forma' => 'pix', 'documento' => self::DOCUMENTO]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Quem amplia o espaço é o usuário primário do escritório.', $resposta['erro']);
        self::assertSame(0, $this->contarAssinaturas());
    }

    #[TestDox('Forma desconhecida é recusada; sem o campo, é cartão (o que a tela antiga manda)')]
    public function testFormaDesconhecida(): void
    {
        $this->logarComTenant($this->client, $this->primario, $this->escritorio);

        $resposta = $this->post('/contribua/assinatura', ['plano' => 'essencial', 'forma' => 'boleto', 'documento' => self::DOCUMENTO]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Escolha a forma de pagamento: Pix recorrente ou cartão.', $resposta['erro']);

        $cartao = $this->post('/contribua/assinatura', ['plano' => 'essencial']);
        self::assertTrue($cartao['ok'], json_encode($cartao) ?: '');
        self::assertSame('redirecionar', $cartao['modo']);
        self::assertSame(FormaDePagamentoDoEspaco::Cartao, $this->pedido()->getFormaDePagamento());
    }

    #[TestDox('Cartão inalterado: forma=cartao explícita faz o mesmo caminho de antes (gateway.iniciar, sem assinatura ligada)')]
    public function testCartaoInalterado(): void
    {
        $this->logarComTenant($this->client, $this->primario, $this->escritorio);

        $resposta = $this->post('/contribua/assinatura', ['plano' => 'essencial', 'forma' => 'cartao']);

        self::assertTrue($resposta['ok'], json_encode($resposta) ?: '');
        self::assertSame('redirecionar', $resposta['modo']);
        self::assertStringStartsWith('https://gateway.falso/checkout/', (string) $resposta['url']);
        self::assertArrayHasKey('pedido', $resposta);
        self::assertNotNull($this->gateway->ultimoPedido);
        self::assertNull($this->gateway->ultimoPedidoPix);
        self::assertNull($this->pedido()->getIdDaAssinatura());
    }

    #[TestDox('Pix indisponível no gateway: o pedido sai, 422 com a mensagem; sem assinatura solta, sem aviso ao Master')]
    public function testPixIndisponivelRemoveOPedido(): void
    {
        $this->gateway->pixRecorrenteIndisponivel = true;
        $avisosAntes = $this->avisosAoMaster();

        $resposta = $this->assinarPorPix();

        self::assertResponseStatusCodeSame(422);
        self::assertSame('O Pix recorrente está indisponível no momento. Use o cartão.', $resposta['erro']);
        self::assertSame(0, $this->contarAssinaturas(), 'o pedido some, como na falha do gateway no cartão');
        self::assertSame($avisosAntes, $this->avisosAoMaster());
    }

    #[TestDox('Assinatura criada fora do Pix e não apagada: log crítico com o id e aviso ao Master para cancelar no gateway')]
    public function testAssinaturaNaoApagadaLogaEAvisa(): void
    {
        $logger = new class () extends \Psr\Log\AbstractLogger {
            /** @var list<array{string, string, array<mixed>}> */
            public array $registros = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->registros[] = [(string) $level, (string) $message, $context];
            }
        };
        $gateway = new class () implements GatewayDeAssinatura, \App\Contribua\Gateway\AssinaPorPix {
            public function codigo(): string
            {
                return 'falso';
            }

            public function iniciar(PedidoDeCheckout $pedido): InicioDoCheckout
            {
                throw new \LogicException('Fora deste teste.');
            }

            public function assinarComToken(PedidoDeCheckout $pedido, string $tokenDoCartao): SituacaoNoGateway
            {
                throw new \LogicException('Fora deste teste.');
            }

            public function consultar(string $idDaAssinatura): SituacaoNoGateway
            {
                throw new \LogicException('Fora deste teste.');
            }

            public function interpretarAviso(array $cabecalhos, string $corpo): ?AvisoDoGateway
            {
                return null;
            }

            public function cancelar(string $idDaAssinatura): void
            {
            }

            public function alterarValor(string $idDaAssinatura, int $valorCentavos): void
            {
            }

            public function assinarPorPix(PedidoDeCheckout $pedido): \App\Contribua\Gateway\AssinaturaPorPix
            {
                throw new PixRecorrenteIndisponivel('sandbox', 'sub_presa_no_boleto');
            }

            public function qrDoPix(string $idDaAssinatura): ?\App\Contribua\Gateway\QrDoPix
            {
                return null;
            }
        };
        $this->logarComTenant($this->client, $this->primario, $this->escritorio);

        try {
            $this->iniciarCom($gateway, $logger)->executar($this->solicitante(), 'essencial', self::DOCUMENTO, null, 1, 'pix');
            self::fail('devia recusar com o Pix indisponível');
        } catch (\DomainException $recusa) {
            self::assertSame('O Pix recorrente está indisponível no momento. Use o cartão.', $recusa->getMessage(), 'o detalhe interno não vai à tela');
        }

        self::assertSame(0, $this->contarAssinaturas());
        $criticos = array_values(array_filter($logger->registros, static fn (array $r): bool => $r[0] === 'critical'));
        self::assertCount(1, $criticos);
        self::assertSame('sub_presa_no_boleto', $criticos[0][2]['assinatura']);
        $titulo = 'Assinatura criada fora do Pix e não apagada: ' . $this->escritorio->getName() . ', sub_presa_no_boleto (falso)';
        self::assertSame(1, $this->avisosAoMasterComTitulo($titulo), 'o Master é avisado para cancelar no painel do gateway');
    }

    #[TestDox('Gateway fora do ar no Pix: o pedido sai e a tela vê a mensagem padrão do gateway')]
    public function testGatewayForaDoAr(): void
    {
        $this->gateway->foraDoAr = true;

        $resposta = $this->assinarPorPix();

        self::assertResponseStatusCodeSame(422);
        self::assertSame(IniciarAssinaturaUseCase::FALHA_NO_GATEWAY, $resposta['erro']);
        self::assertSame(0, $this->contarAssinaturas());
    }

    #[TestDox('Repetir o Pix (mesmo plano e valor) reaproveita o pedido aguardando e devolve o QR atual, sem segunda assinatura')]
    public function testReaproveitaPedidoAberto(): void
    {
        $primeira = $this->assinarPorPix();
        $segunda = $this->assinarPorPix();

        self::assertTrue($segunda['ok'], json_encode($segunda) ?: '');
        self::assertSame($primeira['id'], $segunda['id']);
        self::assertSame('pix', $segunda['modo']);
        self::assertSame($primeira['qr'], $segunda['qr']);
        self::assertSame(1, $this->contarAssinaturas());
        self::assertCount(1, $this->gateway->assinaturas, 'o gateway só recebeu uma assinatura');
    }

    #[TestDox('Pedido Pix que não chegou a ser ligado no gateway não é reaproveitado pelo cartão: o cartão cria o próprio pedido')]
    public function testCartaoNaoReaproveitaPixOrfao(): void
    {
        $plano = $this->plano('essencial');
        $orfao = new AssinaturaDeEspaco($this->escritorio, $plano, 'falso', $plano->getPrecoCentavos(), $this->primario, 1, FormaDePagamentoDoEspaco::Pix);
        $this->em->persist($orfao);
        $this->em->flush();
        $this->logarComTenant($this->client, $this->primario, $this->escritorio);

        $resposta = $this->post('/contribua/assinatura', ['plano' => 'essencial']);

        self::assertTrue($resposta['ok'], json_encode($resposta) ?: '');
        self::assertSame('redirecionar', $resposta['modo']);
        self::assertNotSame($orfao->getId(), $resposta['pedido']);
        self::assertSame(2, $this->contarAssinaturas());
        $this->em->clear();
        $pedidoDoCartao = $this->em->find(AssinaturaDeEspaco::class, $resposta['pedido']);
        self::assertSame(FormaDePagamentoDoEspaco::Cartao, $pedidoDoCartao?->getFormaDePagamento());
    }

    #[TestDox('Q5: Pix aguardando sem pagamento e pedido de outro plano: cancela no gateway, o pedido antigo vira Cancelada e o novo segue')]
    public function testOutroPlanoComPixAguardandoTroca(): void
    {
        $primeira = $this->assinarPorPix();

        $resposta = $this->assinarPorPix(self::DOCUMENTO, 'profissional');

        self::assertTrue($resposta['ok'], json_encode($resposta) ?: '');
        self::assertNotSame($primeira['id'], $resposta['id']);
        self::assertSame(['sub_pix_1'], $this->gateway->canceladas);
        self::assertSame(2, $this->contarAssinaturas());
        $this->em->clear();
        self::assertSame(SituacaoDaAssinatura::Cancelada, $this->em->find(AssinaturaDeEspaco::class, $primeira['id'])?->getSituacao());
        self::assertSame(SituacaoDaAssinatura::Aguardando, $this->em->find(AssinaturaDeEspaco::class, $resposta['id'])?->getSituacao());
    }

    #[TestDox('Q5: o cartão depois de um Pix abandonado também troca: cancela o Pix no gateway e cria o pedido de cartão')]
    public function testCartaoDepoisDePixAbandonado(): void
    {
        $pix = $this->assinarPorPix();

        $resposta = $this->post('/contribua/assinatura', ['plano' => 'essencial']);

        self::assertTrue($resposta['ok'], json_encode($resposta) ?: '');
        self::assertSame('redirecionar', $resposta['modo']);
        self::assertSame(['sub_pix_1'], $this->gateway->canceladas);
        $this->em->clear();
        self::assertSame(SituacaoDaAssinatura::Cancelada, $this->em->find(AssinaturaDeEspaco::class, $pix['id'])?->getSituacao());
        self::assertSame(FormaDePagamentoDoEspaco::Cartao, $this->em->find(AssinaturaDeEspaco::class, $resposta['pedido'])?->getFormaDePagamento());
    }

    #[TestDox('Q5: o gateway diz que o Pix já foi pago: aplica, barra com JA_ASSINA e não cancela nada')]
    public function testPixPagoNaoCancela(): void
    {
        $pix = $this->assinarPorPix();
        $this->gateway->marcarComoPaga('sub_pix_1', new \DateTimeImmutable('+1 month'));

        $resposta = $this->assinarPorPix(self::DOCUMENTO, 'profissional');

        self::assertResponseStatusCodeSame(422);
        self::assertSame(IniciarAssinaturaUseCase::JA_ASSINA, $resposta['erro']);
        self::assertSame([], $this->gateway->canceladas);
        self::assertSame(1, $this->contarAssinaturas());
        $this->em->clear();
        self::assertSame(SituacaoDaAssinatura::Ativa, $this->em->find(AssinaturaDeEspaco::class, $pix['id'])?->getSituacao());
    }

    #[TestDox('Q5: o cancelamento no gateway falha: 422 com a mensagem clara, nenhum pedido novo e o Pix antigo segue Aguardando')]
    public function testCancelamentoFalhaNaoCriaPedido(): void
    {
        $pix = $this->assinarPorPix();
        $this->gateway->recusarCancelamento = true;

        $resposta = $this->assinarPorPix(self::DOCUMENTO, 'profissional');

        self::assertResponseStatusCodeSame(422);
        self::assertSame(IniciarAssinaturaUseCase::PIX_ANTERIOR_NAO_CANCELADO, $resposta['erro']);
        self::assertSame(1, $this->contarAssinaturas());
        self::assertCount(1, $this->gateway->assinaturas, 'nenhuma assinatura nova no gateway');
        $this->em->clear();
        self::assertSame(SituacaoDaAssinatura::Aguardando, $this->em->find(AssinaturaDeEspaco::class, $pix['id'])?->getSituacao());
    }

    #[TestDox('Q5: o gateway não responde à consulta: não cancela e não cria o pedido novo')]
    public function testConsultaFalhaNaoCriaPedido(): void
    {
        $this->assinarPorPix();
        $this->gateway->foraDoAr = true;

        $this->post('/contribua/assinatura', ['plano' => 'profissional', 'forma' => 'pix', 'documento' => self::DOCUMENTO]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(1, $this->contarAssinaturas());
        self::assertSame([], $this->gateway->canceladas);
    }

    #[TestDox('Q5, corrida: pagamento entre a consulta e o cancelamento é aplicado depois do DELETE e o pedido novo é barrado com JA_ASSINA')]
    public function testPagamentoDuranteOCancelamento(): void
    {
        $pix = $this->assinarPorPix();
        $this->gateway->pagaNoCancelamento = new \DateTimeImmutable('+1 month');

        $resposta = $this->assinarPorPix(self::DOCUMENTO, 'profissional');

        self::assertResponseStatusCodeSame(422);
        self::assertSame(IniciarAssinaturaUseCase::JA_ASSINA, $resposta['erro']);
        self::assertSame(1, $this->contarAssinaturas());
        $this->em->clear();
        $antigo = $this->em->find(AssinaturaDeEspaco::class, $pix['id']);
        self::assertSame(SituacaoDaAssinatura::Cancelada, $antigo?->getSituacao());
        self::assertNotNull($antigo?->getPagaAte(), 'o mês pago não se perde');
    }

    #[TestDox('Q5, corrida: a leitura depois do DELETE falha: o pedido antigo fica Aguardando e o novo não é criado')]
    public function testLeituraDepoisDoCancelamentoFalha(): void
    {
        $pix = $this->assinarPorPix();
        $this->gateway->caiDepoisDoCancelamento = true;

        $resposta = $this->assinarPorPix(self::DOCUMENTO, 'profissional');

        self::assertResponseStatusCodeSame(422);
        self::assertSame(IniciarAssinaturaUseCase::PIX_ANTERIOR_NAO_CANCELADO, $resposta['erro']);
        self::assertSame(1, $this->contarAssinaturas());
        self::assertCount(1, $this->gateway->assinaturas, 'nenhuma assinatura nova no gateway');
        $this->em->clear();
        self::assertSame(SituacaoDaAssinatura::Aguardando, $this->em->find(AssinaturaDeEspaco::class, $pix['id'])?->getSituacao());
    }

    #[TestDox('Q5, corrida: leitura depois do DELETE falha com o Pix pago; a nova tentativa vê o mês pago e barra com JA_ASSINA')]
    public function testNovaTentativaDepoisDaLeituraFalhaComPixPago(): void
    {
        $pix = $this->assinarPorPix();
        $this->gateway->caiDepoisDoCancelamento = true;
        $this->gateway->pagaNoCancelamento = new \DateTimeImmutable('+1 month');
        $this->assinarPorPix(self::DOCUMENTO, 'profissional');
        self::assertResponseStatusCodeSame(422);

        $this->gateway->caiDepoisDoCancelamento = false;
        $this->gateway->foraDoAr = false;
        $resposta = $this->assinarPorPix(self::DOCUMENTO, 'profissional');

        self::assertResponseStatusCodeSame(422);
        self::assertSame(IniciarAssinaturaUseCase::JA_ASSINA, $resposta['erro']);
        self::assertSame(1, $this->contarAssinaturas());
        self::assertCount(1, $this->gateway->assinaturas, 'nenhuma assinatura nova no gateway');
        $this->em->clear();
        self::assertNotNull($this->em->find(AssinaturaDeEspaco::class, $pix['id'])?->getPagaAte(), 'o mês pago não se perde');
    }

    #[TestDox('Pedido de cartão aguardando (ligado ao gateway) continua barrando com EM_CONFIRMACAO: a troca vale só para o Pix')]
    public function testCartaoAguardandoSegueEmConfirmacao(): void
    {
        $cartao = new AssinaturaDeEspaco($this->escritorio, $this->plano('essencial'), 'falso', 1990, $this->primario);
        $cartao->vincularNoGateway('sub_cartao_1', null);
        $this->em->persist($cartao);
        $this->em->flush();
        $this->logarComTenant($this->client, $this->primario, $this->escritorio);

        $resposta = $this->post('/contribua/assinatura', ['plano' => 'profissional', 'forma' => 'pix', 'documento' => self::DOCUMENTO]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(IniciarAssinaturaUseCase::EM_CONFIRMACAO, $resposta['erro']);
        self::assertSame([], $this->gateway->canceladas);
        self::assertSame(1, $this->contarAssinaturas());
    }

    #[TestDox('GET do QR: o primário do escritório recebe o QR atual do pedido Pix')]
    public function testQrDoProprioEscritorio(): void
    {
        $inicio = $this->assinarPorPix();

        $this->client->request('GET', '/contribua/assinatura/' . $inicio['id'] . '/pix');
        $resposta = (array) json_decode((string) $this->client->getResponse()->getContent(), true);

        self::assertResponseIsSuccessful();
        self::assertTrue($resposta['ok']);
        self::assertSame($inicio['qr'], $resposta['qr']);
    }

    #[TestDox('GET do QR: pedido já pago devolve qr nulo (nenhuma cobrança aberta)')]
    public function testQrDePedidoPago(): void
    {
        $inicio = $this->assinarPorPix();
        $this->gateway->marcarComoPaga('sub_pix_1', new \DateTimeImmutable('+1 month'));

        $this->client->request('GET', '/contribua/assinatura/' . $inicio['id'] . '/pix');
        $resposta = (array) json_decode((string) $this->client->getResponse()->getContent(), true);

        self::assertResponseIsSuccessful();
        self::assertNull($resposta['qr']);
    }

    #[TestDox('GET do QR: outro escritório e pedido de cartão dão 404; id inexistente também; o gateway não é consultado por posse alheia')]
    public function testQrDeOutroEscritorioOuCartao(): void
    {
        $inicio = $this->assinarPorPix();
        // O Pix aguardando prende o cartão (EM_CONFIRMACAO): grava um pedido de cartão direto, só para provar o 404.
        $pedidoDeCartao = new AssinaturaDeEspaco($this->escritorio, $this->plano('essencial'), 'falso', 1990, $this->primario);
        $this->em->persist($pedidoDeCartao);
        $this->em->flush();

        $outro = $this->tenant();
        $this->liberarOpcoes($outro);
        $outroPrimario = $this->pessoa($outro, true);
        $this->em->flush();
        $this->logarComTenant($this->client, $outroPrimario, $outro);

        $this->client->request('GET', '/contribua/assinatura/' . $inicio['id'] . '/pix');
        self::assertResponseStatusCodeSame(404, 'o pedido é de outro escritório');
        self::assertStringNotContainsString('00020126', (string) $this->client->getResponse()->getContent());

        $this->logarComTenant($this->client, $this->primario, $this->escritorio);
        $this->client->request('GET', '/contribua/assinatura/' . $pedidoDeCartao->getId() . '/pix');
        self::assertResponseStatusCodeSame(404, 'pedido de cartão');
        $this->client->request('GET', '/contribua/assinatura/99999999/pix');
        self::assertResponseStatusCodeSame(404, 'inexistente');
    }

    #[TestDox('GET do QR: quem não é primário recebe 422 (mesma regra das outras ações)')]
    public function testQrSoOPrimario(): void
    {
        $inicio = $this->assinarPorPix();
        $secundario = $this->pessoa($this->escritorio, false);
        $this->logarComTenant($this->client, $secundario, $this->escritorio);

        $this->client->request('GET', '/contribua/assinatura/' . $inicio['id'] . '/pix');

        self::assertResponseStatusCodeSame(422);
    }

    #[TestDox('A página expõe o rádio só com a chave ligada e gateway com Pix; desligada, fica a .co-meio de sempre')]
    public function testTelaDoCheckout(): void
    {
        $this->logarComTenant($this->client, $this->primario, $this->escritorio);

        $crawler = $this->client->request('GET', '/contribua');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $crawler->filter('[data-checkout][data-pix="1"]')->count());
        self::assertStringContainsString('/contribua/assinatura/0/pix', (string) $crawler->filter('[data-checkout]')->attr('data-url-pix'));
        self::assertSame(1, $crawler->filter('[data-co-form] > .co-meios[role="radiogroup"][aria-label="Forma de pagamento"]')->count());
        $opcoes = $crawler->filter('.co-meios > [role="radio"]');
        self::assertSame(['pix', 'cartao'], $opcoes->each(static fn ($o): ?string => $o->attr('data-co-meio')), 'o Pix vem primeiro');
        self::assertSame(['false', 'true'], $opcoes->each(static fn ($o): ?string => $o->attr('aria-checked')), 'o cartão abre escolhido');
        self::assertSame(0, $crawler->filter('[data-co-form] > .co-meio')->count(), 'o rádio troca a .co-meio fixa');
        self::assertSame(1, $crawler->filter('.co-meio-op .bi-qr-code')->count());

        $this->chavePix(false);
        $crawler = $this->client->request('GET', '/contribua');
        self::assertSame(0, $crawler->filter('[data-checkout][data-pix]')->count());
        self::assertSame(0, $crawler->filter('.co-meios, [data-co-meio], [data-pix-documento], [data-co-pix-ag]')->count());
        self::assertSame(1, $crawler->filter('[data-co-form] > .co-meio')->count());
        self::assertStringNotContainsString('O Pix recorrente é autorizado no seu banco', (string) $this->client->getResponse()->getContent());
    }

    #[TestDox('Os textos do Pix no HTML: caixa do passo 1, CPF/CNPJ DO PAGADOR, QR com alt, copiar, título, texto, botões e rodapé')]
    public function testTextosDoPix(): void
    {
        $this->logarComTenant($this->client, $this->primario, $this->escritorio);

        $crawler = $this->client->request('GET', '/contribua');
        $html = (string) $this->client->getResponse()->getContent();

        self::assertStringContainsString('Pix recorrente<span>Cobrança mensal por Pix</span>', $html);
        self::assertStringContainsString('Cartão de crédito<span>Cobrança mensal no cartão</span>', $html);
        self::assertStringContainsString('Você autoriza uma única vez no aplicativo do seu banco e a mensalidade passa a ser debitada por Pix todo mês, sem cartão. Para parar, cancele em Meu Perfil ou no próprio banco.', $html);
        self::assertStringContainsString('CPF/CNPJ DO PAGADOR', $html);
        self::assertSame('do titular da conta', $crawler->filter('[data-pix-documento]')->attr('placeholder'));
        self::assertSame('QR do Pix', $crawler->filter('[data-co-pix-qr]')->attr('alt'));
        self::assertStringContainsString('Copiar código Pix', $html);
        self::assertStringContainsString('Autorize no aplicativo do seu banco', $html);
        self::assertStringContainsString('Leia o QR no aplicativo do seu banco: você paga a primeira mensalidade de <span data-co-preco></span> e autoriza as próximas.', $html);
        self::assertStringContainsString('Já autorizei no banco', $html);
        self::assertSame('Voltar', trim($crawler->filter('[data-co-pix-voltar]')->text()));
        self::assertStringContainsString('O Pix recorrente é autorizado no seu banco. O BlueJus não recebe senha nem dados da sua conta.', $html);
        self::assertStringNotContainsString('Demonstração de tela', $html);
        self::assertStringNotContainsString('Enviamos o pedido de autorização', $html);
        // Só com o cartão: selos, o texto "Você digita o cartão..." e a frase dos dados do cartão, marcados para o JS esconder no Pix.
        self::assertSame(1, $crawler->filter('.co-selos[data-co-so="cartao"]')->count());
        self::assertSame(1, $crawler->filter('.co-hospedado[data-co-so="cartao"]')->count());
        self::assertSame(1, $crawler->filter('.co-nota > span[data-co-so="cartao"]')->count());
        self::assertSame(1, $crawler->filter('.co-nota > span[data-co-so="pix"][hidden]')->count());
        self::assertStringContainsString('Pagamento para BlueJus Gestão e Tecnologia LTDA · CNPJ 66.803.163/0001-10.', $crawler->filter('.co-nota')->text());
        self::assertSame('no cartão', $crawler->filter('.co-letras [data-co-letras-meio]')->text());
    }

    /** @return array<string, array{0: ?AutorizacaoDoPix, 1: string}> */
    public static function autorizacoes(): array
    {
        return [
            'criada' => [AutorizacaoDoPix::Criada, 'Aguardando autorização no banco'],
            'ativa' => [AutorizacaoDoPix::Ativa, 'Débito automático ativo'],
            'cancelada' => [AutorizacaoDoPix::Cancelada, 'Autorização cancelada no banco: as cobranças chegam como Pix comum'],
            'recusada' => [AutorizacaoDoPix::Recusada, 'Autorização recusada no banco'],
            'expirada' => [AutorizacaoDoPix::Expirada, 'Autorização expirada'],
            'nula' => [null, 'Aguardando autorização no banco'],
        ];
    }

    #[DataProvider('autorizacoes')]
    #[TestDox('Meu Perfil e Master mostram "Pix recorrente" e o texto simples da autorização no banco')]
    public function testPerfilEMasterMostramAAutorizacao(?AutorizacaoDoPix $autorizacao, string $texto): void
    {
        $inicio = $this->assinarPorPix();
        $pedido = $this->em->find(AssinaturaDeEspaco::class, $inicio['id']);
        $pedido?->aplicar(new SituacaoNoGateway('sub_pix_1', SituacaoDaAssinatura::Aguardando, null, autorizacaoPix: $autorizacao));
        $this->em->flush();

        $perfil = $this->client->request('GET', '/perfil');
        self::assertSame($texto, trim($perfil->filter('[data-assinatura-perfil] [data-assinatura-autorizacao]')->text()));
        self::assertStringContainsString('/mês por Pix recorrente', $perfil->filter('[data-assinatura-perfil] .mp-card-sub')->text());
        self::assertStringNotContainsString('no cartão', $perfil->filter('[data-assinatura-perfil] .mp-card-sub')->text());

        $pagamento = static::getContainer()->get(MontarPagamentoDoContribuaUseCase::class)->executar(new Solicitante($this->master, $this->escritorio, true, false));
        $html = static::getContainer()->get('twig')->render('contribua/_pagamento_master.html.twig', ['pagamento' => $pagamento]);
        $master = new Crawler($html);
        self::assertSame($texto, trim($master->filter('.co-pedido [data-pedido-autorizacao]')->text()));
        self::assertStringContainsString('Pix recorrente', $master->filter('.co-pedido .co-pedido-quem')->text());
    }

    #[TestDox('Assinatura cancelada não mostra a autorização (o débito acabou junto); o cartão não ganha linha de Pix')]
    public function testCanceladaECartaoSemLinhaDePix(): void
    {
        $inicio = $this->assinarPorPix();
        $this->em->find(AssinaturaDeEspaco::class, $inicio['id'])?->cancelar();
        $cartao = new AssinaturaDeEspaco($this->escritorio, $this->plano('essencial'), 'falso', 1990, $this->primario);
        $this->em->persist($cartao);
        $this->em->flush();

        $pagamento = static::getContainer()->get(MontarPagamentoDoContribuaUseCase::class);
        $master = $pagamento->executar(new Solicitante($this->master, $this->escritorio, true, false));
        $porId = array_column((array) $master['master']['pedidos'], null, 'id');
        self::assertTrue($porId[$inicio['id']]['pix']);
        self::assertNull($porId[$inicio['id']]['autorizacao']);
        self::assertFalse($porId[$cartao->getId()]['pix']);
        self::assertNull($porId[$cartao->getId()]['autorizacao']);
        $dados = $pagamento->assinaturaDoEscritorio((int) $this->escritorio->getId());
        self::assertFalse($dados['pix'] ?? true, 'a vigente é a de cartão (Aguardando), não a Pix cancelada');
    }

    #[TestDox('Q3: a ampliação automática de uma assinatura por Pix avisa que a próxima cobrança vem com novo pedido de autorização')]
    public function testAmpliacaoPorPixAvisaDaNovaAutorizacao(): void
    {
        $this->assinarPorPix();
        $this->gateway->marcarComoPaga('sub_pix_1', new \DateTimeImmutable('+1 month'));
        static::getContainer()->get(AtualizacaoDaAssinatura::class)->reconsultar($this->gateway, 'sub_pix_1');

        self::assertSame(AmpliarEspacoAutomaticamenteUseCase::AMPLIOU, $this->ampliarComUso(25));

        [$titulo, $texto] = $this->ultimoAvisoDoPrimario();
        self::assertStringContainsString('Seu espaço passou de 20 GB: dobramos para 40 GB.', $titulo);
        self::assertStringNotContainsString('Pix', $titulo);
        self::assertStringContainsString('Sua assinatura é paga por Pix recorrente. Como o valor mudou, a próxima cobrança chega com um novo pedido de autorização no aplicativo do seu banco.', $texto);
    }

    #[TestDox('Q3: a ampliação automática no cartão avisa como antes, sem o parágrafo do Pix')]
    public function testAmpliacaoNoCartaoSemParagrafoDoPix(): void
    {
        $cartao = new AssinaturaDeEspaco($this->escritorio, $this->plano('essencial'), 'falso', 1990, $this->primario);
        $cartao->vincularNoGateway('sub_cartao_1', null);
        $this->em->persist($cartao);
        $this->em->flush();
        $this->gateway->assinaturas['sub_cartao_1'] = new SituacaoNoGateway('sub_cartao_1', SituacaoDaAssinatura::Ativa, new \DateTimeImmutable('+1 month'), null, null, 1990);
        static::getContainer()->get(AtualizacaoDaAssinatura::class)->reconsultar($this->gateway, 'sub_cartao_1');

        self::assertSame(AmpliarEspacoAutomaticamenteUseCase::AMPLIOU, $this->ampliarComUso(25));

        [$titulo, $texto] = $this->ultimoAvisoDoPrimario();
        self::assertSame($titulo, $texto);
        self::assertStringNotContainsString('Pix', $texto);
    }

    private function ampliarComUso(int $gbUsados): string
    {
        $this->logarComTenant($this->client, $this->primario, $this->escritorio);
        self::assertTrue($this->post('/contribua/espaco/ampliacao-automatica', ['ligada' => '1'])['ok']);
        $this->em->clear();
        $ampliar = static::getContainer()->get(AmpliarEspacoAutomaticamenteUseCase::class);
        $ampliar->reset();

        return $ampliar->executar((int) $this->escritorio->getId(), $gbUsados * 1024 ** 3);
    }

    /** @return array{0: string, 1: string} título e corpo do último aviso de assinatura ao primário */
    private function ultimoAvisoDoPrimario(): array
    {
        $linha = static::getContainer()->get(Connection::class)->fetchAssociative("SELECT titulo, mensagem FROM notificacao WHERE usuario_id = ? AND tipo = 'contribua.assinatura' ORDER BY id DESC LIMIT 1", [$this->primario->getId()]);
        self::assertIsArray($linha);

        return [(string) $linha['titulo'], (string) $linha['mensagem']];
    }

    private function iniciarCom(GatewayDeAssinatura $gateway, ?LoggerInterface $logger = null): IniciarAssinaturaUseCase
    {
        $c = static::getContainer();
        $configuracao = $c->get(ConfiguracaoDePagamentoRepository::class);

        return new IniciarAssinaturaUseCase(
            new GatewaysDeAssinatura([$gateway], $configuracao),
            $c->get(PlanoRepository::class),
            $c->get(SituacaoDoEspaco::class),
            $c->get(AssinaturaDeEspacoRepository::class),
            $configuracao,
            $c->get(UrlGeneratorInterface::class),
            $logger ?? $c->get(LoggerInterface::class),
            $c->get(Connection::class),
            $c->get(LiberacaoDasOpcoesDeEspaco::class),
            $c->get(ConfiguracaoDoEspacoRepository::class),
            $c->get(AvisoAoMaster::class),
            $c->get(AtualizacaoDaAssinatura::class),
            $c->get(DefinirAmpliacaoAutomaticaUseCase::class),
            $c->get(EncerramentoDoPix::class),
            $c->get(PrazoDoPix::class),
        );
    }

    /** Um gateway só de cartão (sem `AssinaPorPix`), com o código do 'falso' que a configuração já escolhe. */
    private function gatewaySemPix(): GatewayDeAssinatura
    {
        return new class () implements GatewayDeAssinatura {
            public function codigo(): string
            {
                return 'falso';
            }

            public function iniciar(PedidoDeCheckout $pedido): InicioDoCheckout
            {
                throw new \LogicException('Fora deste teste.');
            }

            public function assinarComToken(PedidoDeCheckout $pedido, string $tokenDoCartao): SituacaoNoGateway
            {
                throw new \LogicException('Fora deste teste.');
            }

            public function consultar(string $idDaAssinatura): SituacaoNoGateway
            {
                throw new \LogicException('Fora deste teste.');
            }

            public function interpretarAviso(array $cabecalhos, string $corpo): ?AvisoDoGateway
            {
                return null;
            }

            public function cancelar(string $idDaAssinatura): void
            {
            }

            public function alterarValor(string $idDaAssinatura, int $valorCentavos): void
            {
            }
        };
    }

    private function solicitante(): Solicitante
    {
        return new Solicitante($this->primario, $this->escritorio, false, true);
    }

    private function chavePix(bool $ligada): void
    {
        static::getContainer()->get(ConfiguracaoDoEspacoRepository::class)->atual()->definirPixRecorrente($ligada);
        $this->em->flush();
    }

    /** @return array<string, mixed> */
    private function assinarPorPix(string $documento = self::DOCUMENTO, string $plano = 'essencial'): array
    {
        $this->logarComTenant($this->client, $this->primario, $this->escritorio);

        return $this->post('/contribua/assinatura', ['plano' => $plano, 'forma' => 'pix', 'documento' => $documento]);
    }

    /** @return array<string, mixed> */
    private function post(string $url, array $campos): array
    {
        $this->client->request('POST', $url, ['_token' => self::TOKEN] + $campos, [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function pedido(): AssinaturaDeEspaco
    {
        $this->em->clear();
        $lista = static::getContainer()->get(AssinaturaDeEspacoRepository::class)->doTenant((int) $this->escritorio->getId());
        self::assertNotEmpty($lista);

        return $lista[0];
    }

    private function contarAssinaturas(): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM contribua_assinatura WHERE tenant_id = ?', [$this->escritorio->getId()]);
    }

    private function planoDoEscritorio(): string
    {
        $this->em->clear();

        $espaco = static::getContainer()->get(EspacoDoEscritorioRepository::class)->doTenant((int) $this->escritorio->getId());

        return $espaco === null ? 'free' : $espaco->getPlano()->getCodigo();
    }

    private function avisosAoMaster(): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM notificacao WHERE usuario_id = ? AND tipo = ?', [$this->master->getId(), 'contribua.assinatura']);
    }

    private function avisosAoMasterComTitulo(string $inicio): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne(
            'SELECT COUNT(*) FROM notificacao WHERE usuario_id = ? AND tipo = ? AND LEFT(titulo, ?) = ?',
            [$this->master->getId(), 'contribua.assinatura', mb_strlen($inicio), $inicio],
        );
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
        $tenant->setName('Escritório PIX ' . uniqid());
        $this->em->persist($tenant);
        $this->em->flush();

        return $tenant;
    }

    /** @param list<string> $roles */
    private function pessoa(Tenant $escritorio, bool $primario, array $roles = ['ROLE_USER']): User
    {
        $user = new User();
        $user->setEmail('pix_' . uniqid() . '@test.com');
        $user->setFullName('Pessoa Pix');
        $user->setRoles($roles);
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
