<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Whatsapp\Meta\FalhaNaMeta;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(FalhaNaMeta::class)]
final class FalhaNaMetaTest extends TestCase
{
    #[DataProvider('falhas')]
    #[TestDox('a fila só tenta de novo o que pode passar sozinho: $_dataName')]
    public function testPassageira(FalhaNaMeta $falha, bool $passageira): void
    {
        self::assertSame($passageira, $falha->passageira());
    }

    /** @return iterable<string, array{FalhaNaMeta, bool}> */
    public static function falhas(): iterable
    {
        yield 'sem resposta' => [new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, 'x'), true];
        yield 'vazão (130429)' => [new FalhaNaMeta(130429, 'x', 400), true];
        yield 'erro 5xx da Meta' => [new FalhaNaMeta(1, 'x', 503), true];
        yield 'token inválido' => [new FalhaNaMeta(FalhaNaMeta::TOKEN_INVALIDO, 'x', 401), false];
        yield 'mídia acima do limite' => [new FalhaNaMeta(FalhaNaMeta::MIDIA_GRANDE_DEMAIS, 'x'), false];
        yield 'app da Meta sem configuração' => [new FalhaNaMeta(FalhaNaMeta::SEM_CONFIGURACAO, 'x'), false];
    }
}
