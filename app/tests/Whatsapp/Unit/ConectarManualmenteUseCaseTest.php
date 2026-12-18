<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Entity\Tenant\Tenant;
use App\Repository\TenantRepository;
use App\Tests\Whatsapp\Falso\ClienteDaMetaFalso;
use App\Tests\Whatsapp\Support\MontagemDaConexao;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Enum\OrigemDaConexao;
use App\Whatsapp\Enum\SituacaoDaConexao;
use App\Whatsapp\Exception\ConexaoNaoPermiteAAcao;
use App\Whatsapp\Exception\EscritorioDoPlanoBNaoEncontrado;
use App\Whatsapp\Exception\MetaNaoConcluiuOPedido;
use App\Whatsapp\Exception\PedidoDaConexaoInvalido;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Service\EscritorioDoPlanoB;
use App\Whatsapp\UseCase\ConectarManualmenteUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

#[CoversClass(ConectarManualmenteUseCase::class)]
#[CoversClass(EscritorioDoPlanoB::class)]
final class ConectarManualmenteUseCaseTest extends TestCase
{
    use MontagemDaConexao;

    private const TOKEN = 'token-falso-de-teste';

    private ClienteDaMetaFalso $meta;
    private ConexaoWhatsappRepository&MockObject $conexoes;
    private Tenant $tenant;

    protected function setUp(): void
    {
        $this->meta = new ClienteDaMetaFalso();
        $this->conexoes = $this->createMock(ConexaoWhatsappRepository::class);
        $this->tenant = self::escritorio();
        $this->tenant->setIsActive(true);
    }

    #[TestDox('liga sem conexão: nasce manual, sem aceite, conectada pelo Master; prova lerNumero e assinarWebhooks, sem register')]
    public function testLigaSemConexao(): void
    {
        $master = self::pessoa(['ROLE_SUPER_ADMIN']);
        $gravada = null;
        $this->conexoes->expects(self::once())->method('salvar')->willReturnCallback(static function (ConexaoWhatsapp $c) use (&$gravada): void {
            $gravada = $c;
        });

        $saida = $this->useCase()->executar($master, 7, self::TOKEN, '2002', '1001');

        self::assertInstanceOf(ConexaoWhatsapp::class, $gravada);
        self::assertSame(OrigemDaConexao::Manual, $gravada->getOrigem());
        self::assertNull($gravada->getAceite());
        self::assertSame($master, $gravada->getConectadaPor());
        self::assertSame(SituacaoDaConexao::Conectada, $gravada->getSituacao());
        self::assertSame(self::TOKEN, self::cofre()->decifrar((string) $gravada->getTokenCifrado(), 7, '1001'));
        self::assertSame(['lerNumero', 'assinarWebhooks'], array_column($this->meta->chamadas, 0));
        self::assertSame(['situacao', 'origem', 'numero', 'phoneNumberId', 'wabaId', 'conectadaEm', 'desconectadaEm', 'atualizadaEm'], array_keys($saida->paraOMaster()));
        self::assertStringNotContainsString(self::TOKEN, (string) json_encode($saida->paraOMaster()));
    }

    #[TestDox('liga de novo o mesmo número depois de desconectado: a mesma linha volta a Conectada, como manual')]
    public function testLigaDeNovo(): void
    {
        $conexao = self::conexaoConectada($this->tenant);
        $conexao->desconectar(null);
        $aceite = $conexao->getAceite();
        $this->conexoes->method('doEscritorioParaOMaster')->willReturn($conexao);
        $this->conexoes->expects(self::once())->method('salvar')->with($conexao, true);

        $this->useCase()->executar(self::pessoa(['ROLE_SUPER_ADMIN']), 7, self::TOKEN, '2002', '1001');

        self::assertSame(SituacaoDaConexao::Conectada, $conexao->getSituacao());
        self::assertSame(OrigemDaConexao::Manual, $conexao->getOrigem());
        self::assertNotNull($aceite);
        self::assertSame($aceite, $conexao->getAceite(), 'o aceite que o escritório deu continua valendo');
    }

    #[TestDox('quem não é Master: AccessDenied, sem chamar a Meta')]
    public function testNaoMaster(): void
    {
        $this->expectException(AccessDeniedException::class);
        try {
            $this->useCase()->executar(self::pessoa(['ROLE_USER']), 7, self::TOKEN, '2002', '1001');
        } finally {
            self::assertSame([], $this->meta->chamadas);
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function invalidos(): iterable
    {
        yield 'token curto' => ['curto', '2002', '1001'];
        yield 'token com espaço' => ['token falso de teste com espaço', '2002', '1001'];
        yield 'waba com letras' => [self::TOKEN, 'abc', '1001'];
    }

    #[DataProvider('invalidos')]
    #[TestDox('pedido inválido ($_dataName): 422 sem chamar a Meta')]
    public function testInvalido(string $token, string $wabaId, string $phoneNumberId): void
    {
        $this->expectException(PedidoDaConexaoInvalido::class);
        try {
            $this->useCase()->executar(self::pessoa(['ROLE_SUPER_ADMIN']), 7, $token, $wabaId, $phoneNumberId);
        } finally {
            self::assertSame([], $this->meta->chamadas);
        }
    }

    #[TestDox('escritório inexistente ou suspenso: 404')]
    public function testEscritorioInexistente(): void
    {
        $this->tenant->setIsActive(false);

        $this->expectException(EscritorioDoPlanoBNaoEncontrado::class);
        $this->useCase()->executar(self::pessoa(['ROLE_SUPER_ADMIN']), 7, self::TOKEN, '2002', '1001');
    }

    #[TestDox('conexão ainda ligada a OUTRO número: 409, trocar é desconectar antes')]
    public function testOutroNumeroLigado(): void
    {
        $this->conexoes->method('doEscritorioParaOMaster')->willReturn(self::conexaoConectada($this->tenant));

        $this->expectException(ConexaoNaoPermiteAAcao::class);
        $this->expectExceptionMessage('whatsapp.conexao.recusa.trocar_numero');
        $this->useCase()->executar(self::pessoa(['ROLE_SUPER_ADMIN']), 7, self::TOKEN, '2002', '9999');
    }

    #[TestDox('Meta falha ao assinar: nada é gravado')]
    public function testMetaFalha(): void
    {
        $this->meta->falhaEm['assinarWebhooks'] = new FalhaNaMeta(FalhaNaMeta::TOKEN_INVALIDO, 'token inválido', 401);
        $this->conexoes->expects(self::never())->method('salvar');

        $this->expectException(MetaNaoConcluiuOPedido::class);
        $this->useCase()->executar(self::pessoa(['ROLE_SUPER_ADMIN']), 7, self::TOKEN, '2002', '1001');
    }

    private function useCase(): ConectarManualmenteUseCase
    {
        $tenants = $this->createStub(TenantRepository::class);
        $tenants->method('find')->willReturnCallback(fn (mixed $id): ?Tenant => 7 === $id ? $this->tenant : null);

        return new ConectarManualmenteUseCase($this->guarda(false), new EscritorioDoPlanoB($tenants), $this->conexoes, self::passos($this->meta, $this->conexoes));
    }
}
