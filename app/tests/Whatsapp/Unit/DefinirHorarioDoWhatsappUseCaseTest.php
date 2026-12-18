<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Tests\Whatsapp\Support\MontagemDaConexao;
use App\Whatsapp\DTO\DefinirHorarioDoWhatsappInput;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Enum\DiasDeAtendimento;
use App\Whatsapp\Exception\PedidoDaConexaoInvalido;
use App\Whatsapp\Exception\SoOPrimarioConfiguraOWhatsapp;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;
use App\Whatsapp\UseCase\DefinirHorarioDoWhatsappUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(DefinirHorarioDoWhatsappUseCase::class)]
final class DefinirHorarioDoWhatsappUseCaseTest extends TestCase
{
    use MontagemDaConexao;

    #[TestDox('grava os dias e as horas e devolve o horário novo')]
    public function testDefine(): void
    {
        $tenant = self::escritorio();
        $configuracao = new ConfiguracaoDoWhatsapp($tenant);
        $repositorio = $this->createMock(ConfiguracaoDoWhatsappRepository::class);
        $repositorio->method('doEscritorio')->willReturn($configuracao);
        $repositorio->expects(self::once())->method('salvar')->with($configuracao, true);
        $quem = self::pessoa();

        $saida = (new DefinirHorarioDoWhatsappUseCase($this->guarda(true), $repositorio))
            ->executar(new DefinirHorarioDoWhatsappInput($quem, $tenant, 'seg_sab', '08:30', '17:45'));

        self::assertSame(DiasDeAtendimento::SegundaASabado, $configuracao->getDias());
        self::assertSame(['seg_sab', '08:30', '17:45'], [$saida->dias, $saida->inicio, $saida->fim]);
        self::assertSame($quem, $configuracao->getAtualizadaPor());
    }

    #[TestDox('sem linha de configuração: ela nasce aqui')]
    public function testSemLinha(): void
    {
        $repositorio = $this->createMock(ConfiguracaoDoWhatsappRepository::class);
        $repositorio->method('doEscritorio')->willReturn(null);
        $repositorio->expects(self::once())->method('salvar')->with(self::isInstanceOf(ConfiguracaoDoWhatsapp::class), true);

        $saida = (new DefinirHorarioDoWhatsappUseCase($this->guarda(true), $repositorio))
            ->executar(new DefinirHorarioDoWhatsappInput(self::pessoa(), self::escritorio(), 'todos', '07:00', '22:00'));

        self::assertSame('todos', $saida->dias);
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function invalidos(): iterable
    {
        yield 'fim igual ao início' => ['seg_sex', '09:00', '09:00', 'whatsapp.conexao.recusa.horario_fim_antes'];
        yield 'fim antes do início' => ['seg_sex', '18:00', '09:00', 'whatsapp.conexao.recusa.horario_fim_antes'];
        yield 'dias desconhecidos' => ['domingo', '09:00', '18:00', 'whatsapp.conexao.recusa.dias_invalidos'];
        yield 'hora fora do formato' => ['seg_sex', '9h', '18:00', 'whatsapp.conexao.recusa.horario_invalido'];
        yield 'hora 24' => ['seg_sex', '09:00', '24:00', 'whatsapp.conexao.recusa.horario_invalido'];
    }

    #[DataProvider('invalidos')]
    #[TestDox('$_dataName: 422 e nada é gravado')]
    public function testInvalido(string $dias, string $inicio, string $fim, string $chave): void
    {
        $repositorio = $this->createMock(ConfiguracaoDoWhatsappRepository::class);
        $repositorio->method('doEscritorio')->willReturn(new ConfiguracaoDoWhatsapp(self::escritorio()));
        $repositorio->expects(self::never())->method('salvar');

        $this->expectException(PedidoDaConexaoInvalido::class);
        $this->expectExceptionMessage($chave);
        (new DefinirHorarioDoWhatsappUseCase($this->guarda(true), $repositorio))
            ->executar(new DefinirHorarioDoWhatsappInput(self::pessoa(), self::escritorio(), $dias, $inicio, $fim));
    }

    #[TestDox('colaborador: 403')]
    public function testColaborador(): void
    {
        $repositorio = $this->createMock(ConfiguracaoDoWhatsappRepository::class);
        $repositorio->expects(self::never())->method('salvar');

        $this->expectException(SoOPrimarioConfiguraOWhatsapp::class);
        (new DefinirHorarioDoWhatsappUseCase($this->guarda(false), $repositorio))
            ->executar(new DefinirHorarioDoWhatsappInput(self::pessoa(), self::escritorio(), 'seg_sex', '09:00', '18:00'));
    }
}
