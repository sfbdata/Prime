<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Telefone;

use App\Shared\Telefone\NormalizadorDeTelefoneDoBrasil;
use App\Shared\Telefone\TelefoneE164;
use App\Shared\Telefone\TelefoneInvalidoException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * O serviço único de telefone da frente 62 (spec docs/specs/whatsapp-api-oficial-1812.md, §6).
 *
 * Os casos aceitos são os jeitos que o sistema grava telefone hoje: a máscara da janela de contato do Cliente, o texto
 * livre do formulário antigo e da Cobrança, os dígitos do Trabalho Externo e do perfil, e o `wa_id` da Meta. Os
 * recusados são os que exigiriam adivinhar.
 */
#[CoversClass(NormalizadorDeTelefoneDoBrasil::class)]
#[CoversClass(TelefoneE164::class)]
#[CoversClass(TelefoneInvalidoException::class)]
final class NormalizadorDeTelefoneDoBrasilTest extends TestCase
{
    private NormalizadorDeTelefoneDoBrasil $normalizador;

    protected function setUp(): void
    {
        $this->normalizador = new NormalizadorDeTelefoneDoBrasil();
    }

    /** @return iterable<string, array{string, string}> */
    public static function aceitos(): iterable
    {
        // Celular com o nono dígito.
        yield 'máscara da janela de contato do Cliente' => ['(61) 99999-8888', '5561999998888'];
        yield 'só dígitos, como no Trabalho Externo' => ['61999998888', '5561999998888'];
        yield 'com o 55, só dígitos' => ['5561999998888', '5561999998888'];
        yield 'com +55 e máscara' => ['+55 (61) 99999-8888', '5561999998888'];
        yield 'com +55 colado' => ['+5561999998888', '5561999998888'];
        yield 'com 0055' => ['0055 61 99999 8888', '5561999998888'];
        yield 'com 0 antes do DDD' => ['(061) 99999-8888', '5561999998888'];
        yield 'com +55 entre parênteses' => ['(+55) 61 99999-8888', '5561999998888'];
        yield 'com pontos' => ['61.99999.8888', '5561999998888'];
        yield 'com espaços e tabulação nas pontas' => ["  \t61 9 9999 8888 \n", '5561999998888'];
        yield 'com texto em volta' => ['WhatsApp: (11) 98765-4321', '5511987654321'];
        yield 'DDD de São Paulo' => ['11987654321', '5511987654321'];
        yield 'DDD 55 do Rio Grande do Sul, sem o código do país' => ['(55) 99123-4567', '5555991234567'];
        yield 'DDD 55 com o código do país' => ['555599123-4567', '5555991234567'];
        yield 'DDD 99, o último' => ['(99) 98111-2222', '5599981112222'];
        // Celular gravado antes do nono dígito: ganha o 9.
        yield 'celular antigo com máscara' => ['(61) 9999-8888', '5561999998888'];
        yield 'celular antigo começando com 8' => ['61 8765-4321', '5561987654321'];
        yield 'celular antigo começando com 7' => ['6178765432', '5561978765432'];
        yield 'celular antigo começando com 6' => ['6168765432', '5561968765432'];
        yield 'wa_id da Meta sem o nono dígito' => ['556199998888', '5561999998888'];
        yield 'wa_id da Meta com + na frente' => ['+556199998888', '5561999998888'];
        // Fixo.
        yield 'fixo com máscara' => ['(61) 3333-4444', '556133334444'];
        yield 'fixo só dígitos' => ['6133334444', '556133334444'];
        yield 'fixo com 55' => ['556133334444', '556133334444'];
        yield 'fixo com +55' => ['+55 61 3333-4444', '556133334444'];
        yield 'fixo começando com 2' => ['(21) 2222-3333', '552122223333'];
        yield 'fixo começando com 4' => ['(48) 4444-5555', '554844445555'];
        yield 'fixo começando com 5' => ['(51) 5555-6666', '555155556666'];
        yield 'fixo com 0 antes do DDD' => ['061 3333-4444', '556133334444'];
        // De fora do Brasil, só com + ou 00.
        yield 'Portugal com +' => ['+351 912 345 678', '351912345678'];
        yield 'Estados Unidos com +' => ['+1 (202) 555-0123', '12025550123'];
        yield 'Reino Unido com 00' => ['00 44 7911 123456', '447911123456'];
        yield 'wa_id de fora com +' => ['+447911123456', '447911123456'];
        yield 'de fora com + entre parênteses' => ['(+44) 7911 123456', '447911123456'];
    }

