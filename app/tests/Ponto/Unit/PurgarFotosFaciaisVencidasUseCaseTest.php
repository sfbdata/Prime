<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\Armazenamento\ChavesDePonto;
use App\Ponto\Entity\ConfiguracaoDoPonto;
use App\Ponto\Repository\ConfiguracaoDoPontoRepository;
use App\Ponto\UseCase\PurgarFotosFaciaisVencidasUseCase;
use App\Shared\Armazenamento\CategoriaComIsolamentoFisico;
use App\Shared\Armazenamento\CategoriaDeArquivo;
use App\Shared\Armazenamento\ChaveDeArquivo;
use App\Shared\Armazenamento\EscopoDeArquivo;
use App\Shared\Armazenamento\RemocaoAposTransacao;
use App\Tests\Shared\Doubles\ArmazenamentoEmMemoria;
use App\Tests\Shared\Doubles\LoggerEmMemoria;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * A purga das fotos faciais vencidas (M19.1, PR 4, item 6): escritório por escritório, com os meses de cada um, pelo mês do
 * nome do arquivo. Em 02/12/2026, com 12 meses, saem as de novembro de 2025 para trás; com 24, as de novembro de 2024.
 */
#[CoversClass(PurgarFotosFaciaisVencidasUseCase::class)]
#[CoversClass(ChavesDePonto::class)]
#[Group('ponto')]
final class PurgarFotosFaciaisVencidasUseCaseTest extends TestCase
{
    private ArmazenamentoEmMemoria $armazenamento;
    private LoggerEmMemoria $logger;
    private \DateTimeImmutable $agora;

    protected function setUp(): void
    {
        $this->armazenamento = new ArmazenamentoEmMemoria();
        $this->logger = new LoggerEmMemoria();
        $this->agora = new \DateTimeImmutable('2026-12-02 03:00:00');
    }

    #[TestDox('Apaga só os meses vencidos do escritório; o mês do limite, o corrente e o nome fora do padrão ficam')]
    public function testApagaSoOsMesesVencidos(): void
    {
        $this->semear(5, ['2024-01-r4.cifrado', '2025-11-r1.cifrado', '2025-12-r2.cifrado', '2026-12-r3.cifrado', 'outro-nome.bin']);

        self::assertSame(2, $this->purga($this->configuracao(5, 12))->executar($this->agora));

        self::assertSame(['2025-12-r2.cifrado', '2026-12-r3.cifrado', 'outro-nome.bin'], $this->restantes(5));
    }

    #[TestDox('Só do próprio escritório: o outro, com mais meses ou sem configuração, fica intacto')]
    public function testOutroEscritorioFicaIntacto(): void
    {
        $this->semear(5, ['2025-06-r1.cifrado', '2026-11-r2.cifrado']);
        $this->semear(6, ['2024-11-r10.cifrado', '2025-06-r11.cifrado']);
        $this->semear(9, ['2020-01-r20.cifrado']);   // escritório sem configuração: nunca ligou a foto, a purga não passa nele

        self::assertSame(2, $this->purga($this->configuracao(5, 12), $this->configuracao(6, 24))->executar($this->agora));

        self::assertSame(['2026-11-r2.cifrado'], $this->restantes(5));
        self::assertSame(['2025-06-r11.cifrado'], $this->restantes(6), 'com 24 meses, junho de 2025 ainda não venceu');
        self::assertSame(['2020-01-r20.cifrado'], $this->restantes(9));
    }

    #[TestDox('Vale com a opção desligada depois: a foto que ficou sai no prazo escolhido')]
    public function testValeComAOpcaoDesligada(): void
    {
        $this->semear(5, ['2025-05-r1.cifrado', '2026-10-r2.cifrado']);

        self::assertSame(1, $this->purga($this->configuracao(5, 6, guardaFoto: false))->executar($this->agora));

        self::assertSame(['2026-10-r2.cifrado'], $this->restantes(5));
    }

    #[TestDox('Ensaio (--dry-run): conta as vencidas e não apaga nada')]
    public function testEnsaioNaoApaga(): void
    {
        $this->semear(5, ['2024-01-r4.cifrado', '2025-11-r1.cifrado', '2026-12-r3.cifrado']);

        self::assertSame(2, $this->purga($this->configuracao(5, 12))->executar($this->agora, ensaio: true));

        self::assertSame(['2024-01-r4.cifrado', '2025-11-r1.cifrado', '2026-12-r3.cifrado'], $this->restantes(5));
    }

    /** @param list<string> $nomes */
    private function semear(int $escritorioId, array $nomes): void
    {
        foreach ($nomes as $nome) {
            $this->armazenamento->semear(new ChaveDeArquivo(EscopoDeArquivo::deTenant($escritorioId), CategoriaDeArquivo::PONTO_FOTO_FACIAL, $nome), 'cifrado');
        }
    }

    /** @return list<string> */
    private function restantes(int $escritorioId): array
    {
        $nomes = [];
        foreach ($this->armazenamento->listar(EscopoDeArquivo::deTenant($escritorioId), CategoriaComIsolamentoFisico::PONTO_FOTO_FACIAL) as $chave) {
            $nomes[] = $chave->nome;
        }
        sort($nomes);

        return $nomes;
    }

    private function configuracao(int $escritorioId, int $meses, bool $guardaFoto = true): ConfiguracaoDoPonto
    {
        $escritorio = new Tenant();
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($escritorio, $escritorioId);
        $configuracao = new ConfiguracaoDoPonto($escritorio);
        $configuracao->definirOpcoesDaFacial(false, $guardaFoto, $meses, new User(), new \DateTimeImmutable());

        return $configuracao;
    }

    private function purga(ConfiguracaoDoPonto ...$configuracoes): PurgarFotosFaciaisVencidasUseCase
    {
        $repositorio = $this->createStub(ConfiguracaoDoPontoRepository::class);
        $repositorio->method('todasParaAPurgaDasFotosFaciais')->willReturn(array_values($configuracoes));

        return new PurgarFotosFaciaisVencidasUseCase($repositorio, $this->armazenamento, new RemocaoAposTransacao($this->armazenamento, $this->logger), $this->logger);
    }
}
