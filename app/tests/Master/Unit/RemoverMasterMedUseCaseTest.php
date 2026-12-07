<?php

declare(strict_types=1);

namespace App\Tests\Master\Unit;

use App\Entity\Auth\User;
use App\Master\DTO\RemoverMasterInput;
use App\Master\Enum\ProdutoDoMaster;
use App\Master\Exception\OperacaoDeMasterRecusada;
use App\Master\Repository\ContasDoSistemaRepository;
use App\Master\Service\RegraDosMasters;
use App\Master\UseCase\RemoverMasterUseCase;
use App\Repository\UserRepository;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Remover o Master Med (spec docs/specs/master-med-perfil-e-casca.md §4c, P5): tira SÓ o ROLE_MASTER_MED; os papéis do
 * BlueJus (ROLE_SUPER_ADMIN, ROLE_MASTER_PRIMARIO) nunca saem por este caminho. Sem produto, o BlueJus de antes.
 */
#[CoversClass(RemoverMasterUseCase::class)]
#[CoversClass(ProdutoDoMaster::class)]
final class RemoverMasterMedUseCaseTest extends TestCase
{
    private UserRepository&MockObject $userRepository;
    private EscopoDeAuditoriaDePlataforma $escopo;
    private RemoverMasterUseCase $useCase;
    private User $primario;

    protected function setUp(): void
    {
        $this->userRepository = $this->createMock(UserRepository::class);
        $this->escopo   = new EscopoDeAuditoriaDePlataforma();
        $this->useCase  = new RemoverMasterUseCase($this->userRepository, new RegraDosMasters($this->createStub(ContasDoSistemaRepository::class)), $this->escopo);
        $this->primario = $this->usuario(['ROLE_SUPER_ADMIN', 'ROLE_MASTER_PRIMARIO']);
    }

    #[TestDox('Med: o Master primário remove um Master Med; só o ROLE_MASTER_MED sai, os outros papéis ficam, e grava sem escritório')]
    public function testRemoveMasterMed(): void
    {
        $alvo = $this->usuario(['ROLE_ALGUM', 'ROLE_MASTER_MED']);
        $this->userRepository->method('find')->with(7)->willReturn($alvo);
        $this->userRepository->expects($this->once())->method('salvar')->with($alvo, true)
            ->willReturnCallback(fn () => self::assertTrue($this->escopo->estaLigado(), 'grava dentro do escopo de plataforma (tenant_id nulo)'));

        $saida = $this->useCase->executar(new RemoverMasterInput($this->primario, 7, ProdutoDoMaster::Med));

        self::assertSame(['ROLE_ALGUM'], RegraDosMasters::papeisGravados($alvo));
        self::assertSame('Alvo', $saida->nome);
    }

    #[TestDox('Med: o Master primário que também é Master Med perde só o Med; ROLE_SUPER_ADMIN e ROLE_MASTER_PRIMARIO ficam')]
    public function testRemoveOMedDoProprioPrimario(): void
    {
        $primarioComMed = $this->usuario(['ROLE_SUPER_ADMIN', 'ROLE_MASTER_PRIMARIO', 'ROLE_MASTER_MED']);
        $this->userRepository->method('find')->with(1)->willReturn($primarioComMed);
        $this->userRepository->expects($this->once())->method('salvar');

        $this->useCase->executar(new RemoverMasterInput($primarioComMed, 1, ProdutoDoMaster::Med));

        self::assertSame(['ROLE_SUPER_ADMIN', 'ROLE_MASTER_PRIMARIO'], RegraDosMasters::papeisGravados($primarioComMed));
    }

    #[TestDox('Med: Master secundário com os dois papéis perde só o Med e continua Master do BlueJus')]
    public function testRemoveOMedDeMasterSecundario(): void
    {
        $alvo = $this->usuario(['ROLE_SUPER_ADMIN', 'ROLE_MASTER_MED']);
        $this->userRepository->method('find')->with(7)->willReturn($alvo);
        $this->userRepository->expects($this->once())->method('salvar');

        $this->useCase->executar(new RemoverMasterInput($this->primario, 7, ProdutoDoMaster::Med));

        self::assertSame(['ROLE_SUPER_ADMIN'], RegraDosMasters::papeisGravados($alvo));
    }

    #[TestDox('Med: Master secundário não remove ninguém')]
    public function testRecusaMasterSecundario(): void
    {
        $alvo = $this->usuario(['ROLE_MASTER_MED']);
        $this->userRepository->method('find')->willReturn($alvo);
        $this->esperarRecusa(OperacaoDeMasterRecusada::RECUSA_SO_PRIMARIO);

        try {
            $this->useCase->executar(new RemoverMasterInput($this->usuario(['ROLE_SUPER_ADMIN']), 7, ProdutoDoMaster::Med));
        } finally {
            self::assertSame(['ROLE_MASTER_MED'], RegraDosMasters::papeisGravados($alvo));
        }
    }

