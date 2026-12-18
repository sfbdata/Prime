<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Whatsapp\DTO\LinhaDaPlanilhaDeContatos;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Importacao\PlanilhaDeContatos;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(PlanilhaDeContatos::class)]
final class PlanilhaDeContatosTest extends TestCase
{
    #[TestDox('Cabeçalho com nome e telefone é ignorado; as colunas saem na ordem do modelo e o número da linha conta o cabeçalho')]
    public function testCabecalhoIgnorado(): void
    {
        $linhas = PlanilhaDeContatos::ler("Nome;Telefone;Etiqueta;Consentimento;Origem do consentimento\nAna Souza;(61) 99999-0001;Clientes;Sim;Ficha assinada\n");

        self::assertCount(1, $linhas);
        self::assertEquals(new LinhaDaPlanilhaDeContatos(2, 'Ana Souza', '(61) 99999-0001', true, true, 'Ficha assinada'), $linhas[0]);
    }

    #[TestDox('Sem cabeçalho, com vírgula: a primeira linha já é contato')]
    public function testVirgulaSemCabecalho(): void
    {
        $linhas = PlanilhaDeContatos::ler("Bia,61999990002,,nao,\r\n\"Silva, Caio\",61999990003,,S,Balcão");

        self::assertCount(2, $linhas);
        self::assertSame(['Bia', 1, false, false, null], [$linhas[0]->nome, $linhas[0]->numero, $linhas[0]->temEtiqueta, $linhas[0]->consentimento, $linhas[0]->origem]);
        self::assertSame(['Silva, Caio', 2, true, 'Balcão'], [$linhas[1]->nome, $linhas[1]->numero, $linhas[1]->consentimento, $linhas[1]->origem]);
    }

    #[TestDox('Com cabeçalho em outra ordem, as colunas são achadas pelo nome')]
    public function testCabecalhoEmOutraOrdem(): void
    {
        $linhas = PlanilhaDeContatos::ler("Celular;Consentimento;Nome completo\n61999990004;sim;Davi");

        self::assertSame(['Davi', '61999990004', true], [$linhas[0]->nome, $linhas[0]->telefone, $linhas[0]->consentimento]);
    }

    #[TestDox('"Nome no WhatsApp" é a coluna do nome, não a do telefone')]
    public function testNomeNoWhatsapp(): void
    {
        $linhas = PlanilhaDeContatos::ler("Telefone;Nome no WhatsApp\n61999990006;Fábio");

        self::assertSame(['Fábio', '61999990006'], [$linhas[0]->nome, $linhas[0]->telefone]);
    }

    #[TestDox('Quebra de linha dentro de uma célula entre aspas não parte o contato em dois')]
    public function testQuebraDeLinhaEntreAspas(): void
    {
        $linhas = PlanilhaDeContatos::ler("Nome;Telefone\n\"Gabi\nSouza\";61999990007\nHelo;61999990008");

        self::assertCount(2, $linhas);
        self::assertSame(["Gabi\nSouza", '61999990007'], [$linhas[0]->nome, $linhas[0]->telefone]);
        self::assertSame('61999990008', $linhas[1]->telefone);
    }

    #[TestDox('Aspa no meio de uma célula sem aspas é texto: não junta o contato seguinte, e o número da linha é o do arquivo')]
    public function testAspaNoMeioDaCelula(): void
    {
        $linhas = PlanilhaDeContatos::ler("Nome;Telefone\n\"Gabi\nSouza\";61999990007\nJoao 5\" tela;61999990009\nIris;61999990010");

        self::assertSame(['Joao 5" tela', 4], [$linhas[1]->nome, $linhas[1]->numero]);
        self::assertSame(['Iris', 5], [$linhas[2]->nome, $linhas[2]->numero]);
    }

