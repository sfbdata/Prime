<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Repository\UserTenantRepository;
use App\Tenant\Service\RegraDosPrimarios;
use App\Termo\Entity\AceiteTermo;
use App\Termo\Enum\OrigemDoAceite;
use App\Termo\Repository\AceiteTermoRepository;
use App\Whatsapp\DTO\AceitarTermosDoWhatsappInput;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Enum\OrigemDaConexao;
use App\Whatsapp\Enum\SituacaoDaConexao;
use App\Whatsapp\Exception\AceiteDoWhatsappRecusadoException;
use App\Whatsapp\Exception\ConexaoDoWhatsappEmAndamentoException;
use App\Whatsapp\Exception\SoOPrimarioConectaOWhatsappException;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\VersaoDoAceiteDoWhatsapp;
use App\Whatsapp\UseCase\AceitarTermosDoWhatsappUseCase;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * "Li e aceito. Conectar WhatsApp." (F13, C02; spec whatsapp-api-oficial-1812 §2.1 e B3). Mocks dos repositórios do
 * aceite, da conexão e dos vínculos; a regra dos primários e a guarda são os objetos reais.
 */
#[CoversClass(AceitarTermosDoWhatsappUseCase::class)]
#[CoversClass(PrimarioDoWhatsapp::class)]
#[CoversClass(AceitarTermosDoWhatsappInput::class)]
#[CoversClass(AceiteDoWhatsappRecusadoException::class)]
#[CoversClass(SoOPrimarioConectaOWhatsappException::class)]
#[CoversClass(ConexaoDoWhatsappEmAndamentoException::class)]
final class AceitarTermosDoWhatsappUseCaseTest extends TestCase
{
    private AceiteTermoRepository&MockObject $aceites;
    private ConexaoWhatsappRepository&MockObject $conexoes;
    private UserTenantRepository&MockObject $vinculos;
    private Tenant $tenant;
    private User $usuario;

    protected function setUp(): void
    {
        $this->aceites = $this->createMock(AceiteTermoRepository::class);
        $this->conexoes = $this->createMock(ConexaoWhatsappRepository::class);
        $this->vinculos = $this->createMock(UserTenantRepository::class);
        $this->tenant = self::escritorio(7);
        $this->usuario = (new User())->setFullName('Ana Primária');
    }

    private function sut(): AceitarTermosDoWhatsappUseCase
    {
        $primario = new PrimarioDoWhatsapp($this->vinculos, new RegraDosPrimarios($this->vinculos));

        return new AceitarTermosDoWhatsappUseCase($primario, $this->aceites, $this->conexoes);
    }

    private static function escritorio(int $id): Tenant
    {
        $tenant = new Tenant();
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($tenant, $id);

        return $tenant;
    }

    private function vinculo(bool $sistema): void
    {
        $perfil = (new TenantRole())->setTenant($this->tenant)->setName('Perfil')->setIsSystem($sistema);
        $vinculo = (new UserTenant($this->usuario, $this->tenant))->setTenantRole($perfil);
        $this->vinculos->method('findAtivoPorUserETenant')->willReturn($vinculo);
    }

    /** @param list<string>|null $termos */
    private function input(string $numero = '+55 61 98256-9322', ?array $termos = null): AceitarTermosDoWhatsappInput
    {
        return new AceitarTermosDoWhatsappInput($this->usuario, $this->tenant, $numero, $termos ?? AceitarTermosDoWhatsappUseCase::TERMOS, '10.0.0.1', 'Navegador de teste');
    }

