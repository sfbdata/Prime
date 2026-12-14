<?php

declare(strict_types=1);

namespace App\Tests\Backup\Unit;

use App\Backup\Armazenamento\ChavesDeBackup;
use App\Backup\Entity\PedidoDeBackup;
use App\Backup\Service\GuardaDoZip;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Armazenamento\ChaveDeArquivo;
use App\Shared\Armazenamento\FonteDeConteudo;
use App\Shared\Armazenamento\RemocaoAposTransacao;
use App\Shared\DepositoDeBackup\DepositoDeBackup;
use App\Tests\Shared\Doubles\ArmazenamentoEmMemoria;
use App\Tests\Shared\Doubles\DepositoNoR2Simulado;
use App\Tests\Shared\Doubles\S3Simulado;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Onde o ZIP do backup mora: depósito do R2 quando dá, disco quando não dá, e apagado dos dois. */
#[CoversClass(GuardaDoZip::class)]
final class GuardaDoZipTest extends TestCase
{
    private const CONTEUDO = 'PK-conteudo-do-zip';

    private S3Simulado $s3;
    private ArmazenamentoEmMemoria $disco;
    private PedidoDeBackup $pedido;
    private string $temporario;

    protected function setUp(): void
    {
        $this->s3    = new S3Simulado();
        $this->disco = new ArmazenamentoEmMemoria();
        $tenant      = new Tenant();
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($tenant, 7);
        $this->pedido     = new PedidoDeBackup($tenant, new User(), new \DateTimeImmutable('2026-12-14 10:00:00'));
        $this->temporario = (string) tempnam(sys_get_temp_dir(), 'guarda');
        file_put_contents($this->temporario, self::CONTEUDO);
    }

    protected function tearDown(): void
    {
        @unlink($this->temporario);
    }

    private function guarda(?DepositoDeBackup $deposito = null): GuardaDoZip
    {
        return new GuardaDoZip($this->disco, new RemocaoAposTransacao($this->disco, new NullLogger()), $deposito ?? DepositoNoR2Simulado::com($this->s3), new NullLogger());
    }

    private function zip(string $nome): ChaveDeArquivo
    {
        return ChavesDeBackup::zipPorNome($this->pedido, $nome);
    }

    private function noDisco(): ChaveDeArquivo
    {
        return $this->disco->gravar(ChavesDeBackup::novoZip($this->pedido), FonteDeConteudo::deTexto(self::CONTEUDO))->chave;
    }

    #[TestDox('com depósito: o ZIP vai para core/backups/ do escritório do pedido, e nada fica no disco')]
    public function testGuardaNoDeposito(): void
    {
        $guardado = $this->guarda()->guardar($this->pedido, $this->temporario, hash('sha256', self::CONTEUDO));

        self::assertSame(['core/backups/t/7/' . $guardado['nome']], $this->s3->chavesGravadas());
        self::assertSame(self::CONTEUDO, $this->s3->conteudoDe('core/backups/t/7/' . $guardado['nome']));
        self::assertSame(\strlen(self::CONTEUDO), $guardado['tamanhoBytes']);
        self::assertFalse($this->disco->existe($this->zip($guardado['nome'])));
        self::assertSame(\strlen(self::CONTEUDO), $this->guarda()->tamanhoNoDeposito($this->zip($guardado['nome'])));
    }

    /** @return iterable<string, array{string}> */
    public static function passosDoEnvio(): iterable
    {
        yield 'ao iniciar' => ['iniciar'];
        yield 'numa parte' => ['parte'];
        yield 'ao conferir' => ['HEAD'];
    }

