<?php

declare(strict_types=1);

namespace App\Tests\Voto\Unit;

use App\Entity\Tenant\Tenant;
use App\Voto\DTO\ResultadoDaImportacao;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\OpcaoDaPauta;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\PesoDoVoto;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Entity\OcorrenciaDaUnidade;
use App\Voto\Enum\OrigemDaOcorrencia;
use App\Voto\Repository\OcorrenciaDaUnidadeRepository;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\ArquivoDeUnidades;
use App\Voto\Service\LeitorDaListaDeUnidades;
use App\Voto\Service\TokenDaUnidade;
use App\Voto\UseCase\ImportarUnidadesUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Importação da lista de unidades (spec voto-assembleia-condominio, Gestor item 4): só acrescenta (quem já está na
 * lista conta como duplicada, para os links enviados continuarem valendo), relata inválidas e duplicadas, guarda só o
 * hash do token e fica bloqueada depois da abertura da primeira pauta.
 */
#[CoversClass(ImportarUnidadesUseCase::class)]
#[CoversClass(ResultadoDaImportacao::class)]
final class ImportarUnidadesUseCaseTest extends TestCase
{
    #[TestDox('Acrescenta as válidas; a que já estava na lista e a repetida no texto são duplicadas; a sem unidade é inválida')]
    public function testImporta(): void
    {
        $tenant = new Tenant();
        $assembleia = new Assembleia($tenant, 'AGO 2026', PesoDoVoto::Unidade, 'Gestora');
        new UnidadeDaAssembleia($assembleia, '101', 'semente-antiga', 'hash-antigo', 'A');
        $tokens = new TokenDaUnidade('segredo-de-teste');
        $salvas = [];
        $unidades = $this->createMock(UnidadeDaAssembleiaRepository::class);
        $unidades->expects(self::exactly(2))->method('salvar')->willReturnCallback(static function (UnidadeDaAssembleia $u) use (&$salvas): void {
            $salvas[] = $u;
        });
        $assembleias = $this->assembleias($tenant, $assembleia);
        $assembleias->expects(self::once())->method('salvar')->with($assembleia, true);

        $resultado = (new ImportarUnidadesUseCase(
            $assembleias,
            $unidades,
            new LeitorDaListaDeUnidades(),
            $tokens,
            new ArquivoDeUnidades(),
            self::serializacao(),
            $this->createMock(OcorrenciaDaUnidadeRepository::class),
        ))
            ->executar($tenant, 7, "101; A\n102; A; quite; ; Ana; ana@exemplo.com\n103; A; inadimplente\n; B\n102; A\n");

        self::assertSame(2, $resultado->importadas);
        self::assertSame([['linha' => 4, 'motivo' => 'Linha sem a unidade.']], $resultado->invalidas);
        self::assertSame([1, 5], $resultado->duplicadas);
        self::assertSame(5, $resultado->total());
        self::assertSame(['102', '103'], array_map(static fn (UnidadeDaAssembleia $u): string => $u->getIdentificacao(), $salvas));
        self::assertTrue($salvas[0]->isApta());
        self::assertFalse($salvas[1]->isApta(), 'inadimplente fica na lista como não apta');
        self::assertSame('ana@exemplo.com', $salvas[0]->getEmail());
        self::assertSame($tokens->hash($tokens->token($salvas[0]->getSemente())), $salvas[0]->getTokenHash());
        self::assertNotSame($salvas[0]->getSemente(), $salvas[1]->getSemente());
    }

