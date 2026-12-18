<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Entity\Tenant\Tenant;
use App\Repository\TenantRepository;
use App\Tests\Whatsapp\Falso\ClienteDaMetaFalso;
use App\Tests\Whatsapp\Support\LogEmMemoria;
use App\Tests\Whatsapp\Support\MontagemDaConexao;
use App\Whatsapp\DTO\DesconectarWhatsappInput;
use App\Whatsapp\Enum\SituacaoDaConexao;
use App\Whatsapp\Exception\ConexaoNaoPermiteAAcao;
use App\Whatsapp\Exception\SoOPrimarioConfiguraOWhatsapp;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Service\CofreDoWhatsapp;
use App\Whatsapp\Service\EscritorioDoPlanoB;
use App\Whatsapp\UseCase\DesconectarWhatsappUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

#[CoversClass(DesconectarWhatsappUseCase::class)]
final class DesconectarWhatsappUseCaseTest extends TestCase
{
    use MontagemDaConexao;

    private ClienteDaMetaFalso $meta;
    private LogEmMemoria $log;
    private ConexaoWhatsappRepository&MockObject $conexoes;
    private Tenant $tenant;

    protected function setUp(): void
    {
        $this->meta = new ClienteDaMetaFalso();
        $this->log = new LogEmMemoria();
        $this->conexoes = $this->createMock(ConexaoWhatsappRepository::class);
        $this->tenant = self::escritorio();
        $this->tenant->setIsActive(true);
    }

    #[TestDox('primário desconecta: tira a assinatura na Meta, apaga o token e mantém o número')]
    public function testPrimarioDesconecta(): void
    {
        $conexao = self::conexaoConectada($this->tenant);
        $this->conexoes->method('doEscritorio')->willReturn($conexao);
        $this->conexoes->expects(self::once())->method('salvar')->with($conexao, true);
        $quem = self::pessoa();

        $saida = $this->useCase(primario: true)->executar(DesconectarWhatsappInput::peloPrimario($quem, $this->tenant));

        self::assertSame([['removerAssinatura', '1001']], $this->meta->chamadas);
        self::assertNull($conexao->getTokenCifrado());
        self::assertSame(SituacaoDaConexao::Desconectada, $conexao->getSituacao());
        self::assertSame('+5561900000000', $conexao->getNumeroE164());
        self::assertSame('1001', $conexao->getPhoneNumberId());
        self::assertSame($quem, $conexao->getDesconectadaPor());
        self::assertSame('desconectada', $saida->situacao);
    }

    #[TestDox('a Meta falha ao tirar a assinatura: desconecta mesmo assim e o log tem só o código')]
    public function testMetaFalhaAindaDesconecta(): void
    {
        $conexao = self::conexaoConectada($this->tenant);
        $this->conexoes->method('doEscritorio')->willReturn($conexao);
        $this->conexoes->expects(self::once())->method('salvar');
        $this->meta->falhaEm['removerAssinatura'] = new FalhaNaMeta(190, 'mensagem crua com token-falso-de-teste', 401);

        $this->useCase(primario: true)->executar(DesconectarWhatsappInput::peloPrimario(self::pessoa(), $this->tenant));

        self::assertNull($conexao->getTokenCifrado());
        self::assertSame(SituacaoDaConexao::Desconectada, $conexao->getSituacao());
        self::assertSame(['codigo' => 190, 'status' => 401], $this->log->registros[0]['contexto']);
        self::assertStringNotContainsString('token-falso-de-teste', $this->log->tudoComoTexto());
    }

    #[TestDox('o token guardado não abre (outra chave): desconecta mesmo assim, sem chamar a Meta')]
    public function testTokenIlegivelAindaDesconecta(): void
    {
        $conexao = self::conexaoConectada($this->tenant);
        $this->conexoes->method('doEscritorio')->willReturn($conexao);

        (new DesconectarWhatsappUseCase($this->guarda(true), $this->escritorios(), $this->conexoes, new CofreDoWhatsapp(str_repeat('cd', 32)), $this->meta, $this->log))
            ->executar(DesconectarWhatsappInput::peloPrimario(self::pessoa(), $this->tenant));

        self::assertSame([], $this->meta->chamadas);
        self::assertSame(SituacaoDaConexao::Desconectada, $conexao->getSituacao());
    }

    #[TestDox('colaborador: 403 e nada muda')]
    public function testColaborador(): void
    {
        $conexao = self::conexaoConectada($this->tenant);
        $this->conexoes->method('doEscritorio')->willReturn($conexao);
        $this->conexoes->expects(self::never())->method('salvar');

        $this->expectException(SoOPrimarioConfiguraOWhatsapp::class);
        try {
            $this->useCase(primario: false)->executar(DesconectarWhatsappInput::peloPrimario(self::pessoa(), $this->tenant));
        } finally {
            self::assertNotNull($conexao->getTokenCifrado());
        }
    }

    #[TestDox('já desconectada ou sem conexão: 409')]
    public function testNadaADesconectar(): void
    {
        $conexao = self::conexaoConectada($this->tenant);
        $conexao->desconectar(null);
        $this->conexoes->method('doEscritorio')->willReturnOnConsecutiveCalls($conexao, null);

        foreach ([1, 2] as $vez) {
            try {
                $this->useCase(primario: true)->executar(DesconectarWhatsappInput::peloPrimario(self::pessoa(), $this->tenant));
                self::fail('deveria recusar na vez ' . $vez);
            } catch (ConexaoNaoPermiteAAcao $e) {
                self::assertSame('whatsapp.conexao.recusa.nao_conectada', $e->getMessage());
            }
        }
    }

    #[TestDox('pelo painel: o Master desconecta o escritório escolhido; quem não é Master leva AccessDenied')]
    public function testPeloMaster(): void
    {
        $conexao = self::conexaoConectada($this->tenant);
        $this->conexoes->method('doEscritorioParaOMaster')->with($this->tenant)->willReturn($conexao);

        $this->useCase(primario: false)->executar(DesconectarWhatsappInput::peloMaster(self::pessoa(['ROLE_SUPER_ADMIN']), 7));
        self::assertSame(SituacaoDaConexao::Desconectada, $conexao->getSituacao());

        $this->expectException(AccessDeniedException::class);
        $this->useCase(primario: true)->executar(DesconectarWhatsappInput::peloMaster(self::pessoa(['ROLE_USER']), 7));
    }

    private function useCase(bool $primario): DesconectarWhatsappUseCase
    {
        return new DesconectarWhatsappUseCase($this->guarda($primario), $this->escritorios(), $this->conexoes, self::cofre(), $this->meta, $this->log);
    }

    private function escritorios(): EscritorioDoPlanoB
    {
        $tenants = $this->createStub(TenantRepository::class);
        $tenants->method('find')->willReturn($this->tenant);

        return new EscritorioDoPlanoB($tenants);
    }
}