    #[DataProvider('passosDoEnvio')]
    #[TestDox('falha no envio nunca perde o ZIP: ele fica no disco e nada sobra no depósito ($_dataName)')]
    public function testFalhaNoEnvioFicaNoDisco(string $operacao): void
    {
        $this->s3->falharNaOperacao($operacao, new MockResponse('', ['http_code' => 403]));

        $guardado = $this->guarda()->guardar($this->pedido, $this->temporario, hash('sha256', self::CONTEUDO));

        self::assertSame(self::CONTEUDO, $this->disco->ler($this->zip($guardado['nome'])));
        self::assertSame([], $this->s3->chavesGravadas());
        self::assertSame(0, $this->s3->enviosAbertos());
    }

    #[TestDox('falha que não é do R2 (aqui, um SHA-256 recusado) também não perde o ZIP')]
    public function testFalhaInesperadaFicaNoDisco(): void
    {
        $guardado = $this->guarda()->guardar($this->pedido, $this->temporario, 'sha-invalido');

        self::assertSame(self::CONTEUDO, $this->disco->ler($this->zip($guardado['nome'])));
        self::assertSame([], $this->s3->requisicoes());
    }

    #[TestDox('sem as variáveis do R2 o ZIP fica no disco, como sempre, sem nenhuma requisição')]
    public function testSemDeposito(): void
    {
        $guarda   = $this->guarda(DepositoNoR2Simulado::desligado());
        $guardado = $guarda->guardar($this->pedido, $this->temporario, hash('sha256', self::CONTEUDO));

        self::assertTrue($guarda->estaNoDisco($this->zip($guardado['nome'])));
        self::assertNull($guarda->tamanhoNoDeposito($this->zip($guardado['nome'])));
        self::assertSame([], $this->s3->requisicoes());
    }

    #[TestDox('apaga do disco e do depósito, só os pedidos, e conta cada um uma vez')]
    public function testApagaDosDois(): void
    {
        $doDisco    = $this->noDisco();
        $doDeposito = $this->zip(str_repeat('a', 32) . '.zip');
        $this->s3->semear('core/backups/t/7/' . $doDeposito->nome, self::CONTEUDO);
        $this->s3->semear('core/backups/t/8/' . $doDeposito->nome, 'vizinho');
        $sumido = $this->zip(str_repeat('b', 32) . '.zip');

        $resultado = $this->guarda()->apagar([$doDisco, $doDeposito, $sumido], 'teste');

        self::assertSame(2, $resultado->removidos);
        self::assertTrue($resultado->completa());
        self::assertFalse($this->disco->existe($doDisco));
        self::assertSame(['core/backups/t/8/' . $doDeposito->nome], $this->s3->chavesGravadas());
    }

    #[TestDox('depósito que não deixa apagar: não lança, aparece no resultado e os demais seguem')]
    public function testFalhaAoApagar(): void
    {
        $um   = $this->zip(str_repeat('a', 32) . '.zip');
        $dois = $this->zip(str_repeat('b', 32) . '.zip');
        $this->s3->semear('core/backups/t/7/' . $um->nome, '1');
        $this->s3->semear('core/backups/t/7/' . $dois->nome, '2');
        $this->s3->falharNaOperacao('DELETE', new MockResponse('', ['http_code' => 403]));

        $resultado = $this->guarda()->apagar([$um, $dois], 'teste');

        self::assertSame(1, $resultado->removidos);
        self::assertSame([$um->comoTexto()], $resultado->naoRemovidas);
        self::assertSame(['core/backups/t/7/' . $um->nome], $this->s3->chavesGravadas());
    }

    #[TestDox('sem as variáveis, o ZIP que não está no disco não conta como apagado: ele pode estar no depósito')]
    public function testApagarSemDepositoNaoMente(): void
    {
        $zip    = $this->zip(str_repeat('a', 32) . '.zip');
        $guarda = $this->guarda(DepositoNoR2Simulado::desligado());

        self::assertSame([$zip->comoTexto()], $guarda->apagar([$zip], 'teste')->naoRemovidas);
        self::assertTrue($guarda->apagar([$this->noDisco()], 'teste')->completa());
    }
}
