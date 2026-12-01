<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit\Facial;

use App\Ponto\Facial\EscolhaDoMotorFacial;
use App\Ponto\Facial\HttpMotorFacial;
use App\Ponto\Facial\MotorFacial;
use App\Ponto\Facial\MotorFacialNaoConfigurado;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;

/**
 * A escolha do motor facial (M19.1), no molde da `EscolhaDoSeladorDePdf`: sem URL ou sem token, o motor nulo, que
 * nunca chama o serviço e responde "indisponível".
 */
#[CoversClass(EscolhaDoMotorFacial::class)]
#[CoversClass(MotorFacialNaoConfigurado::class)]
#[Group('ponto')]
final class EscolhaDoMotorFacialTest extends TestCase
{
    #[TestDox('com URL e token, o motor é o HttpMotorFacial')]
    public function testConfigurado(): void
    {
        $motor = $this->escolha('http://facial:8080', 'token-de-teste-do-servico-facial')->motor();

        self::assertInstanceOf(HttpMotorFacial::class, $motor);
        self::assertTrue($motor->configurado());
    }

    /** @return iterable<string, array{string, string}> */
    public static function naoConfigurados(): iterable
    {
        yield 'sem URL' => ['', 'token-de-teste-do-servico-facial'];
        yield 'sem token' => ['http://facial:8080', ''];
        yield 'as duas vazias' => ['', ''];
        yield 'URL só com espaços' => ["  \x0C", 'token-de-teste-do-servico-facial'];
    }

    #[DataProvider('naoConfigurados')]
    #[TestDox('$_dataName: o motor não configurado, que responde indisponível sem pedido nenhum')]
    public function testNaoConfigurado(string $url, string $token): void
    {
        $motor = $this->escolha($url, $token)->motor();

        self::assertInstanceOf(MotorFacialNaoConfigurado::class, $motor);
        self::assertFalse($motor->configurado());
        self::assertTrue($motor->analisar(MotorFacial::LADO_ESQUERDA, ['quadro'])->estaIndisponivel());
    }

    private function escolha(string $url, string $token): EscolhaDoMotorFacial
    {
        $http = new MockHttpClient(static fn () => self::fail('Não devia chamar o serviço facial.'));

        return new EscolhaDoMotorFacial(new HttpMotorFacial($http, new NullLogger(), $url, $token));
    }
}
