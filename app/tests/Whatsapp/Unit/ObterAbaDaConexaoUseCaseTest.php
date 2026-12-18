<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Entity\Auth\User;
use App\Termo\Entity\AceiteTermo;
use App\Termo\Enum\OrigemDoAceite;
use App\Tests\Whatsapp\Support\MontagemDaConexao;
use App\Whatsapp\DTO\AbaDaConexaoOutput;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Enum\DiasDeAtendimento;
use App\Whatsapp\Enum\OrigemDaConexao;
use App\Whatsapp\Exception\SoOPrimarioConfiguraOWhatsapp;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;
use App\Whatsapp\Service\CofreDoWhatsapp;
use App\Whatsapp\UseCase\ObterAbaDaConexaoUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** A aba Conexão do WhatsApp (desenho 22, C01 a C12): o que ela mostra, só ao primário, e nunca o token. */
#[CoversClass(ObterAbaDaConexaoUseCase::class)]
#[CoversClass(AbaDaConexaoOutput::class)]
final class ObterAbaDaConexaoUseCaseTest extends TestCase
{
    use MontagemDaConexao;

    private const SEGUNDA_10H = '2026-12-14 10:00:00';

    #[TestDox('conectada com aceite: número formatado, quem aceitou, quando, a versão dos termos e o escritório')]
    public function testConectadaComAceite(): void
    {
        $tenant = self::escritorio();
        $tenant->setName('Farlei Assis da Rocha Sociedade');
        $quem = (new User())->setFullName('Ana Souza');
        $aceite = new AceiteTermo($quem, 'whatsapp-v1.0-17-12-2026-e7', '127.0.0.1', null, $tenant, OrigemDoAceite::Whatsapp);
        $conexao = new ConexaoWhatsapp($tenant, OrigemDaConexao::CadastroMeta, $aceite, $quem);
        $conexao->concluir('+5561982569322', '1001', '2002', self::cofre()->cifrar('token-secreto', 7, '1001'), CofreDoWhatsapp::VERSAO, 'Escritório Farlei');

        $saida = $this->useCase(true, $conexao, null)->executar((new User())->setFullName('Bruno Lima'), $tenant, new \DateTimeImmutable(self::SEGUNDA_10H));

        self::assertSame('+55 61 98256-9322', $saida->numeroParaExibir);
        self::assertSame('Ana Souza', $saida->aceitoPor);
        self::assertSame($aceite->getAceitoEm(), $saida->aceitoEm);
        self::assertSame('1.0', $saida->versaoNumero);
        self::assertSame('17/12/2026', $saida->versaoData);
        self::assertSame('Farlei Assis da Rocha Sociedade', $saida->escritorio);
        self::assertSame('FA', $saida->iniciais);
        self::assertSame('Bruno Lima', $saida->usuario);
        self::assertSame('Escritório Farlei', $saida->conexao?->nomeExibido);
        self::assertTrue($saida->abertoAgora, 'segunda às 10h, no horário padrão de 9h às 18h');
        self::assertStringNotContainsString('token-secreto', serialize($saida));
    }

    #[TestDox('sem configuração gravada: os padrões do desenho (segunda a sexta, 09:00 às 18:00, as duas automáticas ligadas)')]
    public function testPadroes(): void
    {
        $saida = $this->useCase(true, null, null)->executar(self::pessoa(), self::escritorio(), new \DateTimeImmutable('2026-12-13 10:00:00'));

        self::assertNull($saida->conexao);
        self::assertNull($saida->numeroParaExibir);
        self::assertNull($saida->aceitoPor);
        self::assertNull($saida->versaoGravada);
        self::assertSame(['dias' => 'seg_sex', 'inicio' => '09:00', 'fim' => '18:00', 'boasVindasLigada' => true, 'boasVindasTexto' => ConfiguracaoDoWhatsapp::BOAS_VINDAS_PADRAO, 'ausenciaLigada' => true, 'ausenciaTexto' => ConfiguracaoDoWhatsapp::AUSENCIA_PADRAO], $saida->configuracao->paraArray());
        self::assertFalse($saida->abertoAgora, 'domingo fica fora de segunda a sexta');
    }