    #[TestDox('primário sem conexão: grava o aceite (origem whatsapp, versão curta) e cria a conexão em Conectando, num flush só')]
    public function testPrimarioConecta(): void
    {
        $this->vinculo(true);
        $this->conexoes->method('doEscritorio')->with($this->tenant)->willReturn(null);
        $this->aceites->method('doUsuarioNaVersaoEOrigem')->willReturn(null);
        $aceiteSalvo = null;
        $this->aceites->expects($this->once())->method('salvar')->willReturnCallback(function (AceiteTermo $a, bool $flush = false) use (&$aceiteSalvo): void {
            self::assertFalse($flush, 'o flush é um só, no fim');
            $aceiteSalvo = $a;
        });
        $conexaoSalva = null;
        $this->conexoes->expects($this->once())->method('salvar')->willReturnCallback(function (ConexaoWhatsapp $c, bool $flush) use (&$conexaoSalva): void {
            self::assertTrue($flush);
            $conexaoSalva = $c;
        });

        $this->sut()->executar($this->input());

        self::assertInstanceOf(AceiteTermo::class, $aceiteSalvo);
        self::assertSame(OrigemDoAceite::Whatsapp, $aceiteSalvo->getOrigem());
        self::assertSame('whatsapp-v1.0-17-12-2026-e7', $aceiteSalvo->getVersao(), 'a versão gravada leva o escritório (A21)');
        self::assertSame($this->tenant, $aceiteSalvo->getTenant());
        self::assertSame('10.0.0.1', $aceiteSalvo->getIp());
        self::assertSame('Navegador de teste', $aceiteSalvo->getUserAgent());
        self::assertInstanceOf(ConexaoWhatsapp::class, $conexaoSalva);
        self::assertSame(SituacaoDaConexao::Conectando, $conexaoSalva->getSituacao());
        self::assertSame(OrigemDaConexao::CadastroMeta, $conexaoSalva->getOrigem());
        self::assertSame($aceiteSalvo, $conexaoSalva->getAceite());
        self::assertSame($this->usuario, $conexaoSalva->getConectadaPor());
        self::assertNull($conexaoSalva->getNumeroE164(), 'o número só é gravado quando a Meta confirma (PR 1.2)');
    }

    #[TestDox('conexão desconectada e aceite já dado neste escritório: reaproveita o aceite e recomeça a mesma conexão')]
    public function testReconectaReaproveitandoOAceite(): void
    {
        $this->vinculo(true);
        $conexao = new ConexaoWhatsapp($this->tenant, OrigemDaConexao::Manual, null, null);
        $conexao->desconectar(null);
        $this->conexoes->method('doEscritorio')->willReturn($conexao);
        $anterior = new AceiteTermo($this->usuario, self::versaoDoEscritorio7(), '10.0.0.9', null, self::escritorio(7), OrigemDoAceite::Whatsapp);
        $this->aceites->method('doUsuarioNaVersaoEOrigem')->with($this->usuario, self::versaoDoEscritorio7(), OrigemDoAceite::Whatsapp)->willReturn($anterior);
        $this->aceites->expects($this->never())->method('salvar');
        $this->conexoes->expects($this->once())->method('salvar')->with($conexao, true);

        $this->sut()->executar($this->input());

        self::assertSame(SituacaoDaConexao::Conectando, $conexao->getSituacao());
        self::assertSame(OrigemDaConexao::CadastroMeta, $conexao->getOrigem());
        self::assertSame($anterior, $conexao->getAceite());
        self::assertSame($this->usuario, $conexao->getConectadaPor());
    }

    #[TestDox('aceite dado em outro escritório não colide: a busca é pela versão deste escritório e um aceite novo é gravado')]
    public function testAceiteDeOutroEscritorioNaoColide(): void
    {
        $this->vinculo(true);
        $this->conexoes->method('doEscritorio')->willReturn(null);
        $this->aceites->expects($this->once())->method('doUsuarioNaVersaoEOrigem')
            ->with($this->usuario, self::versaoDoEscritorio7(), OrigemDoAceite::Whatsapp)
            ->willReturn(null);
        $this->aceites->expects($this->once())->method('salvar');
        $this->conexoes->expects($this->once())->method('salvar');

        $this->sut()->executar($this->input());
    }

    #[TestDox('dois aceites ao mesmo tempo no escritório: o índice único recusa o segundo, que vira "em andamento" e não 500')]
    public function testCorridaEntreDoisAceites(): void
    {
        $this->vinculo(true);
        $this->conexoes->method('doEscritorio')->willReturn(null);
        $this->aceites->method('doUsuarioNaVersaoEOrigem')->willReturn(null);
        $violacao = new UniqueConstraintViolationException($this->createStub(DriverException::class), null);
        $this->conexoes->method('salvar')->willThrowException($violacao);

        try {
            $this->sut()->executar($this->input());
            self::fail('a corrida perdida tinha que virar ConexaoDoWhatsappEmAndamentoException');
        } catch (ConexaoDoWhatsappEmAndamentoException $e) {
            self::assertSame('whatsapp.recusa.em_andamento', $e->getMessage());
            self::assertSame($violacao, $e->getPrevious());
        }
    }

