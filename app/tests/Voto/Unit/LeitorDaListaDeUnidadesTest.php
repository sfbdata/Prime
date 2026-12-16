<?php

declare(strict_types=1);

namespace App\Tests\Voto\Unit;

use App\Voto\DTO\LinhaDeUnidade;
use App\Voto\Enum\PesoDoVoto;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Service\LeitorDaListaDeUnidades;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * A lista de unidades colada pelo gestor (spec voto-assembleia-condominio, seção 1.4; regras de importação do desenho,
 * N97): colunas, cabeçalho, linhas inválidas com o motivo, duplicadas e fração com vírgula.
 */
#[CoversClass(LeitorDaListaDeUnidades::class)]
#[CoversClass(LinhaDeUnidade::class)]
final class LeitorDaListaDeUnidadesTest extends TestCase
{
    #[TestDox('Lê as seis colunas, pula o cabeçalho e as linhas vazias e normaliza a fração com vírgula')]
    public function testLeColunasECabecalho(): void
    {
        $texto = "Unidade; Bloco; Situação; Fração; Responsável; E-mail\n"
            . "101; A; quite; 0,025; Ana Souza; ana@exemplo.com\n"
            . "\n"
            . "102;A;;0.0310;;\n";

        $lidas = (new LeitorDaListaDeUnidades())->ler($texto, PesoDoVoto::Fracao);

        self::assertSame([], $lidas['invalidas']);
        self::assertSame([], $lidas['duplicadas']);
        self::assertCount(2, $lidas['validas']);
        [$primeira, $segunda] = $lidas['validas'];
        self::assertSame(2, $primeira->linha);
        self::assertSame('101', $primeira->identificacao);
        self::assertSame('A', $primeira->bloco);
        self::assertSame('quite', $primeira->situacao);
        self::assertSame('0.025000', $primeira->fracao);
        self::assertSame('Ana Souza', $primeira->responsavel);
        self::assertSame('ana@exemplo.com', $primeira->email);
        self::assertSame(4, $segunda->linha);
        self::assertNull($segunda->situacao);
        self::assertSame('0.031000', $segunda->fracao);
        self::assertNull($segunda->responsavel);
        self::assertNull($segunda->email);
    }

    #[TestDox('Aceita a lista colada de uma planilha, separada por tabulação')]
    public function testSeparadoPorTabulacao(): void
    {
        $lidas = (new LeitorDaListaDeUnidades())->ler("201\tB\t\t\tCarlos\t", PesoDoVoto::Unidade);

        self::assertCount(1, $lidas['validas']);
        self::assertSame('B', $lidas['validas'][0]->bloco);
        self::assertNull($lidas['validas'][0]->fracao, 'um voto por unidade: fração vazia é aceita');
        self::assertSame('Carlos', $lidas['validas'][0]->responsavel);
    }

    /** @return iterable<string, array{string, PesoDoVoto, string}> */
    public static function linhasInvalidas(): iterable
    {
        yield 'sem a unidade' => ['; A; ; 0,02', PesoDoVoto::Fracao, 'Linha sem a unidade.'];
        yield 'sem fração na assembleia por fração ideal' => ['101; A', PesoDoVoto::Fracao, 'Informe a fração ideal.'];
        yield 'fração com letra' => ['101; A; ; 0,0x', PesoDoVoto::Fracao, 'Fração inválida.'];
        yield 'fração negativa' => ['101; A; ; -1', PesoDoVoto::Unidade, 'Fração inválida.'];
        yield 'fração zero' => ['101; A; ; 0,000', PesoDoVoto::Fracao, 'A fração precisa ser maior que zero.'];
        yield 'fração inválida com CPF e e-mail inválidos' => ['101; A; ; 0,0x; Ana; ana@; ; ; 123', PesoDoVoto::Fracao, 'Fração inválida.'];
    }

