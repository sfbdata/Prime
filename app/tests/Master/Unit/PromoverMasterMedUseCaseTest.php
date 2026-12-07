<?php

declare(strict_types=1);

namespace App\Tests\Master\Unit;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Master\DTO\PromoverMasterInput;
use App\Master\Enum\ProdutoDoMaster;
use App\Master\Exception\OperacaoDeMasterRecusada;
use App\Master\Repository\ContasDoSistemaRepository;
use App\Master\Service\RegraDosMasters;
use App\Master\UseCase\PromoverMasterUseCase;
use App\Repository\UserRepository;
use App\Repository\UserTenantRepository;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Promover a Master Med (spec docs/specs/master-med-perfil-e-casca.md §4c, P3): caminho feliz, cada recusa e a prova
 * de que os papéis do BlueJus (ROLE_SUPER_ADMIN, ROLE_MASTER_PRIMARIO) nunca entram. As guardas são as mesmas do
 * produto BlueJus (PromoverMasterUseCaseTest), no mesmo UseCase.
 */
#[CoversClass(PromoverMasterUseCase::class)]
#[CoversClass(ProdutoDoMaster::class)]
final class PromoverMasterMedUseCaseTest extends TestCase
{
    private UserRepository&MockObject $userRepository;
    private UserTenantRepository&MockObject $userTenantRepository;
    private EscopoDeAuditoriaDePlataforma $escopo;
    private PromoverMasterUseCase $useCase;
    private User $primario;
    private Tenant $escritorio;

    protected function setUp(): void
    {
        $this->userRepository       = $this->createMock(UserRepository::class);
        $this->userTenantRepository = $this->createMock(UserTenantRepository::class);
        $this->escopo  = new EscopoDeAuditoriaDePlataforma();
        $this->useCase = new PromoverMasterUseCase($this->userRepository, $this->userTenantRepository, new RegraDosMasters($this->createStub(ContasDoSistemaRepository::class)), $this->escopo);
        $this->primario   = $this->usuario(['ROLE_SUPER_ADMIN', 'ROLE_MASTER_PRIMARIO']);
        $this->escritorio = new Tenant();
    }

    #[TestDox('Med: o Master primário promove um usuário ativo do escritório; ganha SÓ ROLE_MASTER_MED, os outros papéis ficam, e grava sem escritório')]
    public function testPromoveAoMed(): void
    {
        $alvo = $this->usuario(['ROLE_ALGUM']);
        $this->encontrar($alvo, $this->vinculo($alvo, $this->escritorio));
        $this->userRepository->expects($this->once())->method('salvar')->with($alvo, true)
            ->willReturnCallback(fn () => self::assertTrue($this->escopo->estaLigado(), 'grava dentro do escopo de plataforma (tenant_id nulo)'));

        $saida = $this->useCase->executar($this->input(42));

        self::assertSame(['ROLE_ALGUM', 'ROLE_MASTER_MED'], RegraDosMasters::papeisGravados($alvo));
        self::assertNotContains('ROLE_SUPER_ADMIN', $alvo->getRoles(), 'o Med nunca dá os poderes do sistema BlueJus');
        self::assertNotContains('ROLE_MASTER_PRIMARIO', $alvo->getRoles());
        self::assertSame('Alvo', $saida->nome);
    }

    #[TestDox('Med: o primário do escritório (perfil de sistema) também é promovido, como no BlueJus')]
    public function testPromovePrimarioDoEscritorioAoMed(): void
    {
        $alvo = $this->usuario(['ROLE_USER']);
        $this->encontrar($alvo, $this->vinculo($alvo, $this->escritorio, sistema: true));
        $this->userRepository->expects($this->once())->method('salvar');

        $this->useCase->executar($this->input(42));

        self::assertContains('ROLE_MASTER_MED', $alvo->getRoles());
        self::assertNotContains('ROLE_SUPER_ADMIN', $alvo->getRoles());
    }

    #[TestDox('Med: Master secundário é recusado (só o primário promove)')]
    public function testRecusaMasterSecundario(): void
    {
        $this->esperarRecusa(OperacaoDeMasterRecusada::RECUSA_SO_PRIMARIO);

        $this->useCase->executar(new PromoverMasterInput($this->usuario(['ROLE_SUPER_ADMIN']), $this->escritorio, 42, ProdutoDoMaster::Med));
    }

    #[TestDox('Med: quem só é Master Med não promove ninguém')]
    public function testRecusaMasterMedComoAtor(): void
    {
        $this->esperarRecusa(OperacaoDeMasterRecusada::RECUSA_SO_PRIMARIO);

        $this->useCase->executar(new PromoverMasterInput($this->usuario(['ROLE_MASTER_MED', 'ROLE_MASTER_PRIMARIO']), $this->escritorio, 42, ProdutoDoMaster::Med));
    }

    #[TestDox('Med: sem escritório na sessão é recusado')]
    public function testRecusaSemEscritorio(): void
    {
        $this->esperarRecusa(OperacaoDeMasterRecusada::RECUSA_OUTRO_ESCRITORIO);

        $this->useCase->executar(new PromoverMasterInput($this->primario, null, 42, ProdutoDoMaster::Med));
    }

    #[TestDox('Med: alvo inexistente (ou nenhum escolhido) é recusado')]
    public function testRecusaAlvoInexistente(): void
    {
        $this->userRepository->method('find')->willReturn(null);
        $this->esperarRecusa(OperacaoDeMasterRecusada::RECUSA_SEM_ESCOLHA);

        $this->useCase->executar($this->input(999));
    }

