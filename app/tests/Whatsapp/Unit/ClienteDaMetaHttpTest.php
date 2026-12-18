<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Whatsapp\Meta\AcessoAMeta;
use App\Whatsapp\Meta\ClienteDaMetaHttp;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Meta\MidiaNaMeta;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[CoversClass(ClienteDaMetaHttp::class)]
final class ClienteDaMetaHttpTest extends TestCase
{
    private const SEGREDO_FICTICIO = 'segredo-de-teste';

    #[TestDox('a troca do código vai por POST com o segredo no corpo, nunca na URL (que entra na mensagem das exceções)')]
    public function testTrocaDoCodigoSemSegredoNaUrl(): void
    {
        $resposta = new MockResponse('{"access_token":"tok-de-teste"}');
        $cliente = new ClienteDaMetaHttp(new MockHttpClient($resposta), '123', self::SEGREDO_FICTICIO);

        $concedida = $cliente->trocarCodigoPorToken('codigo-de-teste');

        self::assertSame('tok-de-teste', $concedida->token);
        self::assertSame('POST', $resposta->getRequestMethod());
        self::assertStringNotContainsString(self::SEGREDO_FICTICIO, $resposta->getRequestUrl());
        self::assertStringNotContainsString('codigo-de-teste', $resposta->getRequestUrl());
        self::assertStringContainsString('client_secret=' . self::SEGREDO_FICTICIO, (string) $resposta->getRequestOptions()['body']);
    }

    #[TestDox('sem META_APP_ID ou META_APP_SECRET: falha que a fila não repete')]
    public function testSemConfiguracao(): void
    {
        $cliente = new ClienteDaMetaHttp(new MockHttpClient(), null, null);

        try {
            $cliente->trocarCodigoPorToken('codigo-de-teste');
            self::fail('sem configuração tinha que falhar');
        } catch (FalhaNaMeta $e) {
            self::assertSame(FalhaNaMeta::SEM_CONFIGURACAO, $e->codigo);
            self::assertFalse($e->passageira());
        }
    }

    #[TestDox('mídia no host da Meta (maiúscula no host vale): o download vai com o token e sem seguir redirecionamento')]
    public function testMidiaNoHostDaMeta(): void
    {
        $url = 'https://LOOKASIDE.fbsbx.com/whatsapp_business/attachments/?mid=1';
        $localizar = new MockResponse((string) json_encode(['url' => $url, 'mime_type' => 'image/jpeg', 'file_size' => 3]));
        $baixar = new MockResponse('abc');
        $cliente = new ClienteDaMetaHttp(new MockHttpClient([$localizar, $baixar]), '123', self::SEGREDO_FICTICIO);

        $midia = $cliente->localizarMidia($this->acesso(), 'm1');
        $destino = (string) tempnam(sys_get_temp_dir(), 'midia');
        try {
            self::assertSame(3, $cliente->baixarMidia($this->acesso(), $midia, $destino, 100));
        } finally {
            @unlink($destino);
        }

        self::assertSame(strtolower($url), strtolower($baixar->getRequestUrl()));
        self::assertSame(0, $baixar->getRequestOptions()['max_redirects']);
        self::assertContains('Authorization: Bearer token-de-teste', $baixar->getRequestOptions()['headers']);
    }

    /** @return iterable<string, array{string}> */
    public static function enderecosForaDaMeta(): iterable
    {
        yield 'outro host' => ['https://exemplo.com/midia'];
        yield 'sufixo parecido' => ['https://lookaside.fbsbx.com.exemplo.com/midia'];
        yield 'usuario na URL' => ['https://lookaside.fbsbx.com@exemplo.com/midia'];
        yield 'subdominio nao listado' => ['https://evil.fbsbx.com/midia'];
        yield 'porta diferente' => ['https://lookaside.fbsbx.com:8443/midia'];
        yield 'IP interno' => ['https://169.254.169.254/latest/meta-data'];
        yield 'ponto final no host' => ['https://lookaside.fbsbx.com./midia'];
        yield 'sem TLS' => ['http://lookaside.fbsbx.com/midia'];
        yield 'sem host' => ['https:///midia'];
        yield 'usuario vazio' => ['https://:@lookaside.fbsbx.com/midia'];
        yield 'barra invertida' => ['https://lookaside.fbsbx.com\\@exemplo.com/midia'];
    }

    #[DataProvider('enderecosForaDaMeta')]
    #[TestDox('URL da mídia fora da Meta ($url): falha antes de qualquer pedido, e o token não sai')]
    public function testLocalizarRecusaHostForaDaMeta(string $url): void
    {
        $localizar = new MockResponse((string) json_encode(['url' => $url]));
        $http = new MockHttpClient([$localizar]);
        $cliente = new ClienteDaMetaHttp($http, '123', self::SEGREDO_FICTICIO);

        try {
            $cliente->localizarMidia($this->acesso(), 'm1');
            self::fail('host fora da Meta tinha que falhar');
        } catch (FalhaNaMeta $e) {
            self::assertSame(FalhaNaMeta::SEM_RESPOSTA, $e->codigo);
            self::assertStringNotContainsString('token-de-teste', $e->getMessage());
        }
        self::assertSame(1, $http->getRequestsCount(), 'só o pedido à Graph API, nenhum ao host de fora');
    }

    #[DataProvider('enderecosForaDaMeta')]
    #[TestDox('baixar com uma URL fora da Meta ($url), venha de onde vier: nenhum pedido sai')]
    public function testBaixarRecusaHostForaDaMeta(string $url): void
    {
        $http = new MockHttpClient([new MockResponse('abc')]);
        $cliente = new ClienteDaMetaHttp($http, '123', self::SEGREDO_FICTICIO);
        $destino = (string) tempnam(sys_get_temp_dir(), 'midia');

        try {
            $cliente->baixarMidia($this->acesso(), new MidiaNaMeta('m1', $url, 'image/jpeg', null, 3), $destino, 100);
            self::fail('host fora da Meta tinha que falhar');
        } catch (FalhaNaMeta $e) {
            self::assertSame(FalhaNaMeta::SEM_RESPOSTA, $e->codigo);
        } finally {
            @unlink($destino);
        }
        self::assertSame(0, $http->getRequestsCount());
    }

    #[TestDox('redirecionamento no download não é seguido: vira falha, e o token não vai para o destino')]
    public function testRedirecionamentoNaoESeguido(): void
    {
        $redirecionar = new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location' => 'https://exemplo.com/roubo']]);
        $http = new MockHttpClient([$redirecionar]);
        $cliente = new ClienteDaMetaHttp($http, '123', self::SEGREDO_FICTICIO);
        $destino = (string) tempnam(sys_get_temp_dir(), 'midia');

        try {
            $cliente->baixarMidia($this->acesso(), new MidiaNaMeta('m1', 'https://lookaside.fbsbx.com/x', 'image/jpeg', null, 3), $destino, 100);
            self::fail('redirecionamento tinha que falhar');
        } catch (FalhaNaMeta $e) {
            self::assertSame(302, $e->status);
        } finally {
            @unlink($destino);
        }
        self::assertSame(1, $http->getRequestsCount(), 'o destino do redirecionamento não foi chamado');
    }

    private function acesso(): AcessoAMeta
    {
        return new AcessoAMeta('PN-1', 'WABA-1', 'token-de-teste');
    }
}
