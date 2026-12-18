<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Whatsapp\Meta\ClienteDaMetaHttp;
use App\Whatsapp\Meta\FalhaNaMeta;
use PHPUnit\Framework\Attributes\CoversClass;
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
}