    #[TestDox('Ocorrência opcional (8ª coluna): entra com origem importação e sem avaliação, mesmo em unidade não apta, e corta em 80')]
    public function testImportaComOcorrencia(): void
    {
        $tenant = new Tenant();
        $assembleia = new Assembleia($tenant, 'AGO 2026', PesoDoVoto::Unidade, 'Gestora');
        $ocorrencias = [];
        $repositorio = $this->createMock(OcorrenciaDaUnidadeRepository::class);
        $repositorio->method('salvar')->willReturnCallback(static function (OcorrenciaDaUnidade $o) use (&$ocorrencias): void {
            $ocorrencias[(string) $o->getUnidade()->getIdentificacao()] = $o;
        });

        (new ImportarUnidadesUseCase(
            $this->assembleias($tenant, $assembleia),
            $this->createMock(UnidadeDaAssembleiaRepository::class),
            new LeitorDaListaDeUnidades(),
            new TokenDaUnidade('segredo-de-teste'),
            new ArquivoDeUnidades(),
            self::serializacao(),
            $repositorio,
        ))
            ->executar($tenant, 7, "101;A;;;;;;Cadastro desatualizado\n102;A;inadimplente;;;;;" . str_repeat('x', 100) . "\n103;A\n");

        self::assertSame(['101', '102'], array_map('strval', array_keys($ocorrencias)), 'sem a coluna, nenhuma ocorrência');
        self::assertSame('Cadastro desatualizado', $ocorrencias['101']->getTexto());
        self::assertSame(OrigemDaOcorrencia::Importacao, $ocorrencias['101']->getOrigem());
        self::assertSame('Importação da lista', $ocorrencias['101']->getRegistradaPorNome());
        self::assertNull($ocorrencias['101']->getAvaliacao());
        self::assertNull($ocorrencias['102']->getAvaliacao(), 'a importação nunca abre avaliação, nem em unidade não apta');
        self::assertSame(80, mb_strlen($ocorrencias['102']->getTexto()));
    }

    #[TestDox('Telefone opcional (7ª coluna): fica só com os dígitos; vazio ou sem dígito vira nulo')]
    public function testImportaComTelefone(): void
    {
        $tenant = new Tenant();
        $assembleia = new Assembleia($tenant, 'AGO 2026', PesoDoVoto::Unidade, 'Gestora');
        $salvas = [];
        $unidades = $this->createMock(UnidadeDaAssembleiaRepository::class);
        $unidades->method('salvar')->willReturnCallback(static function (UnidadeDaAssembleia $u) use (&$salvas): void {
            $salvas[$u->getIdentificacao()] = $u;
        });

        (new ImportarUnidadesUseCase(
            $this->assembleias($tenant, $assembleia),
            $unidades,
            new LeitorDaListaDeUnidades(),
            new TokenDaUnidade('segredo-de-teste'),
            new ArquivoDeUnidades(),
            self::serializacao(),
            $this->createMock(OcorrenciaDaUnidadeRepository::class),
        ))
            ->executar($tenant, 7, "Unidade;Bloco;Situação;Fração;Responsável;E-mail;Telefone\n101;A;;;Ana;;(61) 99999-0001\n102;A;;;;;\n103;A;;;;;sem telefone\n104;A\n");

        self::assertSame('61999990001', $salvas['101']->getTelefone());
        self::assertNull($salvas['102']->getTelefone());
        self::assertNull($salvas['103']->getTelefone());
        self::assertNull($salvas['104']->getTelefone());
    }