    #[DataProvider('linhasInvalidas')]
    #[TestDox('Linha inválida entra no relatório com o número da linha e o motivo: $_dataName')]
    public function testLinhaInvalida(string $linha, PesoDoVoto $peso, string $motivo): void
    {
        $lidas = (new LeitorDaListaDeUnidades())->ler("102; A; ; 0,02\n" . $linha, $peso);

        self::assertCount(1, $lidas['validas']);
        self::assertSame([['linha' => 2, 'motivo' => $motivo]], $lidas['invalidas']);
    }

    #[TestDox('A mesma unidade no mesmo bloco repetida é duplicada (sem diferença de caixa); em outro bloco não é')]
    public function testDuplicadas(): void
    {
        $texto = "101; A; ; 0,02\n101; B; ; 0,02\n101; a; ; 0,03\n";

        $lidas = (new LeitorDaListaDeUnidades())->ler($texto, PesoDoVoto::Fracao);

        self::assertCount(2, $lidas['validas']);
        self::assertSame([3], $lidas['duplicadas']);
    }

    #[TestDox('O cabeçalho só é pulado na primeira linha com conteúdo')]
    public function testCabecalhoSoNaPrimeiraLinha(): void
    {
        $lidas = (new LeitorDaListaDeUnidades())->ler("101; A\nnumero; A\n", PesoDoVoto::Unidade);

        self::assertCount(2, $lidas['validas']);
        self::assertSame('numero', $lidas['validas'][1]->identificacao);
    }

    #[TestDox('O cabeçalho do modelo de cada cenário (Matrícula, CPF, Número de inscrição...) também é pulado')]
    public function testCabecalhoDeCadaCenario(): void
    {
        foreach (\App\Voto\Enum\CenarioDaAssembleia::cases() as $cenario) {
            $lidas = (new LeitorDaListaDeUnidades())->ler($cenario->identificacao() . "; " . $cenario->grupo() . "\n77; X\n", PesoDoVoto::Unidade);

            self::assertCount(1, $lidas['validas'], $cenario->value);
            self::assertSame('77', $lidas['validas'][0]->identificacao);
        }
    }

    #[TestDox('Modelos antigos da associação abriam com "CPF": esse cabeçalho continua sendo pulado')]
    public function testCabecalhoCpfDosModelosAntigos(): void
    {
        $lidas = (new LeitorDaListaDeUnidades())->ler("CPF; Categoria\n77; X\n", PesoDoVoto::Unidade);

        self::assertCount(1, $lidas['validas']);
        self::assertSame('77', $lidas['validas'][0]->identificacao);
    }

    #[TestDox('Tabela da tela: não pula a 1ª linha chamada "Unidade", mantém aspas e ponto e vírgula do nome e numera como na tela')]
    public function testTabelaDaTelaSemCabecalhoENumeracaoDaTela(): void
    {
        $lidas = (new LeitorDaListaDeUnidades())->lerTabela([
            ['Unidade', '', '', '', 'Zé "Silva"; Júnior, filho', 'ze@exemplo.com', '', '', ''],
            ['', '', '', '', '', '', '', '', ''],
            ['', '', '', '', 'Sem unidade', '', '', '', ''],
        ], PesoDoVoto::Unidade, pularCabecalho: false);

        self::assertCount(1, $lidas['validas']);
        self::assertSame('Unidade', $lidas['validas'][0]->identificacao);
        self::assertSame('Zé "Silva"; Júnior, filho', $lidas['validas'][0]->responsavel);
        self::assertSame([3], array_column($lidas['invalidas'], 'linha'), 'a linha 3 da tela, mesmo com a 2 vazia');
    }

    #[TestDox('Mais de 3000 linhas de uma vez são recusadas')]
    public function testLimiteDeLinhas(): void
    {
        $this->expectException(OperacaoInvalidaNaAssembleiaException::class);
        $this->expectExceptionMessage('Cole no máximo 3000 linhas por vez.');

        (new LeitorDaListaDeUnidades())->ler(str_repeat("1; A\n", LeitorDaListaDeUnidades::LIMITE_DE_LINHAS), PesoDoVoto::Unidade);
    }

