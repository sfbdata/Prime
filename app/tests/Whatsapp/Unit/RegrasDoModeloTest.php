<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Whatsapp\Entity\ModeloDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDoModelo;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Service\RegrasDoModelo;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(RegrasDoModelo::class)]
#[CoversClass(ModeloDoWhatsapp::class)]
final class RegrasDoModeloTest extends TestCase
{
    #[TestDox('Nome válido para a Meta: minúsculas sem acento, números e sublinhado')]
    public function testNomeValido(): void
    {
        RegrasDoModelo::conferirNome('aviso_de_audiencia_2');
        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{string}> */
    public static function nomesInvalidos(): iterable
    {
        yield 'vazio' => [''];
        yield 'maiúscula' => ['Aviso'];
        yield 'acento' => ['audiência'];
        yield 'espaço' => ['aviso de audiencia'];
        yield 'quebra de linha no fim' => ["aviso\n"];
        yield 'longo demais' => [str_repeat('a', RegrasDoModelo::TAMANHO_DO_NOME + 1)];
    }

    #[DataProvider('nomesInvalidos')]
    #[TestDox('Nome inválido é recusado: $nome')]
    public function testNomeInvalido(string $nome): void
    {
        $this->expectException(PedidoRecusadoNoWhatsapp::class);
        RegrasDoModelo::conferirNome($nome);
    }

    #[TestDox('Só os idiomas da lista')]
    public function testIdioma(): void
    {
        RegrasDoModelo::conferirIdioma('pt_BR');
        $this->expectException(PedidoRecusadoNoWhatsapp::class);
        RegrasDoModelo::conferirIdioma('pt');
    }

    #[TestDox('Marketing e utilidade passam; autenticação não é criada por aqui')]
    public function testCategoria(): void
    {
        RegrasDoModelo::conferirCategoria(CategoriaDoModelo::Marketing);
        RegrasDoModelo::conferirCategoria(CategoriaDoModelo::Utilidade);
        $this->expectException(PedidoRecusadoNoWhatsapp::class);
        RegrasDoModelo::conferirCategoria(CategoriaDoModelo::Autenticacao);
    }

    #[TestDox('Texto com variáveis em ordem e um exemplo para cada uma passa')]
    public function testTextoValido(): void
    {
        RegrasDoModelo::conferirTexto('Olá, {{1}}. Sua audiência é em {{2}}.', ['Ana', '20/12']);
        RegrasDoModelo::conferirTexto('Seu boleto vence amanhã.', []);
        $this->addToAssertionCount(2);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function textosInvalidos(): iterable
    {
        yield 'vazio' => ['   ', []];
        yield 'longo demais' => [str_repeat('a', RegrasDoModelo::TAMANHO_DO_TEXTO + 1), []];
        yield 'variável pulada' => ['Olá, {{1}} e {{3}}.', ['a', 'b']];
        yield 'começa com variável' => ['{{1}}, tudo bem?', ['Ana']];
        yield 'termina com variável' => ['Olá, {{1}}', ['Ana']];
        yield 'falta exemplo' => ['Olá, {{1}}. Até {{2}}.', ['Ana']];
        yield 'exemplo vazio' => ['Olá, {{1}}.', ['  ']];
        yield 'exemplo longo' => ['Olá, {{1}}.', [str_repeat('a', RegrasDoModelo::TAMANHO_DO_EXEMPLO + 1)]];
    }

    /** @param list<string> $exemplos */
    #[DataProvider('textosInvalidos')]
    #[TestDox('Texto recusado: $_dataName')]
    public function testTextoInvalido(string $corpo, array $exemplos): void
    {
        $this->expectException(PedidoRecusadoNoWhatsapp::class);
        RegrasDoModelo::conferirTexto($corpo, $exemplos);
    }

    #[TestDox('A contagem de variáveis ignora a repetição da mesma variável')]
    public function testContarVariaveis(): void
    {
        self::assertSame(2, ModeloDoWhatsapp::contarVariaveis('Olá, {{1}}. {{2}} e de novo {{1}}.'));
        self::assertSame(0, ModeloDoWhatsapp::contarVariaveis('Sem variável.'));
    }

    #[TestDox('As frases para a tela não têm travessão')]
    public function testSemTravessao(): void
    {
        $fonte = (string) file_get_contents(__DIR__ . '/../../../src/Whatsapp/Service/RegrasDoModelo.php');
        self::assertDoesNotMatchRegularExpression('/[\x{2013}\x{2014}]/u', $fonte);
    }
}