    #[TestDox('O CPF da coluna 9 entra na unidade só com dígitos; o CPF inválido entra com a marca Corrigir e a coluna fica nula')]
    public function testImportaCpf(): void
    {
        $tenant = new Tenant();
        $assembleia = new Assembleia($tenant, 'AGO 2026', PesoDoVoto::Unidade, 'Gestora');
        $salvas = [];
        $unidades = $this->createMock(UnidadeDaAssembleiaRepository::class);
        $unidades->method('salvar')->willReturnCallback(static function (UnidadeDaAssembleia $u) use (&$salvas): void {
            $salvas[$u->getIdentificacao()] = $u;
        });
        $assembleias = $this->assembleias($tenant, $assembleia);

        $resultado = (new ImportarUnidadesUseCase(
            $assembleias,
            $unidades,
            new LeitorDaListaDeUnidades(),
            new TokenDaUnidade('segredo-de-teste'),
            new ArquivoDeUnidades(),
            self::serializacao(),
            $this->createMock(OcorrenciaDaUnidadeRepository::class),
        ))->executar($tenant, 7, "101;A;;;Ana;;;;529.982.247-25\n102;A;;;Beto;;;;111\n103;A;;;Caio\n");

        self::assertSame(3, $resultado->importadas);
        self::assertSame(1, $resultado->comCorrecao);
        self::assertSame([], $resultado->invalidas);
        self::assertSame(3, $resultado->total());
        self::assertSame('52998224725', $salvas['101']->getCpf());
        self::assertNull($salvas['103']->getCpf());
        self::assertNull($salvas['102']->getCpf(), 'o valor inválido nunca vai para a coluna cpf');
        self::assertSame(['cpf' => '111'], $salvas['102']->getMarcaCorrigir());
        self::assertSame([], $salvas['101']->getMarcaCorrigir());
    }

    /** @return iterable<string, array{string}> */
    public static function caminhosDaImportacao(): iterable
    {
        yield 'texto colado' => ['texto'];
        yield 'tabela da tela' => ['tabela'];
        yield 'arquivo CSV' => ['arquivo'];
    }

    #[DataProvider('caminhosDaImportacao')]
    #[TestDox('Pelos três caminhos da importação, CPF e e-mail inválidos entram com a marca e o relatório fecha: $_dataName')]
    public function testMarcaPelosTresCaminhos(string $caminho): void
    {
        $tenant = new Tenant();
        $assembleia = new Assembleia($tenant, 'AGO 2026', PesoDoVoto::Unidade, 'Gestora');
        $salvas = [];
        $unidades = $this->createMock(UnidadeDaAssembleiaRepository::class);
        $unidades->method('salvar')->willReturnCallback(static function (UnidadeDaAssembleia $u) use (&$salvas): void {
            $salvas[$u->getIdentificacao()] = $u;
        });
        $caso = (new ImportarUnidadesUseCase(
            $this->assembleias($tenant, $assembleia),
            $unidades,
            new LeitorDaListaDeUnidades(),
            new TokenDaUnidade('segredo-de-teste'),
            new ArquivoDeUnidades(),
            self::serializacao(),
            $this->createMock(OcorrenciaDaUnidadeRepository::class),
        ));
        $linhas = [
            ['101', 'A', '', '', 'Ana', 'ana@', '', '', '529.982.247-25'],
            ['102', 'A', '', '', 'Beto', 'beto@exemplo.com', '', '', '123'],
            ['103', 'A', '', '', 'Caio', 'caio@', '', '', '11144477735'],
            ['104', 'A', '', '', 'Dora', 'dora@', '', '', '987'],
            ['', 'A', '', '', 'Sem unidade'],
            ['101', 'A', '', '', 'Repetida'],
            ['105', 'A', '', '', 'Ok', 'ok@exemplo.com', '', '', '52998224725'],
            ['106', 'A', '', '', 'Ok', 'ok6@exemplo.com'],
            ['107', 'A', '', '', 'Ok', 'ok7@exemplo.com'],
            ['108', 'A', '', '', 'Ok', 'ok8@exemplo.com'],
        ];
        $resultado = match ($caminho) {
            'texto' => $caso->executar($tenant, 7, implode("\n", array_map(static fn (array $l): string => implode(';', $l), $linhas))),
            'tabela' => $caso->executarTabela($tenant, 7, array_map(static fn (array $l): array => array_pad($l, 9, ''), $linhas)),
            default => $caso->executarArquivo($tenant, 7, self::csv($linhas)),
        };

        self::assertSame(8, $resultado->importadas);
        self::assertSame(4, $resultado->comCorrecao, 'exatamente a metade ainda entra');
        self::assertCount(1, $resultado->invalidas);
        self::assertCount(1, $resultado->duplicadas);
        self::assertSame(10, $resultado->total(), 'importadas + inválidas + duplicadas fecham com as linhas lidas');
        self::assertSame(['email' => 'ana@'], $salvas['101']->getMarcaCorrigir(), 'CPF válido não vira marca');
        self::assertSame(['cpf' => '123'], $salvas['102']->getMarcaCorrigir());
        self::assertSame(['email' => 'caio@'], $salvas['103']->getMarcaCorrigir());
        self::assertSame(['cpf' => '987', 'email' => 'dora@'], $salvas['104']->getMarcaCorrigir());
        self::assertNull($salvas['104']->getEmail());
        self::assertNull($salvas['104']->getCpf());
        self::assertSame('Dora', $salvas['104']->getResponsavel());
        self::assertTrue($salvas['104']->isApta());
        self::assertSame([], $salvas['105']->getMarcaCorrigir());
    }

