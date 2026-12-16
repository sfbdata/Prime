<?php

declare(strict_types=1);

namespace App\Tests\Integracao\Unit;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Integracao\DTO\DocumentosDaPastaFinblueInput;
use App\Integracao\Entity\IntegracaoFinblue;
use App\Integracao\Entity\ModoDosDocumentosFinblue;
use App\Integracao\Exception\AcaoDaIntegracaoInvalidaException;
use App\Integracao\Exception\SemPermissaoNaIntegracaoException;
use App\Integracao\Repository\IntegracaoFinblueRepository;
use App\Integracao\Service\HistoricoDaIntegracaoFinblue;
use App\Integracao\Service\PrimarioDoEscritorio;
use App\Integracao\Service\VisaoDaIntegracaoFinblue;
use App\Integracao\UseCase\DefinirDocumentosDaPastaParaOFinblueUseCase;
use App\Repository\UserTenantRepository;
use App\Tenant\Service\RegraDosPrimarios;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Translation\IdentityTranslator;

/** "Documentos da pasta enviados ao FinBlue": só o primário, só com vínculo, um flush por mudança. */
#[CoversClass(DefinirDocumentosDaPastaParaOFinblueUseCase::class)]
#[CoversClass(DocumentosDaPastaFinblueInput::class)]
final class DefinirDocumentosDaPastaParaOFinblueUseCaseTest extends TestCase
{
    private IntegracaoFinblueRepository&MockObject $repo;
    private UserTenantRepository&MockObject $vinculos;
    private MockClock $relogio;
    private Tenant $tenant;
    private User $usuario;

    protected function setUp(): void
    {
        $this->repo = $this->createMock(IntegracaoFinblueRepository::class);
        $this->repo->method('linhasDaAuditoria')->willReturn([]);
        $this->vinculos = $this->createMock(UserTenantRepository::class);
        $this->relogio = new MockClock('2026-12-15 10:00:00', 'America/Sao_Paulo');
        $this->tenant = (new Tenant())->setName('Escritório');
        $this->usuario = (new User())->setFullName('Ana')->setIsActive(true);
    }

    #[TestDox('liga as duas chaves e o modo cópia: grava uma vez por mudança e devolve o estado inteiro')]
    public function testLigaTudo(): void
    {
        $this->comoPrimario(true);
        $integracao = $this->vinculada();
        $this->repo->method('doEscritorio')->willReturn($integracao);
        $this->repo->expects(self::exactly(3))->method('salvar');

        $saida = $this->useCase()->executar($this->tenant, $this->usuario, new DocumentosDaPastaFinblueInput(true, true, ModoDosDocumentosFinblue::Copia));

        self::assertSame(['contrato' => true, 'identificacao' => true, 'modo' => 'copia'], $saida->documentos);
        self::assertSame(['contrato' => true, 'identificacao' => true, 'modo' => 'copia'], $saida->paraResposta()['documentos']);
        self::assertTrue($integracao->enviaContrato());
    }

    #[TestDox('desliga o que estava ligado')]
    public function testDesliga(): void
    {
        $this->comoPrimario(true);
        $integracao = $this->vinculada();
        $integracao->enviarContrato(true, $this->relogio->now());
        $this->repo->method('doEscritorio')->willReturn($integracao);

        $saida = $this->useCase()->executar($this->tenant, $this->usuario, new DocumentosDaPastaFinblueInput(false, false, ModoDosDocumentosFinblue::Referencia));

        self::assertSame(['contrato' => false, 'identificacao' => false, 'modo' => 'referencia'], $saida->documentos);
    }

    #[TestDox('quem não é primário recebe SemPermissao e nada é gravado')]
    public function testSoPrimario(): void
    {
        $this->comoPrimario(false);
        $this->repo->expects(self::never())->method('salvar');

        $this->expectException(SemPermissaoNaIntegracaoException::class);
        $this->useCase()->executar($this->tenant, $this->usuario, new DocumentosDaPastaFinblueInput(true, false, ModoDosDocumentosFinblue::Referencia));
    }

    #[TestDox('sem integração gravada ou sem vínculo vira AcaoDaIntegracaoInvalida (409 na tela) e nada é gravado')]
    public function testSemVinculo(): void
    {
        $this->comoPrimario(true);
        $this->repo->method('doEscritorio')->willReturnOnConsecutiveCalls(null, new IntegracaoFinblue($this->tenant));
        $this->repo->expects(self::never())->method('salvar');
        $pedido = new DocumentosDaPastaFinblueInput(true, false, ModoDosDocumentosFinblue::Referencia);

        foreach ([1, 2] as $_) {
            try {
                $this->useCase()->executar($this->tenant, $this->usuario, $pedido);
                self::fail('passou sem vínculo');
            } catch (AcaoDaIntegracaoInvalidaException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[TestDox('o corpo da tela: aceita só booleanos e modo referencia ou copia; o resto não vira pedido')]
    public function testCorpoDaTela(): void
    {
        self::assertNotNull(DocumentosDaPastaFinblueInput::doCorpo(['contrato' => true, 'identificacao' => false, 'modo' => 'copia']));
        foreach ([
            [],
            ['contrato' => true, 'identificacao' => false, 'modo' => 'nuvem'],
            ['contrato' => true, 'identificacao' => false],
            ['contrato' => 'sim', 'identificacao' => false, 'modo' => 'copia'],
            ['contrato' => 1, 'identificacao' => 0, 'modo' => 'copia'],
            ['contrato' => true, 'identificacao' => false, 'modo' => ['copia']],
        ] as $corpo) {
            self::assertNull(DocumentosDaPastaFinblueInput::doCorpo($corpo), json_encode($corpo));
        }
    }

    private function vinculada(): IntegracaoFinblue
    {
        $integracao = new IntegracaoFinblue($this->tenant);
        $integracao->gerarCodigo('r', $this->usuario, $this->relogio->now());
        $integracao->vincular('t', '1', 'Org', $this->relogio->now());

        return $integracao;
    }

    private function comoPrimario(bool $primario): void
    {
        $perfil = (new TenantRole())->setIsSystem($primario);
        $vinculo = new UserTenant($this->usuario, $this->tenant);
        $vinculo->setTenantRole($perfil);
        $this->vinculos->method('findAtivoPorUserETenant')->willReturn($vinculo);
    }

    private function useCase(): DefinirDocumentosDaPastaParaOFinblueUseCase
    {
        $tradutor = new IdentityTranslator();
        $visao = new VisaoDaIntegracaoFinblue($this->repo, new HistoricoDaIntegracaoFinblue($tradutor), $tradutor, $this->relogio);

        return new DefinirDocumentosDaPastaParaOFinblueUseCase(
            new PrimarioDoEscritorio($this->vinculos, new RegraDosPrimarios($this->vinculos)),
            $this->repo,
            $visao,
            $this->relogio,
        );
    }
}
