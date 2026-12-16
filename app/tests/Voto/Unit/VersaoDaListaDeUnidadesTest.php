<?php

declare(strict_types=1);

namespace App\Tests\Voto\Unit;

use App\Entity\Tenant\Tenant;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\OpcaoDaPauta;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\PesoDoVoto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** A versão da lista nas entidades (spec voto-incluir-participante-1612, seção 3), sem banco. */
#[CoversClass(Assembleia::class)]
#[CoversClass(PautaDaAssembleia::class)]
final class VersaoDaListaDeUnidadesTest extends TestCase
{
    private Assembleia $assembleia;
    private PautaDaAssembleia $encerrada;
    private PautaDaAssembleia $aberta;
    private UnidadeDaAssembleia $daAbertura;

    protected function setUp(): void
    {
        $this->assembleia = new Assembleia(new Tenant(), 'AGO', PesoDoVoto::Unidade, 'Gestora');
        $this->encerrada = $this->pauta(1);
        $this->aberta = $this->pauta(2);
        $this->daAbertura = $this->unidade('101');
        $this->assembleia->publicar();
        self::assertFalse($this->assembleia->aceitaInclusao(), 'antes da abertura vale a lista');
        $this->encerrada->abrir('Mesa', 1, null);
        $this->aberta->abrir('Mesa', 1, null);
        $this->encerrada->encerrar('Mesa', PautaDaAssembleia::MOTIVO_DA_MESA);
    }

    #[TestDox('A inclusão prende a encerrada à versão atual; a aberta aceita a unidade nova; o hash da abertura não muda')]
    public function testRegistrarInclusao(): void
    {
        $hash = $this->assembleia->getHashDaLista();
        $nova = $this->incluir('201', 1);

        self::assertTrue($nova->incluidaDepoisDaAbertura());
        self::assertSame(2, $nova->getVersaoDaLista());
        self::assertFalse($this->encerrada->aceitaUnidade($nova));
        self::assertTrue($this->encerrada->aceitaUnidade($this->daAbertura));
        self::assertTrue($this->aberta->aceitaUnidade($nova));
        self::assertSame($hash, $this->assembleia->getHashDaLista());
        self::assertNotSame($hash, $nova->getInclusaoHash());
    }

    #[TestDox('A segunda inclusão não solta a pauta já presa; a encerrada no meio fica com a versão dela')]
    public function testSegundaInclusao(): void
    {
        $primeira = $this->incluir('201', 1);
        $this->aberta->encerrar('Mesa', PautaDaAssembleia::MOTIVO_DA_MESA);
        $segunda = $this->incluir('202', 2);

        self::assertSame([1, 2], [$this->encerrada->getVersaoDaLista(), $this->aberta->getVersaoDaLista()]);
        self::assertTrue($this->aberta->aceitaUnidade($primeira));
        self::assertFalse($this->aberta->aceitaUnidade($segunda));
        self::assertSame([$primeira, $segunda], $this->assembleia->inclusoesDepoisDaAbertura());
        self::assertFalse($this->assembleia->aceitaInclusao(), 'tudo encerrado: acabou');
    }

    #[TestDox('Suspensa conta como não encerrada: a assembleia aceita inclusão e a pauta aceita a unidade')]
    public function testSuspensa(): void
    {
        $this->aberta->suspender('Pausa para esclarecimento', 'Mesa');

        self::assertTrue($this->assembleia->aceitaInclusao());
        self::assertTrue($this->aberta->aceitaUnidade($this->incluir('201', 1)));
    }

    private function incluir(string $identificacao, int $versaoAtual): UnidadeDaAssembleia
    {
        $unidade = $this->unidade($identificacao);
        $this->assembleia->registrarInclusao($unidade, $versaoAtual, 'Faltou na planilha', 'Gestora', new \DateTimeImmutable());

        return $unidade;
    }

    private function unidade(string $identificacao): UnidadeDaAssembleia
    {
        return new UnidadeDaAssembleia($this->assembleia, $identificacao, 'semente-' . $identificacao, 'hash-' . $identificacao, 'A');
    }

    private function pauta(int $ordem): PautaDaAssembleia
    {
        $pauta = new PautaDaAssembleia($this->assembleia, $ordem, 'Pauta ' . $ordem);
        new OpcaoDaPauta($pauta, 1, 'Sim');
        new OpcaoDaPauta($pauta, 2, 'Não');

        return $pauta;
    }
}
