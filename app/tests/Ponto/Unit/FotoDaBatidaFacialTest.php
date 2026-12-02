<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\AssinaturaEletronica\Exception\SelfieIlegivel;
use App\AssinaturaEletronica\Service\CofreDaSelfie;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\Armazenamento\ChavesDePonto;
use App\Ponto\DTO\FacialDaBatida;
use App\Ponto\Entity\ConfiguracaoDoPonto;
use App\Ponto\Entity\RegistroPonto;
use App\Ponto\Repository\ConfiguracaoDoPontoRepository;
use App\Ponto\Service\FotoDaBatidaFacial;
use App\Shared\Armazenamento\CategoriaDeArquivo;
use App\Shared\Armazenamento\Exception\FalhaDeArmazenamento;
use App\Tests\Shared\Doubles\ArmazenamentoEmMemoria;
use App\Tests\Shared\Doubles\LoggerEmMemoria;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * A foto da batida facial (M19.1, PR 4, item 6): só com a opção do escritório ligada e o cofre configurado, cifrada com o
 * contexto do escritório e da batida, no nome `AAAA-MM-r<batida>.cifrado`. A falha nunca sobe: a batida já entrou.
 */
#[CoversClass(FotoDaBatidaFacial::class)]
#[CoversClass(ChavesDePonto::class)]
#[Group('ponto')]
final class FotoDaBatidaFacialTest extends TestCase
{
    private const JPEG = "\xFF\xD8\xFF" . 'quadro-de-teste';

    private Tenant $escritorio;
    private RegistroPonto $batida;
    private ArmazenamentoEmMemoria $armazenamento;
    private LoggerEmMemoria $logger;

    protected function setUp(): void
    {
        $this->escritorio = new Tenant();
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($this->escritorio, 7);
        $this->batida = (new RegistroPonto())->setTenant($this->escritorio)->setDataHora(new \DateTimeImmutable('2026-12-02 08:00:00'));
        (new \ReflectionProperty(RegistroPonto::class, 'id'))->setValue($this->batida, 42);
        $this->armazenamento = new ArmazenamentoEmMemoria();
        $this->logger = new LoggerEmMemoria();
    }

    #[TestDox('Opção ligada: grava o primeiro quadro cifrado em AAAA-MM-r<batida>.cifrado, e só o contexto da batida decifra')]
    public function testGravaCifradaComAOpcao(): void
    {
        $cofre = self::cofre();

        self::assertTrue($this->foto(guardaFoto: true, cofre: $cofre)->guardar(FacialDaBatida::conferida(self::JPEG), $this->batida));

        $chave = $this->armazenamento->ultimaGravada();
        self::assertSame(CategoriaDeArquivo::PONTO_FOTO_FACIAL, $chave->categoria);
        self::assertSame('2026-12-r42.cifrado', $chave->nome);
        self::assertSame(7, $chave->escopo->tenantIdObrigatorio());
        $gravado = $this->armazenamento->ler($chave);
        self::assertStringNotContainsString('quadro-de-teste', $gravado, 'a foto não sai em claro');
        self::assertStringStartsNotWith("\xFF\xD8\xFF", $gravado);
        self::assertSame(self::JPEG, $cofre->decifrarComContexto($gravado, FotoDaBatidaFacial::contexto(7, 42)));
        $this->expectException(SelfieIlegivel::class);
        $cofre->decifrarComContexto($gravado, FotoDaBatidaFacial::contexto(8, 42));
    }

    #[TestDox('Opção desligada (ou escritório que nunca salvou): nada é gravado')]
    public function testSemAOpcaoNadaEGravado(): void
    {
        self::assertFalse($this->foto(guardaFoto: false)->guardar(FacialDaBatida::conferida(self::JPEG), $this->batida));
        self::assertFalse($this->foto(guardaFoto: null)->guardar(FacialDaBatida::conferida(self::JPEG), $this->batida));

        self::assertSame([], $this->armazenamento->chavesGravadas);
    }

    #[TestDox('Cofre sem chave, batida sem facial ou sem o quadro: nada é gravado')]
    public function testSemCofreOuSemFacialNadaEGravado(): void
    {
        self::assertFalse($this->foto(guardaFoto: true, cofre: new CofreDaSelfie(''))->guardar(FacialDaBatida::conferida(self::JPEG), $this->batida));
        self::assertFalse($this->foto(guardaFoto: true)->guardar(FacialDaBatida::nenhuma(), $this->batida));
        self::assertFalse($this->foto(guardaFoto: true)->guardar(FacialDaBatida::conferida(), $this->batida));

        self::assertSame([], $this->armazenamento->chavesGravadas);
    }

    #[TestDox('Disco falhando: não lança (a batida já entrou), devolve false e deixa o erro no log sem a foto')]
    public function testFalhaVaiSoAoLog(): void
    {
        $this->armazenamento->falhaAoGravar = new FalhaDeArmazenamento('disco cheio');

        self::assertFalse($this->foto(guardaFoto: true)->guardar(FacialDaBatida::conferida(self::JPEG), $this->batida));

        $erros = $this->logger->doNivel('error');
        self::assertCount(1, $erros);
        self::assertSame(['escritorio' => 7, 'registro' => 42, 'erro' => FalhaDeArmazenamento::class], $erros[0]['contexto']);
    }

    private static function cofre(): CofreDaSelfie
    {
        return new CofreDaSelfie(str_repeat('ab', 32));
    }

    /** @param bool|null $guardaFoto null = o escritório nunca salvou a configuração */
    private function foto(?bool $guardaFoto, ?CofreDaSelfie $cofre = null): FotoDaBatidaFacial
    {
        $configuracao = null;
        if ($guardaFoto !== null) {
            $configuracao = new ConfiguracaoDoPonto($this->escritorio);
            $configuracao->definirOpcoesDaFacial(false, $guardaFoto, 12, new User(), new \DateTimeImmutable());
        }
        $repositorio = $this->createStub(ConfiguracaoDoPontoRepository::class);
        $repositorio->method('doTenant')->willReturn($configuracao);

        return new FotoDaBatidaFacial($repositorio, $cofre ?? self::cofre(), $this->armazenamento, $this->logger);
    }
}