    #[DataProvider('aceitos')]
    #[TestDox('Aceita $digitado como $esperado')]
    public function testAceita(string $digitado, string $esperado): void
    {
        self::assertSame($esperado, $this->normalizador->normalizar($digitado)->digitos);
        self::assertSame($esperado, $this->normalizador->tentarNormalizar($digitado)?->digitos);
    }

    /** @return iterable<string, array{string, string}> */
    public static function recusados(): iterable
    {
        yield 'vazio' => ['', TelefoneInvalidoException::VAZIO];
        yield 'só espaços' => ['   ', TelefoneInvalidoException::VAZIO];
        yield 'só texto' => ['mesmo do celular', TelefoneInvalidoException::VAZIO];
        yield 'só sinais' => ['() -', TelefoneInvalidoException::VAZIO];
        yield 'celular sem DDD' => ['99999-8888', TelefoneInvalidoException::SEM_DDD];
        yield 'fixo sem DDD' => ['3333-4444', TelefoneInvalidoException::SEM_DDD];
        yield 'DDD que não existe (20)' => ['(20) 99999-8888', TelefoneInvalidoException::DDD_INEXISTENTE];
        yield 'DDD que não existe (23)' => ['2333334444', TelefoneInvalidoException::DDD_INEXISTENTE];
        yield 'DDD que não existe (10)' => ['10999998888', TelefoneInvalidoException::DDD_INEXISTENTE];
        yield 'DDD que não existe (50) com 55' => ['5550999998888', TelefoneInvalidoException::DDD_INEXISTENTE];
        yield '0800' => ['0800 123 4567', TelefoneInvalidoException::NUMERO_DE_SERVICO];
        yield '0300' => ['0300 123 4567', TelefoneInvalidoException::NUMERO_DE_SERVICO];
        yield '0500' => ['0500-123-4567', TelefoneInvalidoException::NUMERO_DE_SERVICO];
        yield '0900' => ['09001234567', TelefoneInvalidoException::NUMERO_DE_SERVICO];
        yield '4004 sem DDD' => ['4004-0001', TelefoneInvalidoException::SEM_DDD];
        yield 'nove dígitos que não começam com 9' => ['61899998888', TelefoneInvalidoException::NUMERO_INEXISTENTE];
        yield 'número que começa com 1' => ['6113334444', TelefoneInvalidoException::NUMERO_INEXISTENTE];
        yield 'número que começa com 0' => ['6103334444', TelefoneInvalidoException::NUMERO_INEXISTENTE];
        yield 'curto demais' => ['61 9999', TelefoneInvalidoException::QUANTIDADE_DE_DIGITOS];
        yield 'dois telefones no mesmo campo' => ['(61) 99999-8888 / (61) 3333-4444', TelefoneInvalidoException::MAIS_DE_UM_NUMERO];
        yield 'dois telefones com vírgula' => ['61999998888, 6133334444', TelefoneInvalidoException::MAIS_DE_UM_NUMERO];
        yield 'com ramal' => ['(61) 3333-4444 ramal 21', TelefoneInvalidoException::MAIS_DE_UM_NUMERO];
        yield 'com ramal abreviado' => ['(61) 3333-4444 r.21', TelefoneInvalidoException::MAIS_DE_UM_NUMERO];
        yield 'número antes do telefone' => ['casa 2 (61) 3333-4444', TelefoneInvalidoException::DDD_INEXISTENTE];
        yield 'com 0 e dígitos a mais no fim' => ['061999998888 12', TelefoneInvalidoException::QUANTIDADE_DE_DIGITOS];
        yield 'com 0 e dígitos a mais colados' => ['06133334444 12', TelefoneInvalidoException::QUANTIDADE_DE_DIGITOS];
        yield 'com 0, celular e dois dígitos colados' => ['06199999888812', TelefoneInvalidoException::QUANTIDADE_DE_DIGITOS];
        yield 'com 0, fixo e dois dígitos colados' => ['0613333444412', TelefoneInvalidoException::QUANTIDADE_DE_DIGITOS];
        yield 'com 0 e operadora (sem a lista de operadoras, não se adivinha)' => ['0 21 61 99999-8888', TelefoneInvalidoException::QUANTIDADE_DE_DIGITOS];
        yield 'com 0 e operadora, fixo' => ['0 21 61 3333-4444', TelefoneInvalidoException::QUANTIDADE_DE_DIGITOS];
        yield 'dígito a mais' => ['619999988881', TelefoneInvalidoException::QUANTIDADE_DE_DIGITOS];
        yield 'com 55 e dígito a menos' => ['+55 61 9999-888', TelefoneInvalidoException::QUANTIDADE_DE_DIGITOS];
        yield 'com 55 e dígito a mais' => ['+55 61 99999-88881', TelefoneInvalidoException::QUANTIDADE_DE_DIGITOS];
        yield '0 com quantidade que não fecha' => ['0 61 9999', TelefoneInvalidoException::QUANTIDADE_DE_DIGITOS];
        yield 'de fora sem + nem 00' => ['447911123456', TelefoneInvalidoException::QUANTIDADE_DE_DIGITOS];
        yield 'de fora curto demais' => ['+44 123', TelefoneInvalidoException::INTERNACIONAL_INVALIDO];
        yield 'de fora com mais de 15 dígitos' => ['+44 7911 1234 5678 90', TelefoneInvalidoException::INTERNACIONAL_INVALIDO];
        yield 'de fora começando com 0' => ['+0 44 7911 123456', TelefoneInvalidoException::INTERNACIONAL_INVALIDO];
        yield 'só o +' => ['+', TelefoneInvalidoException::VAZIO];
    }

