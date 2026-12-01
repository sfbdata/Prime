<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Integration;

use App\Ponto\Facial\HttpMotorFacial;
use App\Ponto\Facial\MotorFacial;
use App\Ponto\Facial\MotorFacialNaoConfigurado;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\ScopingHttpClient;

/**
 * O motor facial no container (M19.1): sem `PONTO_FACIAL_URL` e `PONTO_FACIAL_TOKEN` (a suíte não tem o serviço) ele é o
 * não configurado, e o cliente HTTP do `HttpMotorFacial` é o `ponto_facial.client`, com 5 s de teto e nenhum
 * redirecionamento (o MockHttpClient dos testes de unidade não conta tempo nem segue redirecionamento).
 */
#[CoversNothing]
#[Group('ponto')]
final class MotorFacialNoContainerTest extends KernelTestCase
{
    #[TestDox('MotorFacial sem as variáveis é o não configurado')]
    public function testSemConfiguracao(): void
    {
        $motor = self::getContainer()->get(MotorFacial::class);

        self::assertInstanceOf(MotorFacialNaoConfigurado::class, $motor);
        self::assertFalse($motor->configurado());
    }

    #[TestDox('o HttpMotorFacial recebe o cliente ponto_facial.client: 5 s de timeout e de max_duration, nenhum redirecionamento')]
    public function testClienteNomeado(): void
    {
        $motor = self::getContainer()->get(HttpMotorFacial::class);
        self::assertInstanceOf(HttpMotorFacial::class, $motor);

        $opcoes = self::opcoesDoEscopo(self::propriedade($motor, 'http'));

        self::assertSame(['^https?://'], array_keys($opcoes));
        self::assertEquals(5, $opcoes['^https?://']['timeout']);
        self::assertEquals(5, $opcoes['^https?://']['max_duration']);
        self::assertSame(0, $opcoes['^https?://']['max_redirects']);
    }

    /**
     * Desce pelos decoradores do cliente até o ScopingHttpClient do `scoped_clients` e devolve as opções por escopo.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function opcoesDoEscopo(object $cliente): array
    {
        for ($passos = 0; $passos < 10; ++$passos) {
            if ($cliente instanceof ScopingHttpClient) {
                return self::propriedade($cliente, 'defaultOptionsByRegexp');
            }
            $cliente = self::propriedade($cliente, 'client');
        }

        self::fail('O cliente do motor facial não passa por um ScopingHttpClient.');
    }

    private static function propriedade(object $objeto, string $nome): mixed
    {
        for ($classe = new \ReflectionClass($objeto); $classe !== false; $classe = $classe->getParentClass()) {
            if ($classe->hasProperty($nome)) {
                return $classe->getProperty($nome)->getValue($objeto);
            }
        }

        self::fail(\sprintf('%s não tem a propriedade %s.', $objeto::class, $nome));
    }
}