    #[TestDox('Reimportar unidade que já está na lista com marca continua duplicada')]
    public function testReimportarContinuaDuplicada(): void
    {
        $tenant = new Tenant();
        $assembleia = new Assembleia($tenant, 'AGO 2026', PesoDoVoto::Unidade, 'Gestora');
        new UnidadeDaAssembleia($assembleia, '101', 'semente', 'hash', 'A', marcaCorrigir: ['cpf' => '123']);
        $unidades = $this->createMock(UnidadeDaAssembleiaRepository::class);
        $unidades->expects(self::never())->method('salvar');

        $resultado = (new ImportarUnidadesUseCase(
            $this->assembleias($tenant, $assembleia),
            $unidades,
            new LeitorDaListaDeUnidades(),
            new TokenDaUnidade('segredo-de-teste'),
            new ArquivoDeUnidades(),
            self::serializacao(),
            $this->createMock(OcorrenciaDaUnidadeRepository::class),
        ))->executar($tenant, 7, '101;A;;;Ana;;;;123');

        self::assertSame(0, $resultado->importadas);
        self::assertSame([1], $resultado->duplicadas);
    }

    #[TestDox('Coluna trocada: recusa a importação inteira, não grava nada e a lista que já existia fica intacta')]
    public function testColunaTrocadaNaoGravaNada(): void
    {
        $tenant = new Tenant();
        $assembleia = new Assembleia($tenant, 'AGO 2026', PesoDoVoto::Unidade, 'Gestora');
        $existente = new UnidadeDaAssembleia($assembleia, '900', 'semente-antiga', 'hash-antigo', 'A', responsavel: 'Antiga', email: 'antiga@exemplo.com');
        $unidades = $this->createMock(UnidadeDaAssembleiaRepository::class);
        $unidades->expects(self::never())->method('salvar');
        $assembleias = $this->assembleias($tenant, $assembleia);
        $assembleias->expects(self::never())->method('salvar');

        try {
            (new ImportarUnidadesUseCase(
                $assembleias,
                $unidades,
                new LeitorDaListaDeUnidades(),
                new TokenDaUnidade('segredo-de-teste'),
                new ArquivoDeUnidades(),
                self::serializacao(),
                $this->createMock(OcorrenciaDaUnidadeRepository::class),
            ))->executar($tenant, 7, "1;A;;;N;a@\n2;A;;;N;b@\n3;A;;;N;c@\n4;A;;;N;d@\n5;A;;;N;ok@exemplo.com\n");
            self::fail('devia recusar');
        } catch (OperacaoInvalidaNaAssembleiaException $e) {
            self::assertStringContainsString('Confira a ordem das colunas', $e->getMessage());
        }

        self::assertCount(1, $assembleia->getUnidades());
        self::assertSame($existente, $assembleia->getUnidades()->first());
        self::assertSame('antiga@exemplo.com', $existente->getEmail());
        self::assertSame([], $existente->getMarcaCorrigir());
    }