    #[TestDox('Med: alvo com a conta desativada é recusado')]
    public function testRecusaAlvoInativo(): void
    {
        $alvo = $this->usuario([], ativo: false);
        $this->encontrar($alvo, $this->vinculo($alvo, $this->escritorio));
        $this->esperarRecusa(OperacaoDeMasterRecusada::RECUSA_CONTA_DESATIVADA);

        $this->useCase->executar($this->input(42));
    }

    #[TestDox('Med: alvo que já é Master Med é recusado')]
    public function testRecusaJaMasterMed(): void
    {
        $alvo = $this->usuario(['ROLE_MASTER_MED']);
        $this->encontrar($alvo, $this->vinculo($alvo, $this->escritorio));
        $this->esperarRecusa(OperacaoDeMasterRecusada::RECUSA_JA_MASTER_MED);

        $this->useCase->executar($this->input(42));
    }

    #[TestDox('Med: alvo que já é Master do BlueJus é recusado (ele já administra o Med) e os papéis dele não mudam')]
    public function testRecusaMasterDoBlueJus(): void
    {
        $alvo = $this->usuario(['ROLE_SUPER_ADMIN']);
        $this->encontrar($alvo, $this->vinculo($alvo, $this->escritorio));
        $this->esperarRecusa(OperacaoDeMasterRecusada::RECUSA_JA_ADMINISTRA_O_MED);

        try {
            $this->useCase->executar($this->input(42));
        } finally {
            self::assertSame(['ROLE_SUPER_ADMIN'], RegraDosMasters::papeisGravados($alvo));
        }
    }

    #[TestDox('Med: alvo sem vínculo ativo NESTE escritório é recusado')]
    public function testRecusaAlvoDeOutroEscritorio(): void
    {
        $alvo = $this->usuario([]);
        $this->encontrar($alvo, null);
        $this->esperarRecusa(OperacaoDeMasterRecusada::RECUSA_SO_USUARIO_ATIVO);

        $this->useCase->executar($this->input(42));
    }

    #[TestDox('Med: vínculo devolvido de outro escritório é recusado (o repositório não é a única barreira)')]
    public function testRecusaVinculoDeOutroEscritorio(): void
    {
        $alvo = $this->usuario([]);
        $this->encontrar($alvo, $this->vinculo($alvo, new Tenant()));
        $this->esperarRecusa(OperacaoDeMasterRecusada::RECUSA_SO_USUARIO_ATIVO);

        $this->useCase->executar($this->input(42));
    }

    #[TestDox('Med: vínculo inativo é recusado')]
    public function testRecusaVinculoInativo(): void
    {
        $alvo = $this->usuario([]);
        $vinculo = $this->vinculo($alvo, $this->escritorio);
        (new \ReflectionProperty(UserTenant::class, 'isActive'))->setValue($vinculo, false);
        $this->encontrar($alvo, $vinculo);
        $this->esperarRecusa(OperacaoDeMasterRecusada::RECUSA_SO_USUARIO_ATIVO);

        $this->useCase->executar($this->input(42));
    }

    #[TestDox('BlueJus (o padrão): quem já é Master Med vira Master secundário e o ROLE_MASTER_MED fica')]
    public function testBlueJusPromoveMasterMed(): void
    {
        $alvo = $this->usuario(['ROLE_MASTER_MED']);
        $this->encontrar($alvo, $this->vinculo($alvo, $this->escritorio));
        $this->userRepository->expects($this->once())->method('salvar');

        $this->useCase->executar(new PromoverMasterInput($this->primario, $this->escritorio, 42));

        self::assertSame(['ROLE_MASTER_MED', 'ROLE_SUPER_ADMIN'], RegraDosMasters::papeisGravados($alvo));
    }

    #[TestDox('o padrão do DTO é o BlueJus: o POST sem produto faz o que fazia')]
    public function testPadraoEhBlueJus(): void
    {
        self::assertSame(ProdutoDoMaster::BlueJus, (new PromoverMasterInput($this->primario, $this->escritorio, 42))->produto);
    }

    private function input(int $alvoId): PromoverMasterInput
    {
        return new PromoverMasterInput($this->primario, $this->escritorio, $alvoId, ProdutoDoMaster::Med);
    }

    private function esperarRecusa(string $recusa): void
    {
        $this->userRepository->expects($this->never())->method('salvar');
        $this->expectException(OperacaoDeMasterRecusada::class);
        $this->expectExceptionMessage($recusa);
    }

    private function encontrar(User $alvo, ?UserTenant $vinculo): void
    {
        $this->userRepository->method('find')->with(42)->willReturn($alvo);
        $this->userTenantRepository->method('findAtivoPorUserETenant')->with($alvo, $this->escritorio)->willReturn($vinculo);
    }

    /** @param list<string> $papeis */
    private function usuario(array $papeis, bool $ativo = true): User
    {
        $user = new User();
        $user->setEmail(uniqid('master_med_') . '@test.com');
        $user->setFullName('Alvo');
        $user->setRoles($papeis);
        $user->setIsActive($ativo);

        return $user;
    }

    private function vinculo(User $alvo, Tenant $tenant, bool $sistema = false): UserTenant
    {
        $perfil = (new TenantRole())->setTenant($tenant)->setName($sistema ? 'Administrador do Escritório' : 'Advogado (a)')->setIsSystem($sistema);

        return (new UserTenant($alvo, $tenant))->setTenantRole($perfil);
    }
}