    private static function versaoDoEscritorio7(): string
    {
        return VersaoDoAceiteDoWhatsapp::vigente(7)->texto();
    }

    #[TestDox('colaborador (perfil que não é de sistema) ou sem vínculo: recusa de primário, sem gravar nada')]
    public function testSoOPrimario(): void
    {
        $this->vinculo(false);
        $this->conexoes->expects($this->never())->method('salvar');
        $this->aceites->expects($this->never())->method('salvar');

        $this->expectException(SoOPrimarioConectaOWhatsappException::class);
        $this->sut()->executar($this->input());
    }

    #[TestDox('sem vínculo ativo com o escritório: recusa de primário')]
    public function testSemVinculo(): void
    {
        $this->vinculos->method('findAtivoPorUserETenant')->willReturn(null);
        $this->conexoes->expects($this->never())->method('salvar');

        $this->expectException(SoOPrimarioConectaOWhatsappException::class);
        $this->sut()->executar($this->input());
    }

    /** @return iterable<string, array{string, list<string>, string}> */
    public static function invalidos(): iterable
    {
        $todos = AceitarTermosDoWhatsappUseCase::TERMOS;
        yield 'três declarações' => ['61982569322', \array_slice($todos, 0, 3), 'whatsapp.recusa.termos'];
        yield 'nenhuma declaração' => ['61982569322', [], 'whatsapp.recusa.termos'];
        yield 'declaração desconhecida no lugar de uma' => ['61982569322', [...\array_slice($todos, 0, 3), 'outra'], 'whatsapp.recusa.termos'];
        yield 'nove dígitos' => ['(61) 9825-693', $todos, 'whatsapp.recusa.numero'];
        yield 'vazio' => ['', $todos, 'whatsapp.recusa.numero'];
        yield 'mais de 15 dígitos' => ['+55 61 98256-9322 1234', $todos, 'whatsapp.recusa.numero'];
    }

    /** @param list<string> $termos */
    #[DataProvider('invalidos')]
    #[TestDox('recusa $_dataName, sem gravar nada')]
    public function testRecusaEntradaInvalida(string $numero, array $termos, string $chave): void
    {
        $this->vinculo(true);
        $this->conexoes->expects($this->never())->method('salvar');
        $this->aceites->expects($this->never())->method('salvar');

        $this->expectException(AceiteDoWhatsappRecusadoException::class);
        $this->expectExceptionMessage($chave);
        $this->sut()->executar($this->input($numero, $termos));
    }

    #[TestDox('número de 10 dígitos (fixo com DDD) passa')]
    public function testDezDigitosPassa(): void
    {
        $this->vinculo(true);
        $this->conexoes->method('doEscritorio')->willReturn(null);
        $this->conexoes->expects($this->once())->method('salvar');

        $this->sut()->executar($this->input('(61) 3256-9322'));
    }

    #[TestDox('número já conectado ou suspenso na Meta: recusa, sem tocar na conexão')]
    public function testJaConectado(): void
    {
        $this->vinculo(true);
        $conexao = new ConexaoWhatsapp($this->tenant, OrigemDaConexao::CadastroMeta, null, null);
        $conexao->concluir('5561982569322', '123', '456', 'cifrado', 1, null);
        $this->conexoes->method('doEscritorio')->willReturn($conexao);
        $this->conexoes->expects($this->never())->method('salvar');

        try {
            $this->sut()->executar($this->input());
            self::fail('devia recusar');
        } catch (AceiteDoWhatsappRecusadoException $e) {
            self::assertSame('whatsapp.recusa.ja_conectado', $e->getMessage());
        }
        $conexao->suspender();
        $this->expectExceptionMessage('whatsapp.recusa.ja_conectado');
        $this->sut()->executar($this->input());
    }
}