    #[TestDox('Aspa que nunca fecha numa planilha longa não trava a leitura')]
    public function testAspaQueNuncaFecha(): void
    {
        $inicio = microtime(true);
        $linhas = PlanilhaDeContatos::ler("\"Ana;61999990001\n" . str_repeat("Bia;61999990002\n", 40000));

        self::assertCount(1, $linhas);
        self::assertLessThan(5.0, microtime(true) - $inicio);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function respostasDeConsentimento(): iterable
    {
        foreach (['sim', 'SIM', 's', 'S', 'true', 'TRUE', '1'] as $sim) {
            yield $sim => [$sim, true];
        }
        foreach (['não', 'nao', 'n', '0', '', 'talvez'] as $nao) {
            yield 'não: ' . $nao => [$nao, false];
        }
    }

    #[DataProvider('respostasDeConsentimento')]
    #[TestDox('Consentimento "$resposta"')]
    public function testConsentimento(string $resposta, bool $esperado): void
    {
        self::assertSame($esperado, PlanilhaDeContatos::ler('Eva;61999990005;;' . $resposta)[0]->consentimento);
    }

    #[TestDox('BOM, linha em branco e linha só com separadores ficam de fora; a numeração segue a do arquivo')]
    public function testLinhasVaziasNaoContam(): void
    {
        $linhas = PlanilhaDeContatos::ler("\u{FEFF}Nome;Telefone\n\n;;;;\nFábio;61999990006");

        self::assertCount(1, $linhas);
        self::assertSame(4, $linhas[0]->numero);
        self::assertSame('Fábio', $linhas[0]->nome);
    }

    #[TestDox('Arquivo do Excel em Windows-1252 é lido com os acentos')]
    public function testWindows1252(): void
    {
        $linhas = PlanilhaDeContatos::ler((string) mb_convert_encoding("João;61999990007;;Sim;Balcão", 'Windows-1252', 'UTF-8'));

        self::assertSame(['João', 'Balcão'], [$linhas[0]->nome, $linhas[0]->origem]);
    }

    #[TestDox('O apóstrofo que a exportação põe contra fórmula sai na volta')]
    public function testApostrofoDaExportacaoSai(): void
    {
        $linhas = PlanilhaDeContatos::ler("'=Gil;'+55 61 99999-0008");

        self::assertSame(['=Gil', '+55 61 99999-0008'], [$linhas[0]->nome, $linhas[0]->telefone]);
    }

    #[TestDox('Só o cabeçalho: planilha vazia')]
    public function testSoCabecalho(): void
    {
        $this->expectExceptionObject(new PedidoRecusadoNoWhatsapp(PlanilhaDeContatos::VAZIA));
        PlanilhaDeContatos::ler("Nome;Telefone\n\n");
    }

    #[TestDox('Arquivo vazio: planilha vazia')]
    public function testArquivoVazio(): void
    {
        $this->expectExceptionObject(new PedidoRecusadoNoWhatsapp(PlanilhaDeContatos::VAZIA));
        PlanilhaDeContatos::ler("\u{FEFF}\n  \n");
    }

    #[TestDox('Até 5.000 linhas úteis passa; uma a mais é recusada')]
    public function testLimiteDeLinhas(): void
    {
        $cheia = "Nome;Telefone\n" . str_repeat("X;61999990009\n", PlanilhaDeContatos::LINHAS);
        self::assertCount(PlanilhaDeContatos::LINHAS, PlanilhaDeContatos::ler($cheia));

        $this->expectExceptionObject(new PedidoRecusadoNoWhatsapp(PlanilhaDeContatos::LONGA));
        PlanilhaDeContatos::ler($cheia . "Y;61999990010\n");
    }

    #[TestDox('Acima de 2 MB é recusada antes de ler')]
    public function testLimiteDeBytes(): void
    {
        $this->expectExceptionObject(new PedidoRecusadoNoWhatsapp(PlanilhaDeContatos::GRANDE));
        PlanilhaDeContatos::ler(str_repeat('a', PlanilhaDeContatos::BYTES + 1));
    }
}