    /** @param list<list<string>> $linhas */
    private static function csv(array $linhas): UploadedFile
    {
        $caminho = tempnam(sys_get_temp_dir(), 'unidades') . '.csv';
        file_put_contents($caminho, implode("\n", array_map(static fn (array $l): string => implode(';', $l), $linhas)));

        return new UploadedFile($caminho, 'unidades.csv', 'text/csv', null, true);
    }

    #[TestDox('O modelo para baixar traz a coluna Telefone depois de E-mail')]
    public function testModeloTrazTelefone(): void
    {
        ob_start();
        (new ArquivoDeUnidades())->modelo()->sendContent();
        $bytes = (string) ob_get_clean();
        $caminho = tempnam(sys_get_temp_dir(), 'modelo');
        file_put_contents($caminho, $bytes);
        try {
            $linha = \PhpOffice\PhpSpreadsheet\IOFactory::load($caminho)->getSheet(0)->toArray()[0];
        } finally {
            unlink($caminho);
        }

        self::assertSame(['Unidade', 'Bloco', 'Situação', 'Fração', 'Responsável', 'E-mail', 'Telefone', 'Ocorrência', 'CPF'], $linha);
    }

    #[TestDox('O modelo do cenário abre com o rótulo da identificação e do grupo do cenário')]
    public function testModeloComRotulosDoCenario(): void
    {
        ob_start();
        (new ArquivoDeUnidades())->modelo(\App\Voto\Enum\CenarioDaAssembleia::Cooperativa)->sendContent();
        $bytes = (string) ob_get_clean();
        $caminho = tempnam(sys_get_temp_dir(), 'modelo');
        file_put_contents($caminho, $bytes);
        try {
            $linha = \PhpOffice\PhpSpreadsheet\IOFactory::load($caminho)->getSheet(0)->toArray()[0];
        } finally {
            unlink($caminho);
        }

        self::assertSame(['Matrícula de cooperado', 'Núcleo'], \array_slice($linha, 0, 2));
    }

    #[TestDox('Depois da abertura da primeira pauta a lista fica bloqueada')]
    public function testBloqueadaDepoisDaAbertura(): void
    {
        $tenant = new Tenant();
        $assembleia = new Assembleia($tenant, 'AGO 2026', PesoDoVoto::Unidade, 'Gestora');
        $pauta = new PautaDaAssembleia($assembleia, 1, 'Contas');
        new OpcaoDaPauta($pauta, 1, 'Sim');
        new OpcaoDaPauta($pauta, 2, 'Não');
        new OpcaoDaPauta($pauta, 0, 'Abstenção', true);
        new UnidadeDaAssembleia($assembleia, '101', 'semente', 'hash');
        $assembleia->publicar();
        $pauta->abrir('Mesa', 1, null);
        $unidades = $this->createMock(UnidadeDaAssembleiaRepository::class);
        $unidades->expects(self::never())->method('salvar');

        $this->expectException(OperacaoInvalidaNaAssembleiaException::class);
        $this->expectExceptionMessage('A lista fica bloqueada depois da abertura da votação.');

        (new ImportarUnidadesUseCase(
            $this->assembleias($tenant, $assembleia),
            $unidades,
            new LeitorDaListaDeUnidades(),
            new TokenDaUnidade('segredo'),
            new ArquivoDeUnidades(),
            self::serializacao(),
            $this->createMock(OcorrenciaDaUnidadeRepository::class),
        ))
            ->executar($tenant, 7, '102; A');
    }

    private function assembleias(Tenant $tenant, Assembleia $assembleia): AssembleiaRepository&MockObject
    {
        $assembleias = $this->createMock(AssembleiaRepository::class);
        $assembleias->method('buscarDoEscritorio')->with(7, $tenant)->willReturn($assembleia);

        return $assembleias;
    }
    private static function serializacao(): \App\Voto\Service\SerializacaoDaConfiguracao
    {
        return new \App\Voto\Service\SerializacaoDaConfiguracao(new \Symfony\Component\Lock\LockFactory(new \Symfony\Component\Lock\Store\InMemoryStore()));
    }

}
