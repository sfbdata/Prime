<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Tests\Whatsapp\Falso\ClienteDaMetaFalso;
use App\Tests\Whatsapp\Support\MontagemDaConexao;
use App\Whatsapp\DTO\EnviarFotoDoPerfilInput;
use App\Whatsapp\Exception\ConexaoNaoPermiteAAcao;
use App\Whatsapp\Exception\MetaNaoConcluiuOPedido;
use App\Whatsapp\Exception\PedidoDaConexaoInvalido;
use App\Whatsapp\Exception\SoOPrimarioConfiguraOWhatsapp;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Meta\PerfilComercial;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\UseCase\EnviarFotoDoPerfilUseCase;
use App\Whatsapp\UseCase\LerPerfilDoWhatsappUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** A foto do perfil mora só na Meta (decisão A20): enviar não grava nada; ler devolve a URL na hora, ou nula. */
#[CoversClass(EnviarFotoDoPerfilUseCase::class)]
#[CoversClass(LerPerfilDoWhatsappUseCase::class)]
final class FotoDoPerfilUseCaseTest extends TestCase
{
    use MontagemDaConexao;

    private ClienteDaMetaFalso $meta;
    private ConexaoWhatsappRepository&MockObject $conexoes;

    protected function setUp(): void
    {
        $this->meta = new ClienteDaMetaFalso();
        $this->conexoes = $this->createMock(ConexaoWhatsappRepository::class);
        $this->conexoes->expects(self::never())->method('salvar');
    }

    #[TestDox('envia a imagem à Meta pelo temporário, que some depois; nada é salvo')]
    public function testEnvia(): void
    {
        $this->conexoes->method('doEscritorio')->willReturn(self::conexaoConectada(self::escritorio()));

        $this->enviar(true, $this->arquivo(self::png(), 'foto.png'));

        self::assertSame([['mime' => 'image/png', 'bytes' => \strlen(self::png())]], $this->meta->fotosEnviadas);
        self::assertSame([['trocarFotoDoPerfil', '1001']], $this->meta->chamadas);
    }

    #[TestDox('sem arquivo: 422')]
    public function testSemArquivo(): void
    {
        $this->expectException(PedidoDaConexaoInvalido::class);
        $this->expectExceptionMessage('whatsapp.conexao.recusa.foto_ausente');
        $this->enviar(true, null);
    }

    #[TestDox('texto com nome de PNG: 422 sem chamar a Meta')]
    public function testNaoEImagem(): void
    {
        $this->expectException(PedidoDaConexaoInvalido::class);
        $this->expectExceptionMessage('whatsapp.conexao.recusa.foto_formato');
        try {
            $this->enviar(true, $this->arquivo('não sou imagem', 'foto.png'));
        } finally {
            self::assertSame([], $this->meta->chamadas);
        }
    }

    #[TestDox('sem número conectado: 409')]
    public function testNaoConectada(): void
    {
        $this->conexoes->method('doEscritorio')->willReturn(null);

        $this->expectException(ConexaoNaoPermiteAAcao::class);
        $this->enviar(true, $this->arquivo(self::png(), 'foto.png'));
    }

    #[TestDox('a Meta recusa a imagem: 502')]
    public function testMetaRecusa(): void
    {
        $this->conexoes->method('doEscritorio')->willReturn(self::conexaoConectada(self::escritorio()));
        $this->meta->falhaEm['trocarFotoDoPerfil'] = new FalhaNaMeta(100, 'imagem recusada', 400);

        $this->expectException(MetaNaoConcluiuOPedido::class);
        $this->enviar(true, $this->arquivo(self::png(), 'foto.png'));
    }

    #[TestDox('colaborador: 403 sem chamar a Meta')]
    public function testColaborador(): void
    {
        $this->expectException(SoOPrimarioConfiguraOWhatsapp::class);
        $this->enviar(false, $this->arquivo(self::png(), 'foto.png'));
    }

    #[TestDox('ler: a URL que a Meta devolve agora')]
    public function testLer(): void
    {
        $this->conexoes->method('doEscritorio')->willReturn(self::conexaoConectada(self::escritorio()));

        self::assertSame($this->meta->fotoUrl, $this->ler(true)->fotoUrl);
    }

    #[TestDox('ler com a Meta fora do ar, sem conexão ou com a conexão desconectada: nula, sem erro')]
    public function testLerSemFoto(): void
    {
        $this->conexoes->method('doEscritorio')->willReturnOnConsecutiveCalls(
            self::conexaoConectada(self::escritorio()),
            null,
            self::conexaoConectando(self::escritorio()),
        );
        $this->meta->falhaEm['lerPerfil'] = new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, 'sem resposta', 0);

        self::assertNull($this->ler(true)->fotoUrl);
        self::assertNull($this->ler(true)->fotoUrl);
        self::assertNull($this->ler(true)->fotoUrl);
    }

    #[TestDox('ler como colaborador: 403')]
    public function testLerColaborador(): void
    {
        $this->expectException(SoOPrimarioConfiguraOWhatsapp::class);
        $this->ler(false);
    }

    private function enviar(bool $primario, ?UploadedFile $arquivo): void
    {
        (new EnviarFotoDoPerfilUseCase($this->guarda($primario), $this->conexoes, $this->meta, self::passos($this->meta, $this->conexoes)))
            ->executar(new EnviarFotoDoPerfilInput(self::pessoa(), self::escritorio(), $arquivo));
    }

    private function ler(bool $primario): PerfilComercial
    {
        return (new LerPerfilDoWhatsappUseCase($this->guarda($primario), $this->conexoes, $this->meta, self::passos($this->meta, $this->conexoes)))
            ->executar(self::pessoa(), self::escritorio());
    }

    private function arquivo(string $bytes, string $nome): UploadedFile
    {
        $caminho = sys_get_temp_dir() . '/whatsapp-unit-' . bin2hex(random_bytes(6));
        file_put_contents($caminho, $bytes);

        return new UploadedFile($caminho, $nome, null, null, true);
    }

    /** Um PNG de 1x1 pixel. */
    private static function png(): string
    {
        return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=', true);
    }
}