    #[DataProvider('recusados')]
    #[TestDox('Recusa $digitado ($motivo)')]
    public function testRecusa(string $digitado, string $motivo): void
    {
        self::assertNull($this->normalizador->tentarNormalizar($digitado));
        try {
            $this->normalizador->normalizar($digitado);
            self::fail('Deveria recusar: ' . $digitado);
        } catch (TelefoneInvalidoException $e) {
            self::assertSame($motivo, $e->motivo);
        }
    }

    #[TestDox('tentarNormalizar devolve null para nulo')]
    public function testNuloViraNulo(): void
    {
        self::assertNull($this->normalizador->tentarNormalizar(null));
    }

    #[TestDox('O mesmo celular, escrito de 8 jeitos, vira o mesmo E.164')]
    public function testMesmoNumeroDeJeitosDiferentes(): void
    {
        $jeitos = ['(61) 99999-8888', '61999998888', '5561999998888', '+55 61 99999-8888', '(61) 9999-8888', '556199998888', '061 99999 8888', '(+55) 61 9999-8888'];
        $resultados = array_unique(array_map(fn (string $j): string => $this->normalizador->normalizar($j)->digitos, $jeitos));

        self::assertSame(['5561999998888'], array_values($resultados));
    }

    #[TestDox('Normalizar o que já foi normalizado não muda nada')]
    public function testIdempotente(): void
    {
        foreach (['5561999998888', '556133334444', '+447911123456'] as $valor) {
            $uma = $this->normalizador->normalizar($valor);
            self::assertTrue($uma->igualA($this->normalizador->normalizar($uma->comMais())));
        }
        self::assertSame('5561999998888', $this->normalizador->normalizar('5561999998888')->digitos);
    }

    #[TestDox('Celular do Brasil: DDD, celular, formatado e com o +')]
    public function testCelularDoBrasil(): void
    {
        $telefone = $this->normalizador->normalizar('(61) 9999-8888');

        self::assertTrue($telefone->doBrasil());
        self::assertTrue($telefone->celular());
        self::assertSame('61', $telefone->ddd());
        self::assertSame('(61) 99999-8888', $telefone->formatado());
        self::assertSame('+5561999998888', $telefone->comMais());
        self::assertSame('5561999998888', (string) $telefone);
    }

