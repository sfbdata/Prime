<?php

declare(strict_types=1);

namespace App\Tests\Auth\Unit;

use App\Auth\Service\ConversaoDoCadastro;
use App\Master\Entity\ConfiguracaoGlobal;
use App\Master\Repository\ConfiguracaoGlobalRepository;
use App\Master\Service\CatalogoDeConfiguracoes;
use App\Master\Service\GoogleAds;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/** A decisão de converter (usada pelos cadastros por e-mail, Google e Facebook) e a marca da origem. */
#[CoversClass(ConversaoDoCadastro::class)]
#[CoversClass(GoogleAds::class)]
final class ConversaoDoCadastroTest extends TestCase
{
    private function servico(string $id, string $rotulo): ConversaoDoCadastro
    {
        $linha = new ConfiguracaoGlobal();
        $linha->definirValores([
            CatalogoDeConfiguracoes::CAMPO_GOOGLE_ADS_ID => $id,
            CatalogoDeConfiguracoes::CAMPO_GOOGLE_ADS_ROTULO => $rotulo,
        ], null, new \DateTimeImmutable());
        $repositorio = $this->createStub(ConfiguracaoGlobalRepository::class);
        $repositorio->method('atual')->willReturn($linha);

        return new ConversaoDoCadastro(new GoogleAds($repositorio));
    }

    private function pedido(array $query): Request
    {
        $pedido = Request::create('/cadastro', 'GET', $query);
        $pedido->setSession(new Session(new MockArraySessionStorage()));

        return $pedido;
    }

    #[TestDox('com a marca, ID e rótulo: devolve o send_to uma vez só')]
    public function testConverteUmaVez(): void
    {
        $servico = $this->servico('AW-123456789', 'AbC-d_1');
        $pedido = $this->pedido(['origem' => 'link', 'vagas' => 'geral']);
        $servico->marcarOrigem($pedido);

        self::assertSame('AW-123456789/AbC-d_1', $servico->consumir($pedido->getSession()));
        self::assertNull($servico->consumir($pedido->getSession()));
    }

    #[TestDox('sem rótulo ou sem ID: nada a devolver e a marca fica')]
    public function testSemConfiguracao(): void
    {
        foreach ([['AW-123456789', ''], ['', 'AbC']] as [$id, $rotulo]) {
            $servico = $this->servico($id, $rotulo);
            $pedido = $this->pedido(['origem' => 'link', 'vagas' => 'geral']);
            $servico->marcarOrigem($pedido);

            self::assertNull($servico->consumir($pedido->getSession()));
            self::assertSame('vagas', $pedido->getSession()->get(ConversaoDoCadastro::CHAVE_SESSAO));
        }
    }

    #[TestDox('a marca só nasce com origem=link e vagas preenchido (até 64 caracteres)')]
    public function testMarca(): void
    {
        $servico = $this->servico('AW-123456789', 'AbC');
        foreach ([[], ['origem' => 'link'], ['vagas' => 'x'], ['origem' => 'outro', 'vagas' => 'x'], ['origem' => 'link', 'vagas' => ''],
            ['origem' => 'link', 'vagas' => str_repeat('a', 65)], ['origem' => 'link', 'vagas' => ['x']]] as $query) {
            $pedido = $this->pedido($query);
            $servico->marcarOrigem($pedido);
            self::assertNull($pedido->getSession()->get(ConversaoDoCadastro::CHAVE_SESSAO), json_encode($query));
        }
        $pedido = $this->pedido(['origem' => 'link', 'vagas' => str_repeat('a', 64)]);
        $servico->marcarOrigem($pedido);
        self::assertSame('vagas', $pedido->getSession()->get(ConversaoDoCadastro::CHAVE_SESSAO));
    }

    #[TestDox('google_ads(): nulo com ID vazio; com ID e sem rótulo, rotulo e send_to nulos')]
    public function testConfiguracao(): void
    {
        $repositorio = $this->createStub(ConfiguracaoGlobalRepository::class);
        $repositorio->method('atual')->willReturn(null);
        self::assertNull((new GoogleAds($repositorio))->configuracao());

        $linha = new ConfiguracaoGlobal();
        $linha->definirValores([CatalogoDeConfiguracoes::CAMPO_GOOGLE_ADS_ID => 'AW-123456'], null, new \DateTimeImmutable());
        $repositorio = $this->createStub(ConfiguracaoGlobalRepository::class);
        $repositorio->method('atual')->willReturn($linha);
        self::assertSame(['id' => 'AW-123456', 'rotulo' => null, 'send_to' => null], (new GoogleAds($repositorio))->configuracao());
    }
}