    #[TestDox('A coluna 9 CPF aceita com ou sem pontuação e guarda só os dígitos; ausente fica nula')]
    public function testCpfValidoAusente(): void
    {
        $texto = "101; A; ; ; Ana; ana@exemplo.com; ; ; 529.982.247-25\n102; A; ; ; Beto; ; ; ; 11144477735\n103; A\n";

        $lidas = (new LeitorDaListaDeUnidades())->ler($texto, PesoDoVoto::Unidade);

        self::assertSame([], $lidas['invalidas']);
        self::assertSame(['52998224725', '11144477735', null], array_map(static fn (LinhaDeUnidade $l): ?string => $l->cpf, $lidas['validas']));
    }

    #[TestDox('CPF com dígito verificador errado, curto ou repetido ENTRA com a marca Corrigir; o CPF da linha fica nulo')]
    public function testCpfInvalidoEntraComMarca(): void
    {
        $texto = "101; A; ; ; Ana; ; ; ; 529.982.247-26\n102; A; ; ; Beto; ; ; ; 123\n103; A; ; ; Caio; ; ; ; 111.111.111-11\n104; A; ; ; Dora; ; ; ; 529.982.247-25\n";

        $lidas = (new LeitorDaListaDeUnidades())->ler($texto, PesoDoVoto::Unidade);

        self::assertSame([], $lidas['invalidas']);
        self::assertCount(4, $lidas['validas']);
        self::assertSame([null, null, null, '52998224725'], array_map(static fn (LinhaDeUnidade $l): ?string => $l->cpf, $lidas['validas']));
        self::assertSame(
            [['cpf' => '529.982.247-26'], ['cpf' => '123'], ['cpf' => '111.111.111-11'], []],
            array_map(static fn (LinhaDeUnidade $l): array => $l->corrigir, $lidas['validas']),
        );
    }

    #[TestDox('E-mail inválido ENTRA com a marca Corrigir; o e-mail da linha fica nulo')]
    public function testEmailInvalidoEntraComMarca(): void
    {
        $lidas = (new LeitorDaListaDeUnidades())->ler("101; A; ; 0,02; Ana; ana@\n102; A; ; 0,02; Beto; beto@exemplo.com\n", PesoDoVoto::Fracao);

        self::assertSame([], $lidas['invalidas']);
        self::assertNull($lidas['validas'][0]->email);
        self::assertSame(['email' => 'ana@'], $lidas['validas'][0]->corrigir);
        self::assertSame('beto@exemplo.com', $lidas['validas'][1]->email);
        self::assertSame([], $lidas['validas'][1]->corrigir);
    }

    #[TestDox('CPF e e-mail inválidos na mesma linha: entra com as duas marcas e nenhum dos dois valores nas colunas')]
    public function testOsDoisInvalidos(): void
    {
        $lidas = (new LeitorDaListaDeUnidades())->ler("101; A; ; ; Ana; ana@; ; ; 12345\n", PesoDoVoto::Unidade);

        self::assertSame([], $lidas['invalidas']);
        self::assertNull($lidas['validas'][0]->cpf);
        self::assertNull($lidas['validas'][0]->email);
        self::assertSame(['cpf' => '12345', 'email' => 'ana@'], $lidas['validas'][0]->corrigir);
        self::assertSame('Ana', $lidas['validas'][0]->responsavel);
    }

    #[TestDox('Pela tabela da tela e pelo arquivo (lerTabela) vale a mesma regra: entra com a marca')]
    public function testTabelaTambemMarca(): void
    {
        $lidas = (new LeitorDaListaDeUnidades())->lerTabela([['101', '', '', '', 'Ana', 'sem-arroba', '', '', '']], PesoDoVoto::Unidade, pularCabecalho: false);

        self::assertSame([], $lidas['invalidas']);
        self::assertSame(['email' => 'sem-arroba'], $lidas['validas'][0]->corrigir);
    }

