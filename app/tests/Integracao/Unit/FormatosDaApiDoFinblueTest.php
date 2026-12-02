<?php

declare(strict_types=1);

namespace App\Tests\Integracao\Unit;

use App\Integracao\DTO\CursorDasPastas;
use App\Integracao\DTO\PedidoDePastasInput;
use App\Integracao\DTO\PedidoDeVinculoInput;
use App\Integracao\Exception\ParametroDaApiInvalidoException;
use App\Integracao\Exception\PedidoDeVinculoInvalidoException;
use App\Integracao\Service\CodigoDeVinculo;
use App\Integracao\Service\InstanteDaApi;
use App\Integracao\Service\TokenDoFinblue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** Formatos do contrato com o FinBlue (spec 4.1): código, token, instantes, cursor e parâmetros. */
#[CoversClass(CodigoDeVinculo::class)]
#[CoversClass(TokenDoFinblue::class)]
#[CoversClass(InstanteDaApi::class)]
#[CoversClass(CursorDasPastas::class)]
#[CoversClass(PedidoDePastasInput::class)]
#[CoversClass(PedidoDeVinculoInput::class)]
final class FormatosDaApiDoFinblueTest extends TestCase
{
    #[TestDox('código: 8 caracteres do alfabeto sem 0, O, 1 e I; aceita hífen, espaço e minúscula; mostra XXXX-XXXX')]
    public function testCodigo(): void
    {
        for ($i = 0; $i < 50; ++$i) {
            self::assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{8}$/', CodigoDeVinculo::gerar());
        }
        self::assertSame('ABCD2345', CodigoDeVinculo::normalizar(' abcd-2345 '));
        self::assertNull(CodigoDeVinculo::normalizar('ABCD0345'));
        self::assertNull(CodigoDeVinculo::normalizar('ABCD234'));
        self::assertSame('ABCD-2345', CodigoDeVinculo::paraExibir('ABCD2345'));
        self::assertSame(hash('sha256', 'ABCD2345'), CodigoDeVinculo::resumo('ABCD2345'));
    }

    #[TestDox('token: 64 hex; o cabeçalho só vale como "Bearer <64 hex>"')]
    public function testToken(): void
    {
        $token = TokenDoFinblue::gerar();
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        self::assertNotSame($token, TokenDoFinblue::gerar());
        self::assertSame($token, TokenDoFinblue::doCabecalho('Bearer ' . strtoupper($token)));
        self::assertNull(TokenDoFinblue::doCabecalho(null));
        self::assertNull(TokenDoFinblue::doCabecalho($token));
        self::assertNull(TokenDoFinblue::doCabecalho('Bearer abc'));
        self::assertSame(hash('sha256', $token), TokenDoFinblue::resumo($token));
    }

    #[TestDox('instante: lê o toISOString do FinBlue (UTC com milissegundos) e escreve com o fuso de Brasília')]
    public function testInstante(): void
    {
        $lido = InstanteDaApi::ler('2026-12-01T19:40:12.000Z');
        self::assertNotNull($lido);
        self::assertSame('2026-12-01T16:40:12-03:00', InstanteDaApi::escrever($lido));
        self::assertSame('2026-12-01T16:40:12-03:00', InstanteDaApi::escrever((new \DateTimeImmutable('2026-12-01 16:40:12'))));
        self::assertNotNull(InstanteDaApi::ler('2026-12-01T16:40:12-03:00'));
        self::assertNull(InstanteDaApi::ler('2026-12-01'));
        self::assertNull(InstanteDaApi::ler('ontem'));
    }

    #[TestDox('cursor: ida e volta; texto estragado é parametro_invalido no campo cursor')]
    public function testCursor(): void
    {
        $cursor = new CursorDasPastas(new \DateTimeImmutable('2026-12-01 10:00:00'), 42);

        $volta = CursorDasPastas::decodificar($cursor->codificar());

        self::assertSame(42, $volta->id);
        self::assertEquals($cursor->alteradaEm, $volta->alteradaEm);
        foreach (['lixo!', base64_encode('{"t":"x","i":1}'), base64_encode('{"t":"2026-12-01T10:00:00-03:00","i":0}')] as $ruim) {
            try {
                CursorDasPastas::decodificar($ruim);
                self::fail('aceitou ' . $ruim);
            } catch (ParametroDaApiInvalidoException $e) {
                self::assertSame('cursor', $e->campo);
            }
        }
    }

    #[TestDox('pastas: limite padrão 100, faixa 1 a 200')]
    public function testLimite(): void
    {
        self::assertSame(100, PedidoDePastasInput::daConsulta([])->limite);
        self::assertSame(1, PedidoDePastasInput::daConsulta(['limite' => '1'])->limite);
        self::assertSame(200, PedidoDePastasInput::daConsulta(['limite' => '200'])->limite);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function consultasInvalidas(): iterable
    {
        yield 'limite 0' => [['limite' => '0'], 'limite'];
        yield 'limite 201' => [['limite' => '201'], 'limite'];
        yield 'limite texto' => [['limite' => '1a'], 'limite'];
        yield 'limite lista' => [['limite' => ['1']], 'limite'];
        yield 'desde sem hora' => [['desde' => '2026-12-01'], 'desde'];
        yield 'cursor estragado' => [['cursor' => '%%%'], 'cursor'];
    }

    /** @param array<string, mixed> $consulta */
    #[DataProvider('consultasInvalidas')]
    #[TestDox('pastas: $_dataName dá parametro_invalido no campo certo')]
    public function testConsultaInvalida(array $consulta, string $campo): void
    {
        try {
            PedidoDePastasInput::daConsulta($consulta);
            self::fail('aceitou');
        } catch (ParametroDaApiInvalidoException $e) {
            self::assertSame($campo, $e->campo);
        }
    }

    #[TestDox('vincular: organizacao.id texto ou número; nome opcional; sem código ou sem id é pedido_invalido')]
    public function testPedidoDeVinculo(): void
    {
        $p = PedidoDeVinculoInput::deCorpo('{"codigo":"ABCD-2345","organizacao":{"id":77}}');
        self::assertSame('ABCD-2345', $p->codigo);
        self::assertSame('77', $p->organizacaoId);
        self::assertSame('', $p->organizacaoNome);

        foreach (['{}', '{"codigo":"X"}', '{"organizacao":{"id":"1"}}', '{"codigo":1,"organizacao":{"id":"1"}}', 'x', '{"codigo":"X","organizacao":{"id":"' . str_repeat('9', 101) . '"}}'] as $ruim) {
            try {
                PedidoDeVinculoInput::deCorpo($ruim);
                self::fail('aceitou ' . $ruim);
            } catch (PedidoDeVinculoInvalidoException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