    #[TestDox('Fixo do Brasil: não é celular e sai com 8 dígitos')]
    public function testFixoDoBrasil(): void
    {
        $telefone = $this->normalizador->normalizar('6133334444');

        self::assertTrue($telefone->doBrasil());
        self::assertFalse($telefone->celular());
        self::assertSame('(61) 3333-4444', $telefone->formatado());
    }

    #[TestDox('De fora do Brasil: sem DDD, sem celular, formatado com o +')]
    public function testDeFora(): void
    {
        $telefone = $this->normalizador->normalizar('+351 912 345 678');

        self::assertFalse($telefone->doBrasil());
        self::assertFalse($telefone->celular());
        self::assertNull($telefone->ddd());
        self::assertSame('+351912345678', $telefone->formatado());
    }

    #[TestDox('deDigitos aceita o valor da coluna e recusa o que não é E.164 só com dígitos')]
    public function testDeDigitos(): void
    {
        self::assertSame('5561999998888', TelefoneE164::deDigitos('5561999998888')->digitos);

        $invalidos = [
            '+5561999998888', '(61) 99999-8888', '0561999998888', '1234567', '1234567890123456', '',
            "5561999998888\n", "447911123456\n", ' 5561999998888',
            '5520999998888', // DDD 20 não existe
            '551234567', // do Brasil curto demais
            '556199998888', // celular sem o nono dígito: a coluna só guarda a forma normalizada
            '556113334444', // fixo começando com 1
            '55618999988881', // 14 dígitos com o 55
        ];
        foreach ($invalidos as $invalido) {
            try {
                TelefoneE164::deDigitos($invalido);
                self::fail('Deveria recusar: ' . $invalido);
            } catch (TelefoneInvalidoException $e) {
                self::assertSame(TelefoneInvalidoException::INTERNACIONAL_INVALIDO, $e->motivo);
            }
        }
    }

    #[TestDox('O que deDigitos aceita é exatamente o que o normalizador produz')]
    public function testDeDigitosAceitaOQueONormalizadorProduz(): void
    {
        foreach (self::aceitos() as [$digitado, $esperado]) {
            self::assertTrue(TelefoneE164::deDigitos($esperado)->igualA($this->normalizador->normalizar($digitado)), $digitado);
        }
    }

    #[TestDox('Limite aceito: com 10 ou 11 dígitos, o 55 é o DDD do Rio Grande do Sul, mesmo que falte um dígito de um número com o código do país')]
    public function testDddCinquentaECincoComOnzeDigitos(): void
    {
        self::assertSame('5555919999888', $this->normalizador->normalizar('55919999888')->digitos);
        self::assertSame('5555919999888', $this->normalizador->normalizar('(55) 91999-9888')->digitos);
    }

    #[TestDox('Os 67 DDDs do Brasil são aceitos, e nenhum outro de 11 a 99')]
    public function testTodosOsDdds(): void
    {
        $aceitos = [];
        for ($ddd = 11; $ddd <= 99; ++$ddd) {
            if (null !== $this->normalizador->tentarNormalizar($ddd . '33334444')) {
                $aceitos[] = $ddd;
            }
        }

        self::assertCount(67, $aceitos);
        self::assertNotContains(20, $aceitos);
        self::assertNotContains(23, $aceitos);
        self::assertNotContains(29, $aceitos);
        self::assertNotContains(36, $aceitos);
        self::assertNotContains(39, $aceitos);
        self::assertNotContains(50, $aceitos);
        self::assertNotContains(52, $aceitos);
        self::assertNotContains(56, $aceitos);
        self::assertNotContains(60, $aceitos);
        self::assertNotContains(70, $aceitos);
        self::assertNotContains(72, $aceitos);
        self::assertNotContains(76, $aceitos);
        self::assertNotContains(78, $aceitos);
        self::assertNotContains(80, $aceitos);
        self::assertNotContains(90, $aceitos);
    }
}
