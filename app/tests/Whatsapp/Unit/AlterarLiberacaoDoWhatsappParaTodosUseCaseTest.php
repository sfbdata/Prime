<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Repository\TenantRepository;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;
use App\Whatsapp\Repository\RespostaRapidaDoWhatsappRepository;
use App\Whatsapp\Service\RespostasRapidasPadrao;
use App\Whatsapp\UseCase\AlterarLiberacaoDoWhatsappParaTodosUseCase;
use App\Whatsapp\UseCase\AlterarLiberacaoDoWhatsappUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * "Liberar todos" e "Bloquear todos" da aba "WhatsApp" do Master (docs/specs/whatsapp-api-oficial-1812.md, A17).
 * Mock só dos repositórios; o UseCase de um escritório e o escopo de auditoria são os objetos reais.
 */
#[CoversClass(AlterarLiberacaoDoWhatsappParaTodosUseCase::class)]
final class AlterarLiberacaoDoWhatsappParaTodosUseCaseTest extends TestCase
{
    private TenantRepository&MockObject $tenants;
    private ConfiguracaoDoWhatsappRepository&MockObject $configuracoes;
    private RespostaRapidaDoWhatsappRepository&MockObject $respostas;

    protected function setUp(): void
    {
        $this->tenants = $this->createMock(TenantRepository::class);
        $this->configuracoes = $this->createMock(ConfiguracaoDoWhatsappRepository::class);
        $this->respostas = $this->createMock(RespostaRapidaDoWhatsappRepository::class);
    }

    private function sut(): AlterarLiberacaoDoWhatsappParaTodosUseCase
    {
        $porEscritorio = new AlterarLiberacaoDoWhatsappUseCase($this->tenants, $this->configuracoes, new EscopoDeAuditoriaDePlataforma(), new RespostasRapidasPadrao($this->respostas, new MockClock()));

        return new AlterarLiberacaoDoWhatsappParaTodosUseCase($this->configuracoes, $porEscritorio);
    }

    private function tenant(int $id, bool $ativo = true): Tenant
    {
        $tenant = new Tenant();
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($tenant, $id);
        $tenant->setIsActive($ativo);

        return $tenant;
    }

    #[TestDox('só muda quem está no estado oposto; quem foi suspenso no meio do laço é pulado e não conta; cada configuração nova nasce com as cinco respostas padrão')]
    public function testSoMudaOsDiferentes(): void
    {
        $this->configuracoes->method('listarEscritoriosParaOMaster')->willReturn([
            ['tenant_id' => 1, 'nome' => 'A', 'liberado' => true],
            ['tenant_id' => 2, 'nome' => 'B', 'liberado' => false],
            ['tenant_id' => 3, 'nome' => 'C', 'liberado' => false],
            ['tenant_id' => 4, 'nome' => 'D', 'liberado' => false],
        ]);
        $tenants = [2 => $this->tenant(2), 3 => $this->tenant(3, false), 4 => $this->tenant(4)];
        $this->tenants->method('find')->willReturnCallback(static fn (mixed $id): ?Tenant => $tenants[$id] ?? null);
        $this->configuracoes->method('doEscritorioParaOMaster')->willReturn(null);
        $salvas = [];
        $this->configuracoes->method('salvar')->willReturnCallback(static function (ConfiguracaoDoWhatsapp $c) use (&$salvas): void {
            $salvas[(int) $c->getTenant()->getId()] = $c->isLiberadoPeloMaster();
        });

        $this->respostas->expects($this->exactly(10))->method('salvar');

        $alterados = $this->sut()->executar(true, (new User())->setRoles(['ROLE_SUPER_ADMIN']));

        self::assertSame(2, $alterados);
        self::assertSame([2 => true, 4 => true], $salvas);
    }

    #[TestDox('quem não é Master: AccessDenied sem consultar os escritórios')]
    public function testNaoMaster(): void
    {
        $this->configuracoes->expects($this->never())->method('listarEscritoriosParaOMaster');

        $this->expectException(AccessDeniedException::class);
        $this->sut()->executar(true, (new User())->setRoles(['ROLE_USER']));
    }
}
