<?php

declare(strict_types=1);

namespace App\Tests\Voto\Unit;

use App\Voto\Enum\MotivoDaFalhaDoEnvio;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mime\Exception\RfcComplianceException;

/** O motivo simples da falha do e-mail com o link, tirado do erro (e do erro que o causou). */
#[CoversClass(MotivoDaFalhaDoEnvio::class)]
final class MotivoDaFalhaDoEnvioTest extends TestCase
{
    #[DataProvider('falhas')]
    #[TestDox('Motivo da falha: $_dataName')]
    public function testMotivo(\Throwable $falha, MotivoDaFalhaDoEnvio $esperado): void
    {
        self::assertSame($esperado, MotivoDaFalhaDoEnvio::de($falha));
        self::assertSame($esperado, MotivoDaFalhaDoEnvio::de(new \RuntimeException('Falha ao enviar o link', previous: $falha)), 'o mailer do Voto embrulha o erro');
    }

    /** @return iterable<string, array{\Throwable, MotivoDaFalhaDoEnvio}> */
    public static function falhas(): iterable
    {
        yield 'endereço fora da RFC' => [new RfcComplianceException('x'), MotivoDaFalhaDoEnvio::EnderecoInvalido];
        yield 'acento antes do @, que o servidor não aceita' => [new InvalidArgumentException('x'), MotivoDaFalhaDoEnvio::EnderecoInvalido];
        yield 'usuário e senha do sistema recusados (535): não é culpa do endereço' => [new TransportException('x', 535), MotivoDaFalhaDoEnvio::SemConexao];
        yield 'servidor recusou (550)' => [new UnexpectedResponseException('x', 550), MotivoDaFalhaDoEnvio::Recusada];
        yield 'servidor pediu para esperar (451)' => [new UnexpectedResponseException('x', 451), MotivoDaFalhaDoEnvio::Ocupado];
        yield 'resposta vazia (sem código)' => [new UnexpectedResponseException('x'), MotivoDaFalhaDoEnvio::SemConexao];
        yield 'conexão caiu' => [new TransportException('x'), MotivoDaFalhaDoEnvio::SemConexao];
        yield 'erro nosso' => [new \LogicException('x'), MotivoDaFalhaDoEnvio::Outro];
    }
}
