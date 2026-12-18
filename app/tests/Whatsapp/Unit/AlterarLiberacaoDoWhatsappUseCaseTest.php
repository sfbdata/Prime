<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Repository\TenantRepository;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Entity\RespostaRapidaDoWhatsapp;
use App\Whatsapp\Exception\EscritorioNaoEncontradoException;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;
use App\Whatsapp\Repository\RespostaRapidaDoWhatsappRepository;
use App\Whatsapp\Service\RespostasRapidasPadrao;
use App\Whatsapp\UseCase\AlterarLiberacaoDoWhatsappUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * WhatsApp (docs/specs/whatsapp-api-oficial-1812.md, A17): o Master libera ou bloqueia o WhatsApp de um escritório.
 * Mock só do repositório da configuração e do de escritórios; o escopo de auditoria é o objeto real.
 */
#[CoversClass(AlterarLiberacaoDoWhatsappUseCase::class)]
#[CoversClass(EscritorioNaoEncontradoException::class)]
#[CoversClass(RespostasRapidasPadrao::class)]
final class AlterarLiberacaoDoWhatsappUseCaseTest extends TestCase
{
    private const ID_DO_ESCRITORIO = 7;

    private TenantRepository&MockObject $tenants;
    private ConfiguracaoDoWhatsappRepository&MockObject $configuracoes;
    private RespostaRapidaDoWhatsappRepository&MockObject $respostas;
    private EscopoDeAuditoriaDePlataforma $escopo;
    private Tenant $tenant;
    private User $master;

    protected function setUp(): void
    {
        $this->tenant = new Tenant();
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($this->tenant, self::ID_DO_ESCRITORIO);
        $this->tenants = $this->createMock(TenantRepository::class);
        $this->tenants->method('find')->willReturnCallback(fn (mixed $id): ?Tenant => $id === self::ID_DO_ESCRITORIO ? $this->tenant : null);
        $this->configuracoes = $this->createMock(ConfiguracaoDoWhatsappRepository::class);
        $this->respostas = $this->createMock(RespostaRapidaDoWhatsappRepository::class);
        $this->escopo = new EscopoDeAuditoriaDePlataforma();
        $this->master = (new User())->setRoles(['ROLE_SUPER_ADMIN']);
    }

    private function sut(): AlterarLiberacaoDoWhatsappUseCase
    {
        return new AlterarLiberacaoDoWhatsappUseCase($this->tenants, $this->configuracoes, $this->escopo, new RespostasRapidasPadrao($this->respostas, new MockClock()));
    }

    #[TestDox('escritório sem configuração: ela nasce aqui, liberada, e é gravada no escopo de auditoria do escritório alterado')]
    public function testCriaAConfiguracaoLiberada(): void
    {
        $this->configuracoes->method('doEscritorioParaOMaster')->with($this->tenant)->willReturn(null);
        $salva = null;
        $contaDoEscopo = null;
        $this->configuracoes->expects($this->once())->method('salvar')->willReturnCallback(function (ConfiguracaoDoWhatsapp $c, bool $flush) use (&$salva, &$contaDoEscopo): void {
            self::assertTrue($flush);
            $salva = $c;
            $contaDoEscopo = $this->escopo->estaLigado() ? $this->escopo->contaAlvo() : 'fora do escopo';
        });

        $semeadas = [];
        $this->respostas->expects($this->exactly(5))->method('salvar')->willReturnCallback(static function (RespostaRapidaDoWhatsapp $r) use (&$semeadas): void {
            $semeadas[] = $r->getAtalho();
        });

        $this->sut()->executar(self::ID_DO_ESCRITORIO, true, $this->master);

        self::assertSame(['/documentos', '/recebido', '/andamento', '/reuniao', '/bemvindo'], $semeadas, 'as cinco do desenho, na ordem, quando a configuração nasce');
        self::assertInstanceOf(ConfiguracaoDoWhatsapp::class, $salva);
        self::assertSame($this->tenant, $salva->getTenant());
        self::assertTrue($salva->isLiberadoPeloMaster());
        self::assertSame(self::ID_DO_ESCRITORIO, $contaDoEscopo, 'o audit_log cai no escritório alterado, não no da sessão do Master');
        self::assertFalse($this->escopo->estaLigado(), 'o escopo fecha depois de gravar');
    }

    #[TestDox('configuração existente liberada: bloquear grava a mesma linha, sem criar outra nem semear as respostas de novo')]
    public function testBloqueiaAExistente(): void
    {
        $existente = new ConfiguracaoDoWhatsapp($this->tenant);
        $existente->liberarPeloMaster();
        $this->configuracoes->method('doEscritorioParaOMaster')->with($this->tenant)->willReturn($existente);
        $this->configuracoes->expects($this->once())->method('salvar')->with($existente, true);
        $this->respostas->expects($this->never())->method('salvar');

        $this->sut()->executar(self::ID_DO_ESCRITORIO, false, $this->master);

        self::assertFalse($existente->isLiberadoPeloMaster());
    }

    #[TestDox('escritório inexistente, com id inválido, suspenso ou excluído: EscritorioNaoEncontrado e nada é gravado')]
    public function testEscritorioInvalido(): void
    {
        $this->configuracoes->expects($this->never())->method('salvar');
        $casos = [
            [99, static fn (): null => null],
            [0, static fn (): null => null],
            [self::ID_DO_ESCRITORIO, fn () => $this->tenant->setIsActive(false)],
            [self::ID_DO_ESCRITORIO, fn () => $this->tenant->setIsActive(true)->setExcluidoEm(new \DateTimeImmutable())],
        ];
        foreach ($casos as [$id, $preparar]) {
            $preparar();
            try {
                $this->sut()->executar($id, true, $this->master);
                self::fail('deveria recusar o escritório ' . $id);
            } catch (EscritorioNaoEncontradoException $e) {
                self::assertSame($id, $e->tenantId);
                self::assertSame('Escritório não encontrado.', $e->getMessage());
            }
        }
    }

    #[TestDox('quem não é Master: AccessDenied antes de procurar o escritório')]
    public function testNaoMaster(): void
    {
        $this->tenants->expects($this->never())->method('find');
        $this->configuracoes->expects($this->never())->method('salvar');

        $this->expectException(AccessDeniedException::class);
        $this->sut()->executar(self::ID_DO_ESCRITORIO, true, (new User())->setRoles(['ROLE_USER', 'ROLE_MASTER_PRIMARIO']));
    }
}
