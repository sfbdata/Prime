<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Tests\Whatsapp\Support\MontagemDaConexao;
use App\Whatsapp\Exception\SoOPrimarioConfiguraOWhatsapp;
use App\Whatsapp\Exception\WhatsappNaoConfiguradoNoServidor;
use App\Whatsapp\Meta\ClienteDaMetaHttp;
use App\Whatsapp\Service\CofreDoWhatsapp;
use App\Whatsapp\Service\ConfiguracaoDoCadastroNaMeta;
use App\Whatsapp\UseCase\ObterCadastroNaMetaUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(ObterCadastroNaMetaUseCase::class)]
#[CoversClass(ConfiguracaoDoCadastroNaMeta::class)]
final class ObterCadastroNaMetaUseCaseTest extends TestCase
{
    use MontagemDaConexao;

    #[TestDox('devolve só o App ID, o ID da configuração e a versão da Graph API')]
    public function testDevolve(): void
    {
        $saida = (new ObterCadastroNaMetaUseCase($this->guarda(true), new ConfiguracaoDoCadastroNaMeta('111', '222'), self::cofre()))
            ->executar(self::pessoa(), self::escritorio());

        self::assertSame(['appId' => '111', 'configId' => '222', 'versao' => ClienteDaMetaHttp::VERSAO], $saida->paraArray());
    }

    /** @return iterable<string, array{?string, ?string, ?string}> */
    public static function semConfiguracao(): iterable
    {
        yield 'sem App ID' => [null, '222', self::chaveDeTeste()];
        yield 'sem ID da configuração' => ['111', '', self::chaveDeTeste()];
        yield 'App ID com letras' => ['abc', '222', self::chaveDeTeste()];
        yield 'sem chave de cifra' => ['111', '222', null];
    }

    #[DataProvider('semConfiguracao')]
    #[TestDox('$_dataName: 503')]
    public function testSemConfiguracao(?string $appId, ?string $configId, ?string $chave): void
    {
        $this->expectException(WhatsappNaoConfiguradoNoServidor::class);
        (new ObterCadastroNaMetaUseCase($this->guarda(true), new ConfiguracaoDoCadastroNaMeta($appId, $configId), new CofreDoWhatsapp($chave)))
            ->executar(self::pessoa(), self::escritorio());
    }

    #[TestDox('colaborador: 403')]
    public function testColaborador(): void
    {
        $this->expectException(SoOPrimarioConfiguraOWhatsapp::class);
        (new ObterCadastroNaMetaUseCase($this->guarda(false), new ConfiguracaoDoCadastroNaMeta('111', '222'), self::cofre()))
            ->executar(self::pessoa(), self::escritorio());
    }
}
