<?php

declare(strict_types=1);

namespace App\Tests\Profile\Unit;

use App\Entity\Audit\AuditLog;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Profile\DTO\DadosPessoaisInput;
use App\Profile\Entity\UserProfile;
use App\Profile\Repository\UserProfileRepository;
use App\Profile\Repository\VinculoNoEscritorioRepository;
use App\Profile\UseCase\AtualizarDadosPessoaisUseCase;
use App\Profile\UseCase\EditarDadosPessoaisPelaFichaUseCase;
use App\Repository\AuditLogRepository;
use App\Tenant\Service\HistoricoDaFicha;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;

#[CoversClass(EditarDadosPessoaisPelaFichaUseCase::class)]
final class EditarDadosPessoaisPelaFichaUseCaseTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, list<string>}> */
    public static function edicoes(): iterable
    {
        yield 'nada mudou' => ['529.982.247-25', '1990-06-20', '123', []];
        yield 'só a pontuação do CPF' => ['52998224725', '1990-06-20', ' 123 ', []];
        yield 'CPF, nascimento e CTPS' => ['111.444.777-35', '1991-06-20', '', ['cpf', 'dataNascimento', 'ctps']];
    }

    /** @param list<string> $campos */
    #[DataProvider('edicoes')]
    #[TestDox('Só o que mudou de verdade vai para o histórico, e só o nome do campo')]
    public function testRegistraSoOQueMudou(string $cpf, string $nascimento, string $ctps, array $campos): void
    {
        $perfil = new UserProfile(new User());
        $perfil->setNomeCompleto('Maria Souza');
        $perfil->setCpf('529.982.247-25');
        $perfil->setDataNascimento(new \DateTime('1990-06-20'));
        $perfil->setCtps('123');

        $registros = [];
        $auditoria = $this->createStub(AuditLogRepository::class);
        $auditoria->method('registrar')->willReturnCallback(static function (AuditLog $l) use (&$registros): void {
            $registros[] = $l->getChanges();
        });
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('wrapInTransaction')->willReturnCallback(static fn (callable $acao): mixed => $acao($em));

        $input = new DadosPessoaisInput();
        [$input->nomeCompleto, $input->cpf, $input->dataNascimento, $input->ctps] = ['Maria Souza', $cpf, new \DateTime($nascimento), $ctps];
        (new EditarDadosPessoaisPelaFichaUseCase(
            new AtualizarDadosPessoaisUseCase($this->createStub(UserProfileRepository::class), $this->createStub(VinculoNoEscritorioRepository::class)),
            new HistoricoDaFicha($auditoria, new RequestStack()),
            $em,
        ))->executar(new User(), new Tenant(), $perfil, $input);

        self::assertSame($campos === [] ? [] : [['diff' => ['changes' => array_fill_keys($campos, [])]]], $registros);
    }
}
