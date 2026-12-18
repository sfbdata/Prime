<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Whatsapp\Meta\AcessoAMeta;
use App\Whatsapp\Meta\ClienteDaMetaHttp;
use App\Whatsapp\Meta\FalhaNaMeta;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * As três chamadas do perfil na Graph API (PR 1.2): pedir o nome (A5), trocar a foto pelo Resumable Upload e ler a foto
 * (A20). O token vai só no cabeçalho, nunca na URL.
 */
#[CoversClass(ClienteDaMetaHttp::class)]
final class ClienteDaMetaHttpPerfilTest extends TestCase
{
    private const TOKEN = 'token-falso-de-teste';

    /** @var list<array{metodo: string, url: string, opcoes: array<string, mixed>}> */
    private array $pedidos = [];

    #[TestDox('troca do código: POST com o App Secret e o código no corpo, nunca na URL (o HttpClient loga a URL)')]
    public function testTrocarCodigoSemSegredoNaUrl(): void
    {
        $concedida = $this->cliente([new MockResponse('{"access_token":"' . self::TOKEN . '"}')])->trocarCodigoPorToken('codigo-de-uso-unico');

        self::assertSame(self::TOKEN, $concedida->token);
        self::assertSame('POST', $this->pedidos[0]['metodo']);
        self::assertSame('https://graph.facebook.com/' . ClienteDaMetaHttp::VERSAO . '/oauth/access_token', $this->pedidos[0]['url']);
        self::assertStringNotContainsString('segredo-do-app', $this->pedidos[0]['url']);
        self::assertStringNotContainsString('codigo-de-uso-unico', $this->pedidos[0]['url']);
        $corpo = (string) $this->pedidos[0]['opcoes']['body'];
        self::assertStringContainsString('client_secret=segredo-do-app', $corpo);
        self::assertStringContainsString('code=codigo-de-uso-unico', $corpo);
    }

    #[TestDox('nome: POST no número com new_display_name, token só no cabeçalho')]
    public function testPedirNome(): void
    {
        $this->cliente([new MockResponse('{"success":true}')])->pedirNomeExibido($this->acesso(), 'Advocacia Silva');

        self::assertSame('POST', $this->pedidos[0]['metodo']);
        self::assertStringStartsWith('https://graph.facebook.com/' . ClienteDaMetaHttp::VERSAO . '/1001?', $this->pedidos[0]['url']);
        self::assertStringContainsString('new_display_name=Advocacia%20Silva', $this->pedidos[0]['url']);
        $this->semTokenNaUrl();
    }

    #[TestDox('foto: abre a sessão no app, envia os bytes e grava o identificador no perfil')]
    public function testTrocarFoto(): void
    {
        $caminho = sys_get_temp_dir() . '/whatsapp-http-' . bin2hex(random_bytes(6));
        file_put_contents($caminho, 'bytes-da-imagem');

        $this->cliente([
            new MockResponse('{"id":"upload:SESSAO"}'),
            new MockResponse('{"h":"IDENTIFICADOR"}'),
            new MockResponse('{"success":true}'),
        ])->trocarFotoDoPerfil($this->acesso(), $caminho, 'image/png');
        @unlink($caminho);

        self::assertStringContainsString('/555/uploads?', $this->pedidos[0]['url']);
        self::assertStringContainsString('file_length=15', $this->pedidos[0]['url']);
        self::assertStringEndsWith('/upload:SESSAO', $this->pedidos[1]['url']);
        self::assertSame('bytes-da-imagem', $this->pedidos[1]['opcoes']['body']);
        self::assertStringEndsWith('/1001/whatsapp_business_profile', $this->pedidos[2]['url']);
        self::assertStringContainsString('"profile_picture_handle":"IDENTIFICADOR"', (string) $this->pedidos[2]['opcoes']['body']);
        $this->semTokenNaUrl();
    }

    #[TestDox('ler o perfil: GET com fields=profile_picture_url; sem o campo, foto nula')]
    public function testLerPerfil(): void
    {
        $perfil = $this->cliente([new MockResponse('{"data":[{"profile_picture_url":"https://pps.whatsapp.net/f.jpg","messaging_product":"whatsapp"}]}')])
            ->lerPerfil($this->acesso());

        self::assertSame('https://pps.whatsapp.net/f.jpg', $perfil->fotoUrl);
        self::assertSame('GET', $this->pedidos[0]['metodo']);
        self::assertStringContainsString('/1001/whatsapp_business_profile?fields=profile_picture_url', $this->pedidos[0]['url']);
        self::assertNull($this->cliente([new MockResponse('{"data":[{"messaging_product":"whatsapp"}]}')])->lerPerfil($this->acesso())->fotoUrl);
        $this->semTokenNaUrl();
    }

    #[TestDox('erro da Graph API vira FalhaNaMeta com o código dela')]
    public function testErro(): void
    {
        $this->expectException(FalhaNaMeta::class);
        $this->expectExceptionCode(190);
        $this->cliente([new MockResponse('{"error":{"code":190,"message":"expirado"}}', ['http_code' => 401])])->lerPerfil($this->acesso());
    }

    /** @param list<MockResponse> $respostas */
    private function cliente(array $respostas): ClienteDaMetaHttp
    {
        $this->pedidos = [];
        $http = new MockHttpClient(function (string $metodo, string $url, array $opcoes) use (&$respostas): MockResponse {
            $this->pedidos[] = ['metodo' => $metodo, 'url' => $url, 'opcoes' => $opcoes];

            return array_shift($respostas) ?? new MockResponse('{}');
        });

        return new ClienteDaMetaHttp($http, '555', 'segredo-do-app');
    }

    private function acesso(): AcessoAMeta
    {
        return new AcessoAMeta('1001', '2002', self::TOKEN);
    }

    private function semTokenNaUrl(): void
    {
        foreach ($this->pedidos as $pedido) {
            self::assertStringNotContainsString(self::TOKEN, $pedido['url']);
        }
    }
}
