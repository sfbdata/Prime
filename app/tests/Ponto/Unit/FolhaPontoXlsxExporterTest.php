<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Ponto\Entity\JustificativaPonto;
use App\Ponto\Enum\TipoJustificativa;
use App\Ponto\Service\FolhaPontoXlsxExporter;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Achado de auditoria interna F12 e F18 (spec `docs/specs/seguranca-b-ponto.md` §1.2): o texto livre da folha de ponto
 * sai na planilha com o tipo string, igual ao que foi digitado, e nunca como fórmula.
 *
 * A planilha é gerada, gravada e lida de volta do arquivo: o que se prova é o que o programa de planilha recebe.
 *
 * Sem a correção, só o prefixo `=` falha: a biblioteca já gravava `+`, `-` e `@` como texto. Os quatro ficam como
 * proteção, para que continuem saindo como texto se o modo de gravar mudar.
 */
#[CoversClass(FolhaPontoXlsxExporter::class)]
final class FolhaPontoXlsxExporterTest extends TestCase
{
    /** Os campos de texto livre do escritório, do empregado e do responsável. */
    private const CAMPOS = ['nomeEmpresa', 'enderecoLinha1', 'enderecoLinha2', 'nomeUsuario', 'responsavelAssinatura'];

    /**
     * @param array<string, mixed>       $contexto
     * @param list<array<string, mixed>> $linhas
     */
    private function gerar(array $contexto, array $linhas = []): Worksheet
    {
        $resposta = (new FolhaPontoXlsxExporter())->exportar($linhas, 'folha.xlsx', $contexto + ['mes' => 10, 'ano' => 2026]);

        ob_start();
        $resposta->sendContent();
        $binario = (string) ob_get_clean();

        $arquivo = tempnam(sys_get_temp_dir(), 'folha_ponto_');
        self::assertIsString($arquivo);
        file_put_contents($arquivo, $binario);

        try {
            return IOFactory::load($arquivo)->getActiveSheet();
        } finally {
            unlink($arquivo);
        }
    }

