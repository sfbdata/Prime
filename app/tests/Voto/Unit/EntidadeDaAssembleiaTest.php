<?php

declare(strict_types=1);

namespace App\Tests\Voto\Unit;

use App\Entity\Tenant\Tenant;
use App\Voto\DTO\AssembleiaInput;
use App\Voto\Entity\Assembleia;
use App\Voto\Enum\PesoDoVoto;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\PautaDaAssembleiaRepository;
use App\Voto\Service\CnpjDaEntidade;
use App\Voto\Service\OpcoesDaPauta;
use App\Voto\Service\PautasDaEtapa1;
use App\Voto\Service\SerializacaoDaConfiguracao;
use App\Voto\UseCase\AdicionarPautaUseCase;
use App\Voto\UseCase\CriarAssembleiaUseCase;
use App\Voto\UseCase\EditarAssembleiaUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Validator\Validation;

/** Nome da entidade e CNPJ da assembleia (F1-4): opcionais, só dígitos gravados, só em rascunho. */
#[CoversClass(Assembleia::class)]
#[CoversClass(CriarAssembleiaUseCase::class)]
#[CoversClass(EditarAssembleiaUseCase::class)]
final class EntidadeDaAssembleiaTest extends TestCase
{
    use ComFotosDasCandidaturas;

    /** As pautas da etapa 1, com os mesmos dublês dos outros testes de pauta (nada vai ao banco nem ao armazenamento). */
    private function pautasDaEtapa1(): PautasDaEtapa1
    {
        $pautas = $this->createMock(PautaDaAssembleiaRepository::class);
        $adicionar = new AdicionarPautaUseCase($this->createMock(AssembleiaRepository::class), $pautas, new OpcoesDaPauta(), new SerializacaoDaConfiguracao(new LockFactory(new InMemoryStore())), $this->fotosDasCandidaturas());

        return new PautasDaEtapa1($adicionar, $pautas);
    }

    private function cnpjs(): CnpjDaEntidade
    {
        return new CnpjDaEntidade(Validation::createValidator());
    }

    #[TestDox('Criar grava o nome aparado e o CNPJ só com dígitos')]
    public function testCriarGravaEntidade(): void
    {
        $salva = null;
        $repo = $this->createMock(AssembleiaRepository::class);
        $repo->expects(self::once())->method('salvar')->willReturnCallback(static function (Assembleia $a) use (&$salva): void {
            $salva = $a;
        });

        (new CriarAssembleiaUseCase($repo, $this->cnpjs(), $this->pautasDaEtapa1()))->executar(new Tenant(), new AssembleiaInput('AGO', 'fracao', '  Residencial Jardim ', '11.222.333/0001-81'), 'Gestora');

        self::assertInstanceOf(Assembleia::class, $salva);
        self::assertSame('Residencial Jardim', $salva->getEntidadeNome());
        self::assertSame('11222333000181', $salva->getCnpj());
    }

    #[TestDox('A entidade guarda o CNPJ com letras e recusa minúsculas, máscara e letra no dígito verificador')]
    public function testEntidadeGuardaCnpjComLetras(): void
    {
        $assembleia = new Assembleia(new Tenant(), 'AGO', PesoDoVoto::Unidade, 'Gestora');
        $assembleia->identificarEntidade('Jardim', '12ABC34501DE35');
        self::assertSame('12ABC34501DE35', $assembleia->getCnpj());

        foreach (['12abc34501de35', '12.ABC.345/01DE-35', '12ABC34501DE3X'] as $errado) {
            try {
                $assembleia->identificarEntidade('Jardim', $errado);
                self::fail('devia recusar ' . $errado);
            } catch (OperacaoInvalidaNaAssembleiaException) {
                self::assertSame('12ABC34501DE35', $assembleia->getCnpj());
            }
        }
    }

    #[TestDox('Criar sem entidade nem CNPJ deixa os dois nulos')]
    public function testCriarSemEntidade(): void
    {
        $salva = null;
        $repo = $this->createMock(AssembleiaRepository::class);
        $repo->method('salvar')->willReturnCallback(static function (Assembleia $a) use (&$salva): void {
            $salva = $a;
        });

        (new CriarAssembleiaUseCase($repo, $this->cnpjs(), $this->pautasDaEtapa1()))->executar(new Tenant(), new AssembleiaInput('AGO', 'unidade'), 'Gestora');

        self::assertNull($salva->getEntidadeNome());
        self::assertNull($salva->getCnpj());
    }

    #[TestDox('Criar recusa CNPJ com dígito verificador errado e não salva nada')]
    public function testCriarRecusaCnpjInvalido(): void
    {
        $repo = $this->createMock(AssembleiaRepository::class);
        $repo->expects(self::never())->method('salvar');

        $this->expectException(OperacaoInvalidaNaAssembleiaException::class);
        (new CriarAssembleiaUseCase($repo, $this->cnpjs(), $this->pautasDaEtapa1()))->executar(new Tenant(), new AssembleiaInput('AGO', 'fracao', 'Jardim', '11.222.333/0001-82'), 'Gestora');
    }

