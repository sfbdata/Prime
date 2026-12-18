<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Tests\Whatsapp\Support\MontagemDaConexao;
use App\Whatsapp\DTO\DefinirAutomaticasDoWhatsappInput;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Exception\PedidoDaConexaoInvalido;
use App\Whatsapp\Exception\SoOPrimarioConfiguraOWhatsapp;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;
use App\Whatsapp\UseCase\DefinirAutomaticasDoWhatsappUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(DefinirAutomaticasDoWhatsappUseCase::class)]
#[CoversClass(DefinirAutomaticasDoWhatsappInput::class)]
final class DefinirAutomaticasDoWhatsappUseCaseTest extends TestCase
{
    use MontagemDaConexao;

    #[TestDox('grava as duas mensagens (o texto sem espaço nas pontas); mensagem desligada pode ficar sem texto')]
    public function testDefine(): void
    {
        $configuracao = new ConfiguracaoDoWhatsapp(self::escritorio());
        $repositorio = $this->createMock(ConfiguracaoDoWhatsappRepository::class);
        $repositorio->method('doEscritorio')->willReturn($configuracao);
        $repositorio->expects(self::once())->method('salvar')->with($configuracao, true);

        $saida = (new DefinirAutomaticasDoWhatsappUseCase($this->guarda(true), $repositorio))->executar(
            DefinirAutomaticasDoWhatsappInput::doCorpo(self::pessoa(), self::escritorio(), [
                'boasVindasLigada' => true, 'boasVindasTexto' => '  Olá, {primeiro_nome}!  ', 'ausenciaLigada' => false, 'ausenciaTexto' => '',
            ]),
        );

        self::assertTrue($saida->boasVindasLigada);
        self::assertSame('Olá, {primeiro_nome}!', $configuracao->getBoasVindasTexto());
        self::assertFalse($configuracao->isAusenciaLigada());
        self::assertSame('', $saida->ausenciaTexto);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidos(): iterable
    {
        $ok = ['boasVindasLigada' => true, 'boasVindasTexto' => 'Olá', 'ausenciaLigada' => true, 'ausenciaTexto' => 'Fora do horário'];
        yield 'texto com 1001 caracteres' => [['boasVindasTexto' => str_repeat('a', 1001)] + $ok, 'whatsapp.conexao.recusa.texto_longo'];
        yield 'ligada sem texto' => [['ausenciaTexto' => '   '] + $ok, 'whatsapp.conexao.recusa.texto_vazio'];
        yield 'ligada que não é booleano' => [['boasVindasLigada' => 'sim'] + $ok, 'whatsapp.conexao.recusa.automaticas_invalidas'];
        yield 'texto ausente' => [array_diff_key($ok, ['ausenciaTexto' => 1]), 'whatsapp.conexao.recusa.automaticas_invalidas'];
    }

    /** @param array<string, mixed> $corpo */
    #[DataProvider('invalidos')]
    #[TestDox('$_dataName: 422 e nada é gravado')]
    public function testInvalido(array $corpo, string $chave): void
    {
        $repositorio = $this->createMock(ConfiguracaoDoWhatsappRepository::class);
        $repositorio->method('doEscritorio')->willReturn(new ConfiguracaoDoWhatsapp(self::escritorio()));
        $repositorio->expects(self::never())->method('salvar');

        $this->expectException(PedidoDaConexaoInvalido::class);
        $this->expectExceptionMessage($chave);
        (new DefinirAutomaticasDoWhatsappUseCase($this->guarda(true), $repositorio))
            ->executar(DefinirAutomaticasDoWhatsappInput::doCorpo(self::pessoa(), self::escritorio(), $corpo));
    }

    #[TestDox('mil caracteres cabem')]
    public function testMilCaracteres(): void
    {
        $repositorio = $this->createMock(ConfiguracaoDoWhatsappRepository::class);
        $repositorio->method('doEscritorio')->willReturn(new ConfiguracaoDoWhatsapp(self::escritorio()));

        $saida = (new DefinirAutomaticasDoWhatsappUseCase($this->guarda(true), $repositorio))->executar(
            new DefinirAutomaticasDoWhatsappInput(self::pessoa(), self::escritorio(), true, str_repeat('ç', 1000), true, 'ok'),
        );

        self::assertSame(1000, mb_strlen($saida->boasVindasTexto));
    }

    #[TestDox('colaborador: 403')]
    public function testColaborador(): void
    {
        $repositorio = $this->createMock(ConfiguracaoDoWhatsappRepository::class);
        $repositorio->expects(self::never())->method('salvar');

        $this->expectException(SoOPrimarioConfiguraOWhatsapp::class);
        (new DefinirAutomaticasDoWhatsappUseCase($this->guarda(false), $repositorio))
            ->executar(new DefinirAutomaticasDoWhatsappInput(self::pessoa(), self::escritorio(), true, 'a', true, 'b'));
    }
}