    #[TestDox('a configuração gravada é a que vale')]
    public function testConfiguracaoGravada(): void
    {
        $tenant = self::escritorio();
        $configuracao = new ConfiguracaoDoWhatsapp($tenant);
        $configuracao->definirHorario(DiasDeAtendimento::Todos, new \DateTimeImmutable('07:30'), new \DateTimeImmutable('12:00'), null);

        $saida = $this->useCase(true, null, $configuracao)->executar(self::pessoa(), $tenant, new \DateTimeImmutable(self::SEGUNDA_10H));

        self::assertSame(['todos', '07:30', '12:00'], [$saida->configuracao->dias, $saida->configuracao->inicio, $saida->configuracao->fim]);
    }

    #[TestDox('versão gravada fora do formato do aceite: fica como veio, sem número nem data')]
    public function testVersaoForaDoFormato(): void
    {
        $tenant = self::escritorio();
        $saida = $this->useCase(true, self::conexaoConectada($tenant), null)->executar(self::pessoa(), $tenant, new \DateTimeImmutable(self::SEGUNDA_10H));

        self::assertSame('whatsapp-v1', $saida->versaoGravada);
        self::assertNull($saida->versaoNumero);
        self::assertNull($saida->versaoData);
    }

    #[TestDox('colaborador: recusado antes de ler qualquer coisa')]
    public function testColaborador(): void
    {
        $conexoes = $this->createMock(ConexaoWhatsappRepository::class);
        $conexoes->expects(self::never())->method('doEscritorio');

        $this->expectException(SoOPrimarioConfiguraOWhatsapp::class);
        (new ObterAbaDaConexaoUseCase($this->guarda(false), $conexoes, $this->createStub(ConfiguracaoDoWhatsappRepository::class)))
            ->executar(self::pessoa(), self::escritorio());
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function numeros(): iterable
    {
        yield 'celular' => ['+5561982569322', '+55 61 98256-9322'];
        yield 'fixo' => ['+556132345678', '+55 61 3234-5678'];
        yield 'de fora' => ['+351912345678', '+351912345678'];
        yield 'vazio' => ['', null];
        yield 'nulo' => [null, null];
    }

    #[DataProvider('numeros')]
    #[TestDox('número $_dataName')]
    public function testNumeroParaExibir(?string $e164, ?string $esperado): void
    {
        self::assertSame($esperado, AbaDaConexaoOutput::numeroParaExibir($e164));
    }

    #[TestDox('iniciais pela regra do desenho: primeira letra das duas primeiras palavras, sem o que vem depois do ponto médio')]
    public function testIniciais(): void
    {
        self::assertSame('Ée', AbaDaConexaoOutput::iniciais('Écio estúdio'));
        self::assertSame('FA', AbaDaConexaoOutput::iniciais('  Farlei   Assis · da Rocha'));
        self::assertSame('B', AbaDaConexaoOutput::iniciais('BlueJus'));
        self::assertSame('', AbaDaConexaoOutput::iniciais(''));
    }

    private function useCase(bool $primario, ?ConexaoWhatsapp $conexao, ?ConfiguracaoDoWhatsapp $configuracao): ObterAbaDaConexaoUseCase
    {
        $conexoes = $this->createStub(ConexaoWhatsappRepository::class);
        $conexoes->method('doEscritorio')->willReturn($conexao);
        $configuracoes = $this->createStub(ConfiguracaoDoWhatsappRepository::class);
        $configuracoes->method('doEscritorio')->willReturn($configuracao);

        return new ObterAbaDaConexaoUseCase($this->guarda($primario), $conexoes, $configuracoes);
    }
}