    #[TestDox('Fração inválida com CPF inválido continua recusando a linha inteira')]
    public function testFracaoInvalidaContinuaRecusada(): void
    {
        $lidas = (new LeitorDaListaDeUnidades())->ler("101; A; ; abc; Ana; ana@; ; ; 123\n", PesoDoVoto::Fracao);

        self::assertSame([], $lidas['validas']);
        self::assertSame([['linha' => 1, 'motivo' => 'Fração inválida.']], $lidas['invalidas']);
    }

    #[TestDox('Linha duplicada com CPF inválido segue duplicada e não entra')]
    public function testDuplicadaComCpfInvalido(): void
    {
        $lidas = (new LeitorDaListaDeUnidades())->ler("101; A; ; ; Ana\n101; A; ; ; Ana; ; ; ; 123\n", PesoDoVoto::Unidade);

        self::assertCount(1, $lidas['validas']);
        self::assertSame([2], $lidas['duplicadas']);
    }

    #[TestDox('O valor guardado na marca é cortado, sem caracteres de controle; valor só invisível vira "?" para a marca existir')]
    public function testValorDaMarcaCortadoELimpo(): void
    {
        $longo = str_repeat('9', 100);
        $lidas = (new LeitorDaListaDeUnidades())->ler("101; A; ; ; Ana; ; ; ; " . $longo . "\n", PesoDoVoto::Unidade);
        self::assertSame(30, mb_strlen($lidas['validas'][0]->corrigir['cpf']));

        $lidas = (new LeitorDaListaDeUnidades())->lerTabela([['101', '', '', '', '', "a\x00b@\u{200B}", '', '', "\u{200B}"]], PesoDoVoto::Unidade, pularCabecalho: false);
        self::assertSame(['cpf' => '?', 'email' => 'a b@'], array_intersect_key($lidas['validas'][0]->corrigir, ['email' => 1, 'cpf' => 1]));
    }

    #[TestDox('lerUmaLinha (Editar) continua recusando CPF e e-mail inválidos')]
    public function testLerUmaLinhaContinuaRecusando(): void
    {
        $leitor = new LeitorDaListaDeUnidades();
        try {
            $leitor->lerUmaLinha(['101', 'A', '', '', '', '', '', '', '123'], PesoDoVoto::Unidade);
            self::fail('CPF inválido deveria ser recusado');
        } catch (OperacaoInvalidaNaAssembleiaException $e) {
            self::assertSame('CPF inválido.', $e->getMessage());
        }
        $this->expectException(OperacaoInvalidaNaAssembleiaException::class);
        $this->expectExceptionMessage('E-mail inválido.');
        $leitor->lerUmaLinha(['101', 'A', '', '', '', 'ana@', '', '', ''], PesoDoVoto::Unidade);
    }

    #[TestDox('Primeira linha de dados com e-mail sem "@" ("ana.exemplo.com") entra com a marca: não é cabeçalho')]
    public function testPrimeiraLinhaComEmailSemArrobaEntraComMarca(): void
    {
        $lidas = (new LeitorDaListaDeUnidades())->ler("Cobertura;A;;;Ana;ana.exemplo.com\n", PesoDoVoto::Unidade);

        self::assertSame([], $lidas['invalidas']);
        self::assertSame(['email' => 'ana.exemplo.com'], $lidas['validas'][0]->corrigir);
    }