    #[TestDox('Med: quem só é Master Med não remove ninguém')]
    public function testRecusaMasterMedComoAtor(): void
    {
        $this->esperarRecusa(OperacaoDeMasterRecusada::RECUSA_SO_PRIMARIO);

        $this->useCase->executar(new RemoverMasterInput($this->usuario(['ROLE_MASTER_MED', 'ROLE_MASTER_PRIMARIO']), 7, ProdutoDoMaster::Med));
    }

    #[TestDox('Med: alvo inexistente é recusado')]
    public function testRecusaAlvoInexistente(): void
    {
        $this->userRepository->method('find')->willReturn(null);
        $this->esperarRecusa(OperacaoDeMasterRecusada::RECUSA_NAO_E_MASTER_MED);

        $this->useCase->executar(new RemoverMasterInput($this->primario, 999, ProdutoDoMaster::Med));
    }

    #[TestDox('Med: alvo que não é Master Med (só Master do BlueJus) é recusado e o ROLE_SUPER_ADMIN dele fica')]
    public function testRecusaAlvoQueNaoEhMasterMed(): void
    {
        $alvo = $this->usuario(['ROLE_SUPER_ADMIN']);
        $this->userRepository->method('find')->willReturn($alvo);
        $this->esperarRecusa(OperacaoDeMasterRecusada::RECUSA_NAO_E_MASTER_MED);

        try {
            $this->useCase->executar(new RemoverMasterInput($this->primario, 7, ProdutoDoMaster::Med));
        } finally {
            self::assertSame(['ROLE_SUPER_ADMIN'], RegraDosMasters::papeisGravados($alvo));
        }
    }

    #[TestDox('BlueJus (o padrão, POST sem produto): quem só é Master Med é recusado como "não é Master" e o Med fica')]
    public function testBlueJusRecusaQuemSoEhMasterMed(): void
    {
        $alvo = $this->usuario(['ROLE_MASTER_MED']);
        $this->userRepository->method('find')->willReturn($alvo);
        $this->esperarRecusa(OperacaoDeMasterRecusada::RECUSA_NAO_E_MASTER);

        try {
            $this->useCase->executar(new RemoverMasterInput($this->primario, 7));
        } finally {
            self::assertSame(['ROLE_MASTER_MED'], RegraDosMasters::papeisGravados($alvo));
        }
    }

    #[TestDox('BlueJus: remover o Master de quem tem os dois papéis deixa o Master Med (P5)')]
    public function testBlueJusDeixaOMed(): void
    {
        $alvo = $this->usuario(['ROLE_SUPER_ADMIN', 'ROLE_MASTER_MED']);
        $this->userRepository->method('find')->willReturn($alvo);
        $this->userRepository->expects($this->once())->method('salvar');

        $this->useCase->executar(new RemoverMasterInput($this->primario, 7));

        self::assertSame(['ROLE_MASTER_MED'], RegraDosMasters::papeisGravados($alvo));
    }

    #[TestDox('BlueJus: o primário continua sem poder ser removido, mesmo tendo também o Med')]
    public function testBlueJusRecusaOPrimarioComMed(): void
    {
        $primarioComMed = $this->usuario(['ROLE_SUPER_ADMIN', 'ROLE_MASTER_PRIMARIO', 'ROLE_MASTER_MED']);
        $this->userRepository->method('find')->willReturn($primarioComMed);
        $this->esperarRecusa(OperacaoDeMasterRecusada::RECUSA_EXCLUIR_PRIMARIO);

        $this->useCase->executar(new RemoverMasterInput($primarioComMed, 1));
    }

    #[TestDox('o produto define o único papel mexido: BlueJus, ROLE_SUPER_ADMIN; Med, ROLE_MASTER_MED; valor desconhecido não vira produto')]
    public function testPapelDoProduto(): void
    {
        self::assertSame(RegraDosMasters::PAPEL_MASTER, ProdutoDoMaster::BlueJus->papel());
        self::assertSame(RegraDosMasters::PAPEL_MASTER_MED, ProdutoDoMaster::Med->papel());
        self::assertSame(ProdutoDoMaster::BlueJus, ProdutoDoMaster::tryFrom('bluejus'));
        self::assertSame(ProdutoDoMaster::Med, ProdutoDoMaster::tryFrom('med'));
        foreach (['', 'MED', 'BlueJus', 'medico', 'ROLE_SUPER_ADMIN'] as $desconhecido) {
            self::assertNull(ProdutoDoMaster::tryFrom($desconhecido), $desconhecido);
        }
        self::assertSame(ProdutoDoMaster::BlueJus, (new RemoverMasterInput($this->primario, 7))->produto);
    }

    private function esperarRecusa(string $recusa): void
    {
        $this->userRepository->expects($this->never())->method('salvar');
        $this->expectException(OperacaoDeMasterRecusada::class);
        $this->expectExceptionMessage($recusa);
    }

    /** @param list<string> $papeis */
    private function usuario(array $papeis): User
    {
        $user = new User();
        $user->setEmail(uniqid('master_med_') . '@test.com');
        $user->setFullName('Alvo');
        $user->setRoles($papeis);
        $user->setIsActive(true);

        return $user;
    }
}