    /** A célula cujo valor é exatamente o texto, ou falha se não houver. */
    private function celulaCom(Worksheet $aba, string $texto): Cell
    {
        foreach ($aba->getRowIterator() as $linha) {
            foreach ($linha->getCellIterator() as $celula) {
                if ($celula->getValue() === $texto) {
                    return $celula;
                }
            }
        }
        self::fail('nenhuma célula com o texto: ' . $texto);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function prefixos(): iterable
    {
        yield 'igual' => ['='];
        yield 'mais' => ['+'];
        yield 'menos' => ['-'];
        yield 'arroba' => ['@'];
    }

    #[DataProvider('prefixos')]
    #[TestDox('Texto livre que começa com $prefixo sai como string e igual ao digitado')]
    public function testTextoLivreSaiComoString(string $prefixo): void
    {
        $contexto = [];
        foreach (self::CAMPOS as $campo) {
            $contexto[$campo] = $prefixo . 'Texto do campo ' . $campo;
        }

        $aba = $this->gerar($contexto);

        foreach ($contexto as $campo => $texto) {
            $celula = $this->celulaCom($aba, $texto);
            self::assertSame(DataType::TYPE_STRING, $celula->getDataType(), 'o campo ' . $campo . ' não saiu como string');
            self::assertSame($texto, $celula->getValue(), 'o campo ' . $campo . ' mudou');
        }
        $nomeNaLinha = $this->celulaCom($aba, 'Nome: ' . $contexto['nomeUsuario']);
        self::assertSame(DataType::TYPE_STRING, $nomeNaLinha->getDataType());
    }

    #[TestDox('Nome comum sai igual a antes, no cabeçalho e nas assinaturas')]
    public function testNomeComumSaiIgual(): void
    {
        $aba = $this->gerar([
            'nomeEmpresa'           => 'Escritório Silva & Souza',
            'enderecoLinha1'        => 'Rua das Flores, 123',
            'enderecoLinha2'        => 'Brasília/DF',
            'nomeUsuario'           => 'Maria da Silva',
            'responsavelAssinatura' => 'João Souza',
        ]);

        foreach (['Escritório Silva & Souza', 'Rua das Flores, 123', 'Brasília/DF', 'Maria da Silva', 'João Souza', 'Nome: Maria da Silva'] as $texto) {
            self::assertSame(DataType::TYPE_STRING, $this->celulaCom($aba, $texto)->getDataType());
        }
        self::assertSame('Maria da Silva', $aba->getCell('A' . $this->celulaCom($aba, 'João Souza')->getRow())->getValue());
    }

    #[TestDox('E11: o Descanso Semanal Remunerado sai do dado da folha (desenho L693), não mais fixo em Conforme')]
    public function testDescansoSemanalDaFolha(): void
    {
        $this->celulaCom($this->gerar(['descansoSemanalConforme' => false]), 'Descanso Semanal Remunerado:  ✗ Não Conforme');
        $this->celulaCom($this->gerar(['descansoSemanalConforme' => true]), 'Descanso Semanal Remunerado:  ✓ Conforme');
        $this->celulaCom($this->gerar([]), 'Descanso Semanal Remunerado:  ✓ Conforme');
        self::addToAssertionCount(3);
    }

    #[TestDox('Justificativa em análise sai como "(em análise)" e a recusada como "(recusada)", os nomes do desenho (E16)')]
    public function testSituacaoDaJustificativaComOsNomesDoDesenho(): void
    {
        $aba = $this->gerar([], [$this->linhaComJustificativa(5, 'pendente'), $this->linhaComJustificativa(6, 'rejeitado')]);

        $tipo = TipoJustificativa::Audiencia->label();
        self::assertSame(DataType::TYPE_STRING, $this->celulaCom($aba, $tipo . ' (em análise)')->getDataType());
        $this->celulaCom($aba, $tipo . ' (recusada)');
        foreach ($aba->getRowIterator() as $linha) {
            foreach ($linha->getCellIterator() as $celula) {
                self::assertStringNotContainsString('(pendente)', (string) $celula->getValue(), 'o nome de antes voltou');
            }
        }
    }

    #[TestDox('M19.1: a coluna K "Reconhecimento facial" por último, com "Não (Saída)" e "Sim" (o texto do PDF), vazia sem facial, e a legenda do vazio nas observações')]
    public function testColunaDoReconhecimentoFacial(): void
    {
        $dia = fn (int $numero, array $facial): array => ['diaMes' => $numero, 'diaSemana' => 'Seg', 'fimSemana' => false, 'isFeriado' => false, 'nomeFeriado' => null,
            'entrada' => '08:00:00', 'repouso' => null, 'retorno' => null, 'saida' => '17:00:00',
            'horasTrabalhadas' => '09:00', 'horasExtras' => '00:00', 'bancoHoras' => '00:00', 'justificativa' => null] + $facial;
        $aba = $this->gerar([], [
            $dia(5, ['facial' => 'nao', 'facialPorBatida' => ['entrada' => true, 'saida' => false]]),
            $dia(6, ['facial' => 'sim', 'facialPorBatida' => ['entrada' => true, 'saida' => true]]),
            $dia(7, ['facial' => null, 'facialPorBatida' => []]),
        ]);

        $cabecalho = $this->celulaCom($aba, "Reconhecimento\nfacial");
        self::assertSame('K', $cabecalho->getColumn());
        self::assertSame("Justificativa /\nObservações", $aba->getCell('J' . $cabecalho->getRow())->getValue(), 'a J continua a mesma, antes da K');
        self::assertSame('K', $aba->getHighestDataColumn($cabecalho->getRow()), 'a K é a última');
        $nao = $this->celulaCom($aba, 'Não (Saída)');
        self::assertSame(['K', DataType::TYPE_STRING], [$nao->getColumn(), $nao->getDataType()]);
        self::assertSame('05', $aba->getCell('A' . $nao->getRow())->getValue());
        self::assertSame('Sim', $aba->getCell('K' . ($nao->getRow() + 1))->getValue());
        self::assertContains($aba->getCell('K' . ($nao->getRow() + 2))->getValue(), [null, ''], 'sem facial: vazia');
        $this->celulaCom($aba, '• ' . FolhaPontoXlsxExporter::LEGENDA_DO_FACIAL);
        self::assertSame('Reconhecimento facial vazio: sem reconhecimento facial.', FolhaPontoXlsxExporter::LEGENDA_DO_FACIAL);
    }

    #[TestDox('M19.1: título, período, regime, empregado, observações, assinaturas e rodapé vão até a K; a K cabe as quatro batidas sem a facial')]
    public function testFaixasVaoAteAColunaDoFacial(): void
    {
        $aba = $this->gerar([], [['diaMes' => 5, 'diaSemana' => 'Seg', 'fimSemana' => false, 'isFeriado' => false, 'nomeFeriado' => null,
            'entrada' => '08:00:00', 'repouso' => '12:00:00', 'retorno' => '13:00:00', 'saida' => '17:00:00',
            'horasTrabalhadas' => '08:00', 'horasExtras' => '00:00', 'bancoHoras' => '00:00', 'justificativa' => null,
            'facial' => 'nao', 'facialPorBatida' => ['entrada' => false, 'repouso' => false, 'retorno' => false, 'saida' => false]]]);

        $mesclagens = array_values($aba->getMergeCells());
        foreach ($mesclagens as $faixa) {
            self::assertDoesNotMatchRegularExpression('/^[A-I]\d+:J\d+$/', $faixa, 'nenhuma faixa vinda de antes para na J: ' . $faixa);
        }
        $comecos = static fn (string $celula): array => array_values(array_filter($mesclagens, static fn (string $f): bool => str_starts_with($f, $celula . ':')));
        self::assertSame(['A1:K1'], $comecos('A1'), 'o título');
        self::assertSame(['A2:K2'], $comecos('A2'), 'o período');
        foreach (['REGIME DE JORNADA', 'DADOS DO EMPREGADO', 'OBSERVAÇÕES GERAIS', 'Assinatura do Responsável'] as $texto) {
            $celula = $this->celulaCom($aba, $texto)->getCoordinate();
            self::assertMatchesRegularExpression('/:K\d+$/', $comecos($celula)[0] ?? '', $texto);
        }
        $rodape = $this->celulaCom($aba, 'Base Legal: Art. 74, §2º da CLT  |  Portaria MTP nº 671/2021  |  Art. 13 da Portaria nº 3.626/91  (Esta folha de ponto substitui o Quadro de Horário de Trabalho, inclusive o de menores.)');
        self::assertMatchesRegularExpression('/:K\d+$/', $comecos($rodape->getCoordinate())[0] ?? '', 'o rodapé');

        $quatro = $this->celulaCom($aba, 'Não (Entrada, Repouso, Retorno, Saída)');
        self::assertSame('K', $quatro->getColumn());
        self::assertTrue($aba->getStyle($quatro->getCoordinate())->getAlignment()->getWrapText(), 'quebra de texto na K');
        // Arial 8 numa linha: a largura (em caracteres do "0" da fonte padrão, 11) passa do tamanho do texto.
        self::assertGreaterThanOrEqual(mb_strlen('Não (Entrada, Repouso, Retorno, Saída)') * 8 / 11, $aba->getColumnDimension('K')->getWidth());
    }

    /** @return array<string, mixed> Um dia útil sem batidas, com uma justificativa na situação dada. */
    private function linhaComJustificativa(int $dia, string $situacao): array
    {
        $justificativa = (new JustificativaPonto())->setTipo(TipoJustificativa::Audiencia->value)->setStatus($situacao);

        return [
            'diaMes' => $dia, 'diaSemana' => 'Seg', 'fimSemana' => false, 'isFeriado' => false, 'nomeFeriado' => null,
            'entrada' => null, 'repouso' => null, 'retorno' => null, 'saida' => null,
            'horasTrabalhadas' => '00:00', 'horasExtras' => '00:00', 'bancoHoras' => '00:00',
            'justificativa' => $justificativa,
        ];
    }
}