    #[TestDox('Editar troca a entidade e limpa o CNPJ quando vem vazio; CNPJ inválido recusa sem mexer no título')]
    public function testEditar(): void
    {
        $tenant = new Tenant();
        $assembleia = new Assembleia($tenant, 'AGO', PesoDoVoto::Fracao, 'Gestora');
        $assembleia->identificarEntidade('Velho', '11222333000181');
        $repo = $this->createMock(AssembleiaRepository::class);
        $repo->method('buscarDoEscritorio')->willReturn($assembleia);
        $usecase = new EditarAssembleiaUseCase($repo, new SerializacaoDaConfiguracao(new LockFactory(new InMemoryStore())), $this->cnpjs(), $this->pautasDaEtapa1(), $this->fotosDasCandidaturas());

        $usecase->executar($tenant, 1, new AssembleiaInput('AGO nova', 'fracao', 'Novo', ''));
        self::assertSame('Novo', $assembleia->getEntidadeNome());
        self::assertNull($assembleia->getCnpj());
        self::assertSame('AGO nova', $assembleia->getTitulo());

        try {
            $usecase->executar($tenant, 1, new AssembleiaInput('Outro título', 'fracao', 'Novo', '123'));
            self::fail('CNPJ inválido devia recusar');
        } catch (OperacaoInvalidaNaAssembleiaException) {
            self::assertSame('AGO nova', $assembleia->getTitulo(), 'o título não mudou');
        }
    }

    #[TestDox('A entidade não muda depois de publicada e a coluna nunca guarda máscara')]
    public function testSoEmRascunhoESemMascara(): void
    {
        $assembleia = new Assembleia(new Tenant(), 'AGO', PesoDoVoto::Unidade, 'Gestora');
        try {
            $assembleia->identificarEntidade('Jardim', '11.222.333/0001-81');
            self::fail('a entidade recebe só dígitos');
        } catch (OperacaoInvalidaNaAssembleiaException) {
        }

        $publicada = new Assembleia(new Tenant(), 'AGO', PesoDoVoto::Unidade, 'Gestora');
        (new \ReflectionProperty(Assembleia::class, 'estado'))->setValue($publicada, \App\Voto\Enum\EstadoDaAssembleia::Publicada);
        $this->expectException(OperacaoInvalidaNaAssembleiaException::class);
        $publicada->identificarEntidade('Jardim', null);
    }

    #[TestDox('Rótulos dos campos: padrão Unidade e Bloco; criar e editar gravam o nome aparado e vazio volta ao padrão')]
    public function testRotulosDosCampos(): void
    {
        $tenant = new Tenant();
        $assembleia = new Assembleia($tenant, 'Eleição', PesoDoVoto::Unidade, 'Gestora');
        self::assertSame('Unidade', $assembleia->getRotuloUnidade());
        self::assertSame('Bloco', $assembleia->getRotuloBloco());

        $criada = null;
        $repo = $this->createMock(AssembleiaRepository::class);
        $repo->method('salvar')->willReturnCallback(static function (Assembleia $a) use (&$criada): void {
            $criada = $a;
        });
        (new CriarAssembleiaUseCase($repo, $this->cnpjs(), $this->pautasDaEtapa1()))->executar($tenant, new AssembleiaInput('Eleição', 'unidade', rotuloUnidade: '  Matrícula ', rotuloBloco: 'Seção'), 'Gestora');
        self::assertSame('Matrícula', $criada->getRotuloUnidade());
        self::assertSame('Seção', $criada->getRotuloBloco());

        $repo = $this->createMock(AssembleiaRepository::class);
        $repo->method('buscarDoEscritorio')->willReturn($assembleia);
        $editar = new EditarAssembleiaUseCase($repo, new SerializacaoDaConfiguracao(new LockFactory(new InMemoryStore())), $this->cnpjs(), $this->pautasDaEtapa1(), $this->fotosDasCandidaturas());
        $editar->executar($tenant, 1, new AssembleiaInput('Eleição', 'unidade', rotuloUnidade: 'Matrícula'));
        self::assertSame('Matrícula', $assembleia->getRotuloUnidade());
        self::assertSame('Bloco', $assembleia->getRotuloBloco());
        $editar->executar($tenant, 1, new AssembleiaInput('Eleição', 'unidade'));
        self::assertSame('Unidade', $assembleia->getRotuloUnidade());
    }

    #[TestDox('Rótulo com mais de 40 caracteres é recusado e rótulo não muda depois de publicada')]
    public function testRotulosLimiteESoEmRascunho(): void
    {
        $assembleia = new Assembleia(new Tenant(), 'Eleição', PesoDoVoto::Unidade, 'Gestora');
        try {
            $assembleia->definirRotulos(str_repeat('a', 41), null);
            self::fail('o rótulo tem no máximo 40 caracteres');
        } catch (OperacaoInvalidaNaAssembleiaException) {
        }

        (new \ReflectionProperty(Assembleia::class, 'estado'))->setValue($assembleia, \App\Voto\Enum\EstadoDaAssembleia::Publicada);
        $this->expectException(OperacaoInvalidaNaAssembleiaException::class);
        $assembleia->definirRotulos('Matrícula', null);
    }
}
