<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Whatsapp\Service\TextoDoAlerta;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** O texto do alerta (aba Alerta, F121; desenho 22, `alertaPadrao` e `preencher`). */
#[CoversClass(TextoDoAlerta::class)]
final class TextoDoAlertaTest extends TestCase
{
    #[TestDox('texto padrão do desenho, com o número oficial e o do golpista')]
    public function testPadraoComOsDoisNumeros(): void
    {
        $texto = TextoDoAlerta::padrao('Silva Advogados', '+55 61 3000-0000', '+55 61 99999-0001');

        self::assertSame(
            "⚠️ ATENÇÃO: GOLPE DO FALSO ADVOGADO\n\n"
            . "Olá, {primeiro_nome}. Golpistas estão se passando por advogados do escritório Silva Advogados, usando nomes e dados de processos para solicitar pagamentos.\n\n"
            . "Oriente-se:\n"
            . "• O nosso único WhatsApp é +55 61 3000-0000. Não usamos outro número sem avisar por aqui.\n"
            . "• O número +55 61 99999-0001 foi identificado se passando pelo escritório.\n"
            . "• Na dúvida, peça o *código de segurança do dia* e envie aqui para a nossa equipe confirmar.\n"
            . "• Não faça pagamentos ou transferências, e não clique em links, sem confirmar a autenticidade do contato conosco.\n\n"
            . "Atenciosamente,\nEquipe Silva Advogados.",
            $texto,
        );
    }

    #[TestDox('sem número conectado nem golpista: "nosso número oficial" e sem a linha do golpista')]
    public function testPadraoSemNumeros(): void
    {
        $texto = TextoDoAlerta::padrao('Silva Advogados', null, null);

        self::assertStringContainsString('• O nosso único WhatsApp é nosso número oficial. Não usamos', $texto);
        self::assertStringNotContainsString('foi identificado', $texto);
        self::assertStringNotContainsString('—', $texto);
        self::assertStringNotContainsString('–', $texto);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function variaveis(): iterable
    {
        yield 'primeiro nome' => ['Olá, {primeiro_nome}.', 'Marcos  Andrade', 'Olá, Marcos.'];
        yield 'nome inteiro' => ['Caro(a) {nome}.', ' Ana Paula Souza ', 'Caro(a) Ana Paula Souza.'];
        yield 'espaço e maiúsculas' => ['{ Primeiro_Nome } e { NOME }', 'Ana Souza', 'Ana e Ana Souza'];
        yield 'outra chave fica' => ['{cpf} de {primeiro_nome}', 'Ana', '{cpf} de Ana'];
        yield 'sem variável' => ['Texto fixo.', 'Ana', 'Texto fixo.'];
    }

    #[DataProvider('variaveis')]
    #[TestDox('preencher troca as variáveis do desenho: $_dataName')]
    public function testPreencher(string $texto, string $nome, string $esperado): void
    {
        self::assertSame($esperado, TextoDoAlerta::preencher($texto, $nome));
    }

    #[TestDox('a prévia usa o cliente de exemplo do desenho')]
    public function testPrevia(): void
    {
        self::assertSame('Olá, Marcos. (Marcos Andrade)', TextoDoAlerta::previa('Olá, {primeiro_nome}. ({nome})'));
    }
}
