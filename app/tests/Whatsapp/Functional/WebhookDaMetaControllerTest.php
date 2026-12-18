<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Functional;

use App\Tests\Whatsapp\Apoio\AvisoDaMeta;
use App\Whatsapp\Controller\WebhookDaMetaController;
use App\Whatsapp\Message\ProcessarAvisoDaMeta;
use App\Whatsapp\Webhook\AssinaturaDaMeta;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * O endereço público que a Meta chama (spec whatsapp-api-oficial-1812.md, seção 3.1): verificação do cadastro,
 * assinatura sobre o corpo bruto antes de qualquer leitura, e 200 na hora com o corpo na fila `whatsapp`.
 */
#[CoversClass(WebhookDaMetaController::class)]
final class WebhookDaMetaControllerTest extends WebTestCase
{
    private const URL = '/api/webhooks/whatsapp-meta';
    private const SEGREDO = 'segredo-do-app-de-teste';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        static::getContainer()->set(AssinaturaDaMeta::class, new AssinaturaDaMeta(self::SEGREDO, 'token-de-verificacao'));
    }

    #[TestDox('GET de verificação: devolve o desafio só com o token certo')]
    public function testVerificacaoDoCadastro(): void
    {
        $this->client->request('GET', self::URL . '?hub.mode=subscribe&hub.verify_token=token-de-verificacao&hub.challenge=1158201444');
        self::assertResponseStatusCodeSame(200);
        self::assertSame('1158201444', $this->client->getResponse()->getContent());

        $this->client->request('GET', self::URL . '?hub.mode=subscribe&hub.verify_token=errado&hub.challenge=1158201444');
        self::assertResponseStatusCodeSame(403);
        self::assertSame('', $this->client->getResponse()->getContent());
    }

    #[TestDox('GET de verificação: acima de 10 por minuto do mesmo IP, 429 sem conferir o token')]
    public function testVerificacaoTemLimite(): void
    {
        // No teste o cache dos limitadores é um array que zera a cada pedido; aqui a cota guardada fica viva entre eles.
        static::getContainer()->set('limiter.webhook_whatsapp_verificacao', new RateLimiterFactory(
            ['id' => 'webhook_whatsapp_verificacao', 'policy' => 'sliding_window', 'limit' => 10, 'interval' => '1 minute'],
            new InMemoryStorage(),
        ));
        for ($i = 1; $i <= 10; ++$i) {
            $this->client->request('GET', self::URL . '?hub.mode=subscribe&hub.verify_token=chute-' . $i . '&hub.challenge=1');
            self::assertResponseStatusCodeSame(403);
        }

        $this->client->request('GET', self::URL . '?hub.mode=subscribe&hub.verify_token=token-de-verificacao&hub.challenge=1');
        self::assertResponseStatusCodeSame(429);
        self::assertSame('', $this->client->getResponse()->getContent());

        $this->client->request('GET', self::URL . '?hub.mode=subscribe&hub.verify_token=token-de-verificacao&hub.challenge=7', [], [], ['REMOTE_ADDR' => '203.0.113.9']);
        self::assertResponseStatusCodeSame(200, 'outro IP tem a própria cota');
    }

    #[TestDox('o limitador do GET de verificação está configurado com 10 por minuto')]
    public function testLimiteConfigurado(): void
    {
        $fabrica = static::getContainer()->get('limiter.webhook_whatsapp_verificacao');
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $fabrica);
        $limite = $fabrica->create('198.51.100.1');

        self::assertTrue($limite->consume(10)->isAccepted());
        self::assertFalse($limite->consume()->isAccepted());
    }

    #[TestDox('POST com assinatura certa: 200 e o corpo bruto, byte a byte, na fila whatsapp')]
    public function testAssinaturaCertaEnfileira(): void
    {
        $corpo = AvisoDaMeta::corpo([AvisoDaMeta::entrada('WABA1', 'PN1', [AvisoDaMeta::texto('wamid.A', '5561999998888', 'Olá')])]);

        $this->postar($corpo, 'sha256=' . hash_hmac('sha256', $corpo, self::SEGREDO));

        self::assertResponseStatusCodeSame(200);
        $enviadas = $this->fila()->getSent();
        self::assertCount(1, $enviadas);
        $mensagem = $enviadas[0]->getMessage();
        self::assertInstanceOf(ProcessarAvisoDaMeta::class, $mensagem);
        self::assertSame($corpo, $mensagem->corpo);
    }

    #[TestDox('POST com assinatura errada, ausente ou de outro corpo: 401 sem corpo e nada na fila')]
    public function testAssinaturaErradaRecusa(): void
    {
        $corpo = AvisoDaMeta::corpo([AvisoDaMeta::entrada('WABA1', 'PN1', [AvisoDaMeta::texto('wamid.A', '5561999998888', 'Olá')])]);

        $this->postar($corpo, 'sha256=' . hash_hmac('sha256', $corpo, 'outro-segredo'));
        self::assertResponseStatusCodeSame(401);
        self::assertSame('', $this->client->getResponse()->getContent());

        $this->postar($corpo, null);
        self::assertResponseStatusCodeSame(401);

        $this->postar($corpo . "\n", 'sha256=' . hash_hmac('sha256', $corpo, self::SEGREDO));
        self::assertResponseStatusCodeSame(401);

        self::assertSame([], $this->fila()->getSent());
    }

    private function postar(string $corpo, ?string $assinatura): void
    {
        $cabecalhos = ['CONTENT_TYPE' => 'application/json'];
        if (null !== $assinatura) {
            $cabecalhos['HTTP_X_HUB_SIGNATURE_256'] = $assinatura;
        }
        $this->client->request('POST', self::URL, [], [], $cabecalhos, $corpo);
    }

    private function fila(): InMemoryTransport
    {
        $fila = static::getContainer()->get('messenger.transport.whatsapp');
        self::assertInstanceOf(InMemoryTransport::class, $fila);

        return $fila;
    }
}
