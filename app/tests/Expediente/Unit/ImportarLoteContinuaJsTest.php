<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Unit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * O "Importar em lote" quando algo falha (docs/specs/importar-pastas-em-lote.md, D6 revisto em 16/12/2026): erro de
 * uma pasta fica na linha dela, conexão caída para o lote. O script lido como texto; a parte do servidor (não criar em
 * dobro) está em tests/Expediente/Functional/ImportarLoteTentarDeNovoTest.php.
 */
#[CoversNothing]
#[Group('expediente')]
final class ImportarLoteContinuaJsTest extends TestCase
{
    #[TestDox('recusa ou erro de uma pasta fica na linha e não preenche o erro que para o lote')]
    public function testErroDeUmaPastaNaoParaOLote(): void
    {
        $criar = $this->funcao('criarPastaDaLinha');
        $inicio = strpos($criar, '(criada.http === 409 || criada.http === 422 || criada.http === 500)');
        self::assertNotFalse($inicio);
        $bloco = substr($criar, $inicio, (int) strpos($criar, 'return false;', $inicio) - $inicio);
        self::assertStringContainsString('p.erroLinha = ', $bloco);
        self::assertStringContainsString('conta.naoCriadas++;', $bloco);
        self::assertStringNotContainsString('s.erro', $bloco);
    }

    #[TestDox('sem resposta do servidor o lote para antes de marcar a linha, e as outras continuam à espera')]
    public function testConexaoCaidaPara(): void
    {
        $criar = $this->funcao('criarPastaDaLinha');
        self::assertLessThan(strpos($criar, 'p.erroLinha = criada.erro'), strpos($criar, "'expediente.js.lote.criar_falha_conexao'"));
        self::assertStringContainsString('i < sel.length && !s.erro', $this->funcao('importar'));
        self::assertStringContainsString('!(await conexaoViva())', $this->funcao('anexarDaLinha'));
        self::assertStringContainsString('!(await conexaoViva())', $this->funcao('criarSubpastas'));
    }

    #[TestDox('tentar de novo avisa o servidor da tentativa anterior e das pastas já confirmadas')]
    public function testNovaTentativaLevaAAnterior(): void
    {
        $dados = $this->funcao('dadosDaPasta');
        foreach (["'tentou_ha'", "'nome_tentado'", "'confirmadas'"] as $campo) {
            self::assertStringContainsString('dados.append(' . $campo, $dados);
        }
        self::assertGreaterThan(strpos($dados, 'if (p.duvida) {'), strpos($dados, "'tentou_ha'"));
        self::assertStringContainsString('p.duvida = p.duvida || tentativa;', $this->funcao('criarPastaDaLinha'), 'vale a hora da primeira tentativa');
    }

    #[TestDox('a pasta que parou no envio volta a ser enviada dali, sem passar pela criação')]
    public function testRetomaOEnvio(): void
    {
        self::assertStringContainsString('p.envio.proximo++', $this->funcao('anexarDaLinha'));
        $importar = $this->funcao('importar');
        self::assertLessThan(strpos($importar, 'criarPastaDaLinha('), strpos($importar, 'if (p.envio) {'));
        self::assertStringContainsString('p.envio', $this->funcao('pendentes'));
    }

    private function funcao(string $nome): string
    {
        $js = (string) file_get_contents(dirname(__DIR__, 3) . '/public/js/expediente-importar-lote.js');
        $inicio = strpos($js, 'function ' . $nome . '(');
        self::assertNotFalse($inicio, "a função {$nome} existe");
        $fim = strpos($js, "\n    }\n", $inicio);
        self::assertNotFalse($fim);

        return substr($js, $inicio, $fim - $inicio);
    }
}
