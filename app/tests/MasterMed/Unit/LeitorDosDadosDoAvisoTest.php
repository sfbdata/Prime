<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use App\Entity\Auth\User;
use App\MasterMed\DTO\CadastroDeAvisoInput;
use App\MasterMed\Exception\CadastroDeAvisoRecusado;
use App\MasterMed\Service\LeitorDosDadosDoAviso;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** P9b: o que o Master digita em "Novo aviso" vira dados limpos ou recusa com código. Datas sempre relativas a hoje. */
#[CoversClass(LeitorDosDadosDoAviso::class)]
final class LeitorDosDadosDoAvisoTest extends TestCase
{
    private \DateTimeImmutable $hoje;

    protected function setUp(): void
    {
        $this->hoje = new \DateTimeImmutable('today');
    }

    private function input(string $titulo = 'Manutenção', string $texto = 'Hoje à noite.', string $expira = ''): CadastroDeAvisoInput
    {
        return new CadastroDeAvisoInput($titulo, $texto, $expira, new User());
    }

    private function dia(string $relativo): string
    {
        return $this->hoje->modify($relativo)->format('Y-m-d');
    }

    #[TestDox('aviso válido: tira os espaços das pontas, mantém a quebra de linha e deixa o "Some em" nulo quando vazio')]
    public function testValido(): void
    {
        $d = (new LeitorDosDadosDoAviso())->ler($this->input('  Manutenção ', "  Linha 1\r\nLinha 2\rLinha 3  "), $this->hoje);

        self::assertSame(['Manutenção', "Linha 1\nLinha 2\nLinha 3", null], [$d['titulo'], $d['texto'], $d['expiraEm']]);
    }

    /** @return iterable<string, array{int, int, bool}> tamanho do título, do texto e se passa */
    public static function limites(): iterable
    {
        yield 'título de 80 e texto de 500' => [80, 500, true];
        yield 'título de 81' => [81, 10, false];
        yield 'texto de 501' => [10, 501, false];
    }

    #[DataProvider('limites')]
    #[TestDox('os limites são contados em caracteres (acentos contam um)')]
    public function testLimites(int $titulo, int $texto, bool $passa): void
    {
        $leitor = new LeitorDosDadosDoAviso();
        $entrada = $this->input(str_repeat('é', $titulo), str_repeat('ã', $texto));

        if (!$passa) {
            $this->expectException(CadastroDeAvisoRecusado::class);
        }
        $d = $leitor->ler($entrada, $this->hoje);

        self::assertSame([$titulo, $texto], [mb_strlen($d['titulo']), mb_strlen($d['texto'])]);
    }

    #[TestDox('o tamanho vale depois do trim: 80 letras com espaços em volta passam, 81 não')]
    public function testTamanhoDepoisDoTrim(): void
    {
        $d = (new LeitorDosDadosDoAviso())->ler($this->input('  ' . str_repeat('a', 80) . '  ', '  ' . str_repeat('b', 500) . "\n"), $this->hoje);
        self::assertSame([80, 500], [mb_strlen($d['titulo']), mb_strlen($d['texto'])]);

        $this->esperaRecusa(CadastroDeAvisoRecusado::TITULO_INVALIDO, $this->input(' ' . str_repeat('a', 81) . ' '));
    }

    /** @return iterable<string, array{string, string, string}> título, texto, código */
    public static function ruins(): iterable
    {
        yield 'título vazio' => ['', 'x', CadastroDeAvisoRecusado::TITULO_INVALIDO];
        yield 'título só de espaços' => ['   ', 'x', CadastroDeAvisoRecusado::TITULO_INVALIDO];
        yield 'quebra de linha no título' => ["a\nb", 'x', CadastroDeAvisoRecusado::TITULO_INVALIDO];
        yield 'tabulação no título' => ["a\tb", 'x', CadastroDeAvisoRecusado::TITULO_INVALIDO];
        yield 'UTF-8 inválido no título' => ["a\xB1b", 'x', CadastroDeAvisoRecusado::TITULO_INVALIDO];
        yield 'texto vazio' => ['t', '', CadastroDeAvisoRecusado::TEXTO_INVALIDO];
        yield 'texto só de quebras' => ['t', " \n \r\n ", CadastroDeAvisoRecusado::TEXTO_INVALIDO];
        yield 'tabulação no texto' => ['t', "a\tb", CadastroDeAvisoRecusado::TEXTO_INVALIDO];
        yield 'caractere nulo no texto' => ['t', "a\0b", CadastroDeAvisoRecusado::TEXTO_INVALIDO];
        yield 'UTF-8 inválido no texto' => ['t', "a\xC3(", CadastroDeAvisoRecusado::TEXTO_INVALIDO];
    }

    #[DataProvider('ruins')]
    #[TestDox('título ou texto fora do que se aceita recusa com o código do campo')]
    public function testRuins(string $titulo, string $texto, string $codigo): void
    {
        $this->esperaRecusa($codigo, $this->input($titulo, $texto));
    }

    #[TestDox('"Some em": amanhã vale até o fim do dia no fuso do sistema; hoje e ontem são recusados')]
    public function testSomeEm(): void
    {
        $d = (new LeitorDosDadosDoAviso())->ler($this->input(expira: $this->dia('+1 day')), $this->hoje);

        self::assertSame($this->dia('+1 day') . ' 23:59:59', $d['expiraEm']?->format('Y-m-d H:i:s'));
        self::assertSame(date_default_timezone_get(), $d['expiraEm']?->getTimezone()->getName());

        $this->esperaRecusa(CadastroDeAvisoRecusado::EXPIRA_ATE_HOJE, $this->input(expira: $this->dia('+0 day')));
        $this->esperaRecusa(CadastroDeAvisoRecusado::EXPIRA_ATE_HOJE, $this->input(expira: $this->dia('-1 day')));
    }

    /** @return iterable<string, array{string}> */
    public static function datasInvalidas(): iterable
    {
        yield 'texto qualquer' => ['amanhã'];
        yield 'formato brasileiro' => ['25/12/2030'];
        yield 'dia que não existe' => ['2030-02-31'];
        yield 'com hora' => ['2030-02-10T10:00'];
    }

    #[DataProvider('datasInvalidas')]
    #[TestDox('"Some em" fora do formato AAAA-MM-DD ou com data que não existe recusa')]
    public function testDataInvalida(string $data): void
    {
        $this->esperaRecusa(CadastroDeAvisoRecusado::EXPIRA_INVALIDA, $this->input(expira: $data));
    }

    #[TestDox('"Some em" aceita até 5 anos à frente e recusa o que passa disso')]
    public function testTeto(): void
    {
        $d = (new LeitorDosDadosDoAviso())->ler($this->input(expira: $this->dia('+5 years')), $this->hoje);
        self::assertNotNull($d['expiraEm']);

        $this->esperaRecusa(CadastroDeAvisoRecusado::EXPIRA_INVALIDA, $this->input(expira: $this->dia('+5 years +1 day')));
    }

    private function esperaRecusa(string $codigo, CadastroDeAvisoInput $input): void
    {
        try {
            (new LeitorDosDadosDoAviso())->ler($input, $this->hoje);
        } catch (CadastroDeAvisoRecusado $recusa) {
            self::assertSame($codigo, $recusa->codigo);

            return;
        }
        self::fail('esperava a recusa ' . $codigo);
    }
}
