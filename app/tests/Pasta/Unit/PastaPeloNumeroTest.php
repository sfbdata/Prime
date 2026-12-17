<?php

declare(strict_types=1);

namespace App\Tests\Pasta\Unit;

use App\Entity\Tenant\Tenant;
use App\Pasta\Entity\Pasta;
use App\Pasta\Repository\PastaRepository;
use App\Pasta\Service\PastaPeloNumero;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PastaPeloNumero::class)]
final class PastaPeloNumeroTest extends TestCase
{
    private function pasta(int $id): Pasta
    {
        $pasta = new Pasta();
        $pasta->setNup('1465');
        (new \ReflectionProperty(Pasta::class, 'id'))->setValue($pasta, $id);

        return $pasta;
    }

    /** @param list<Pasta> $vivas @param list<Pasta> $lixeira */
    private function servico(array $vivas, array $lixeira = []): PastaPeloNumero
    {
        $repo = $this->createStub(PastaRepository::class);
        $repo->method('porNupDoEscritorio')->willReturnCallback(
            static fn (string $nup, Tenant $t, bool $naLixeira): array => $naLixeira ? $lixeira : $vivas,
        );

        return new PastaPeloNumero($repo);
    }

    public function testUmaPastaViva(): void
    {
        $a = $this->pasta(10);

        self::assertSame($a, $this->servico([$a])->resolver('1465', new Tenant()));
    }

    public function testMaisDeUmaVivaNaoEscolheCalado(): void
    {
        self::assertNull($this->servico([$this->pasta(10), $this->pasta(11)])->resolver('1465', new Tenant()));
    }

    public function testVivaGanhaDaLixeira(): void
    {
        $viva = $this->pasta(10);

        self::assertSame($viva, $this->servico([$viva], [$this->pasta(9)])->resolver('1465', new Tenant()));
    }

    public function testSoUmaNaLixeiraAbreALapide(): void
    {
        $lapide = $this->pasta(9);

        self::assertSame($lapide, $this->servico([], [$lapide])->resolver('1465', new Tenant()));
        self::assertNull($this->servico([], [$lapide, $this->pasta(8)])->resolver('1465', new Tenant()));
    }

    public function testVazioEInexistente(): void
    {
        self::assertNull($this->servico([])->resolver('   ', new Tenant()));
        self::assertNull($this->servico([])->resolver('9999', new Tenant()));
    }

    public function testEnderecoSoQuandoOcNumeroApontaParaAPropriaPasta(): void
    {
        $a = $this->pasta(10);

        self::assertSame('1465', $this->servico([$a])->enderecoPeloNumero($a, new Tenant()));
        self::assertNull($this->servico([$a, $this->pasta(11)])->enderecoPeloNumero($a, new Tenant()));
        self::assertNull($this->servico([$this->pasta(11)])->enderecoPeloNumero($a, new Tenant()));
    }

    public function testNumeroQueARotaNaoAceitaNaoViraEndereco(): void
    {
        foreach (['12/2020', '', '   ', '.', '..'] as $nup) {
            $pasta = $this->pasta(10);
            $pasta->setNup($nup);

            self::assertNull($this->servico([$pasta])->enderecoPeloNumero($pasta, new Tenant()), "[$nup]");
        }
    }
}
