<?php

declare(strict_types=1);

namespace App\Tests\Auth\Unit;

use App\Auth\Repository\RedefinicaoSenhaRepository;
use App\Auth\Service\ForcaDaSenha;
use App\Auth\Service\RedefinicaoSenhaMailerInterface;
use App\Auth\UseCase\AlterarSenhaUseCase;
use App\Auth\UseCase\TrocarSenhaPelaFichaUseCase;
use App\Entity\Audit\AuditLog;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Repository\AuditLogRepository;
use App\Tenant\Service\HistoricoDaFicha;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

#[CoversClass(TrocarSenhaPelaFichaUseCase::class)]
final class TrocarSenhaPelaFichaUseCaseTest extends TestCase
{
    private UserPasswordHasherInterface&MockObject $hasher;
    private AuditLogRepository&MockObject $auditoria;
    private RedefinicaoSenhaRepository&MockObject $redefinicoes;
    private RedefinicaoSenhaMailerInterface&MockObject $mailer;
    private LoggerInterface&MockObject $logger;
    private RateLimiterFactory $limitador;
    private TrocarSenhaPelaFichaUseCase $useCase;

    protected function setUp(): void
    {
        $this->hasher    = $this->createMock(UserPasswordHasherInterface::class);
        $this->auditoria = $this->createMock(AuditLogRepository::class);
        $this->redefinicoes = $this->createMock(RedefinicaoSenhaRepository::class);
        $this->mailer = $this->createMock(RedefinicaoSenhaMailerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->limitador = new RateLimiterFactory(
            ['id' => 'perfil_senha_atual', 'policy' => 'sliding_window', 'limit' => 5, 'interval' => '15 minutes'],
            new InMemoryStorage(),
        );
        $this->useCase = new TrocarSenhaPelaFichaUseCase($this->hasher, $this->limitador, new HistoricoDaFicha($this->auditoria, new RequestStack()), $this->redefinicoes, $this->mailer, $this->logger);
    }

    /** @return iterable<string, array{string}> */
    public static function senhasRecusadas(): iterable
    {
        yield 'curta' => ['Ab1#'];
        yield 'só letras minúsculas' => ['abcdefghij'];
        yield 'maior que o limite do hash' => [str_repeat('Ab1#', 1025)];
    }

    #[DataProvider('senhasRecusadas')]
    #[TestDox('A senha fora da régua é recusada, para a própria pessoa e para um colega')]
    public function testReguaDaSenha(string $senha): void
    {
        $gestor = $this->usuario(1);
        $this->hasher->method('isPasswordValid')->willReturn(true);

        foreach ([$gestor, $this->usuario(2)] as $alvo) {
            self::assertSame(ForcaDaSenha::ERRO, $this->recusa($gestor, $alvo, $senha, 'atual'));
        }
    }

    #[TestDox('A senha de um colega não pede senha atual')]
    public function testColegaNaoPedeSenhaAtual(): void
    {
        $this->hasher->expects(self::never())->method('isPasswordValid');

        self::assertNull($this->recusa($this->usuario(1), $this->usuario(2), 'SenhaNova#2026', ''));
    }

    #[TestDox('A própria senha só troca com a senha atual certa')]
    public function testPropriaSenhaPedeAAtual(): void
    {
        $eu = $this->usuario(1);
        $this->hasher->method('isPasswordValid')->willReturnCallback(static fn (User $u, string $senha): bool => $senha === 'certa');

        self::assertSame('Senha atual incorreta.', $this->recusa($eu, $this->usuario(1), 'SenhaNova#2026', ''));
        self::assertNull($this->recusa($eu, $this->usuario(1), 'SenhaNova#2026', 'certa'));
    }

    #[TestDox('A própria senha nova precisa ser diferente da atual')]
    public function testPropriaSenhaIgualAAtual(): void
    {
        $this->hasher->method('isPasswordValid')->willReturn(true);

        self::assertSame(TrocarSenhaPelaFichaUseCase::SENHA_IGUAL_A_ATUAL, $this->recusa($this->usuario(1), $this->usuario(1), 'SenhaNova#2026', 'SenhaNova#2026'));
    }

    #[TestDox('Com as tentativas esgotadas, a senha atual nem é conferida')]
    public function testLimiteDeTentativas(): void
    {
        $eu = $this->usuario(1);
        $this->limitador->create('1')->consume(5);
        $this->hasher->expects(self::never())->method('isPasswordValid');

        self::assertSame(AlterarSenhaUseCase::MUITAS_TENTATIVAS, $this->recusa($eu, $eu, 'SenhaNova#2026', 'certa'));
    }

    #[TestDox('A troca grava o hash e registra quem trocou a senha de quem, sem a senha')]
    public function testTrocaRegistraNaTrilha(): void
    {
        $alvo   = $this->usuario(2);
        $tenant = new Tenant();
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($tenant, 9);
        $this->hasher->method('hashPassword')->willReturn('HASH_NOVO');
        $this->auditoria->expects(self::once())->method('registrar')->with(self::callback(
            static fn (AuditLog $l): bool => $l->getAction() === 'senha'
                && $l->getEntityClass() === User::class
                && $l->getEntityId() === '2'
                && $l->getActorUserId() === 1
                && $l->getTenantId() === 9
                && $l->getChanges() === ['diff' => ['changes' => ['password' => []]]],
        ));

        $this->redefinicoes->expects(self::once())->method('invalidarPendentesDoUsuario')->with($alvo);

        $this->useCase->executar($this->usuario(1), $alvo, $tenant, 'SenhaNova#2026');

        self::assertSame('HASH_NOVO', $alvo->getPassword());
    }

    #[TestDox('A dona da conta é avisada só quando outra pessoa trocou a senha; erro de envio vai para o log')]
    public function testAvisoADonaDaConta(): void
    {
        $alvo   = $this->usuario(2);
        $tenant = (new Tenant())->setName('Silva Advogados');
        $this->mailer->expects(self::once())->method('avisarSenhaAlterada')->with($alvo, 'Silva Advogados')
            ->willThrowException(new \RuntimeException('sem transporte'));
        $this->logger->expects(self::once())->method('error');

        $this->useCase->avisar($alvo, $this->usuario(2), $tenant);
        $this->useCase->avisar($this->usuario(1), $alvo, $tenant);
    }

    private function recusa(User $ator, User $alvo, string $nova, string $atual): ?string
    {
        try {
            $this->useCase->conferir($ator, $alvo, $nova, $atual);
        } catch (\DomainException $e) {
            return $e->getMessage();
        }

        return null;
    }

    private function usuario(int $id): User
    {
        $user = (new User())->setEmail("pessoa{$id}@adv.com");
        $user->setPassword('HASH_ANTIGO');
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }
}