    #[TestDox('Cabeçalho não reconhecido na primeira linha ("E-mail" sem "@", ponto nem dígito) é inválido, não unidade marcada')]
    public function testCabecalhoNaoReconhecidoNaoEntra(): void
    {
        $lidas = (new LeitorDaListaDeUnidades())->ler("Apartamento;Bloco;;;Nome;E-mail;Telefone\n101;A;;;Ana;ana@exemplo.com\n", PesoDoVoto::Unidade);

        self::assertSame([['linha' => 1, 'motivo' => 'Parece o cabeçalho da planilha.']], $lidas['invalidas']);
        self::assertCount(1, $lidas['validas']);
        self::assertSame('101', $lidas['validas'][0]->identificacao);

        $comCpf = (new LeitorDaListaDeUnidades())->ler("Apartamento;Bloco;;;Nome;;;;Documento\n101;A\n", PesoDoVoto::Unidade);
        self::assertSame('Parece o cabeçalho da planilha.', $comCpf['invalidas'][0]['motivo']);
    }

    #[TestDox('Primeira linha de dados com e-mail ou CPF errado de verdade (tem "@" ou dígito) continua entrando com a marca')]
    public function testPrimeiraLinhaDeDadosErradaEntraComMarca(): void
    {
        $lidas = (new LeitorDaListaDeUnidades())->ler("101;A;;;Ana;ana@;;;123\n", PesoDoVoto::Unidade);

        self::assertSame([], $lidas['invalidas']);
        self::assertSame(['cpf' => '123', 'email' => 'ana@'], $lidas['validas'][0]->corrigir);
    }

    #[TestDox('A tabela da tela (sem cabeçalho) não tem a heurística: "E-mail" na primeira linha é dado marcado')]
    public function testTabelaDaTelaNaoPulaCabecalho(): void
    {
        $lidas = (new LeitorDaListaDeUnidades())->lerTabela([['101', '', '', '', 'Ana', 'sem-arroba', '', '', '']], PesoDoVoto::Unidade, pularCabecalho: false);

        self::assertSame([], $lidas['invalidas']);
        self::assertCount(1, $lidas['validas']);
    }

    /** @return iterable<string, array{int, int, bool}> total de linhas, quantas com e-mail inválido, se a importação é recusada */
    public static function limitesDaColunaTrocada(): iterable
    {
        yield '4 linhas, todas marcadas: passa' => [4, 4, false];
        yield '5 linhas, 2 marcadas: passa' => [5, 2, false];
        yield '5 linhas, 3 marcadas: recusa' => [5, 3, true];
        yield '6 linhas, exatamente a metade: passa' => [6, 3, false];
        yield '6 linhas, 4 marcadas: recusa' => [6, 4, true];
    }

    #[DataProvider('limitesDaColunaTrocada')]
    #[TestDox('Coluna trocada (mais da metade marcada, com 5 ou mais linhas) recusa tudo: $_dataName')]
    public function testColunaTrocada(int $total, int $marcadas, bool $recusa): void
    {
        $linhas = [];
        for ($i = 1; $i <= $total; ++$i) {
            $linhas[] = $i <= $marcadas ? "{$i};A;;;Nome;sem-arroba-{$i}@" : "{$i};A;;;Nome;ok{$i}@exemplo.com";
        }
        $texto = implode("\n", $linhas);
        $leitor = new LeitorDaListaDeUnidades();
        if ($recusa) {
            $this->expectException(OperacaoInvalidaNaAssembleiaException::class);
            $this->expectExceptionMessage('Mais da metade das linhas veio com CPF ou e-mail inválido. Confira a ordem das colunas da planilha e envie de novo.');
        }

        $lidas = $leitor->ler($texto, PesoDoVoto::Unidade);

        self::assertCount($total, $lidas['validas']);
    }

    #[TestDox('A recusa por coluna trocada vale também para a tabela da tela')]
    public function testColunaTrocadaNaTabela(): void
    {
        $tabela = array_map(static fn (int $i): array => [(string) $i, '', '', '', 'Nome', 'x@', '', '', ''], range(1, 5));

        $this->expectException(OperacaoInvalidaNaAssembleiaException::class);
        (new LeitorDaListaDeUnidades())->lerTabela($tabela, PesoDoVoto::Unidade, pularCabecalho: false);
    }
}
