<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Entity\Auth\User;
use App\Whatsapp\DTO\EscritorioNaLiberacaoDoWhatsappOutput;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;
use App\Whatsapp\UseCase\ObterLiberacoesDoWhatsappUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/** A grade "Liberação por escritório" da aba "Whatsapp" do Master (docs/specs/whatsapp-api-oficial-1812.md, A17). */
#[CoversClass(ObterLiberacoesDoWhatsappUseCase::class)]
#[CoversClass(EscritorioNaLiberacaoDoWhatsappOutput::class)]
final class ObterLiberacoesDoWhatsappUseCaseTest extends TestCase
{
    #[TestDox('uma linha por escritório ativo, na ordem do repositório, com o id, o nome e se está liberado')]
    public function testMontaAGrade(): void
    {
        $configuracoes = $this->createStub(ConfiguracaoDoWhatsappRepository::class);
        $configuracoes->method('listarEscritoriosParaOMaster')->willReturn([
            ['tenant_id' => 3, 'nome' => 'Alfa Advogados', 'liberado' => true],
            ['tenant_id' => 9, 'nome' => 'Beta Advocacia', 'liberado' => false],
        ]);

        $grade = (new ObterLiberacoesDoWhatsappUseCase($configuracoes))->executar((new User())->setRoles(['ROLE_SUPER_ADMIN']));

        self::assertCount(2, $grade);
        self::assertContainsOnlyInstancesOf(EscritorioNaLiberacaoDoWhatsappOutput::class, $grade);
        self::assertSame([3, 'Alfa Advogados', true], [$grade[0]->tenantId, $grade[0]->nome, $grade[0]->liberado]);
        self::assertSame([9, 'Beta Advocacia', false], [$grade[1]->tenantId, $grade[1]->nome, $grade[1]->liberado]);
    }

    #[TestDox('nenhum escritório ativo: grade vazia')]
    public function testSemEscritorios(): void
    {
        $configuracoes = $this->createStub(ConfiguracaoDoWhatsappRepository::class);
        $configuracoes->method('listarEscritoriosParaOMaster')->willReturn([]);

        self::assertSame([], (new ObterLiberacoesDoWhatsappUseCase($configuracoes))->executar((new User())->setRoles(['ROLE_SUPER_ADMIN'])));
    }

    #[TestDox('quem não é Master: AccessDenied sem consultar os escritórios')]
    public function testNaoMaster(): void
    {
        $configuracoes = $this->createMock(ConfiguracaoDoWhatsappRepository::class);
        $configuracoes->expects($this->never())->method('listarEscritoriosParaOMaster');

        $this->expectException(AccessDeniedException::class);
        (new ObterLiberacoesDoWhatsappUseCase($configuracoes))->executar((new User())->setRoles(['ROLE_USER']));
    }
}
