<?php

declare(strict_types=1);

namespace App\Tests\Voto\Unit;

use App\Entity\Audit\AuditLog;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\OpcaoDaPauta;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\PesoDoVoto;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\ParticipacaoNaPautaRepository;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\LeitorDaListaDeUnidades;
use App\Voto\Service\SerializacaoDaConfiguracao;
use App\Voto\UseCase\CorrigirContatoDaUnidadeUseCase;
use App\Voto\UseCase\RegistrarAuditoriaDaCorrecaoDaUnidadeUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Translation\IdentityTranslator;

/** Corrigir o contato da unidade com a votação aberta: só 4 campos, trava de quem já votou, trilha sem dado pessoal. */
#[CoversClass(CorrigirContatoDaUnidadeUseCase::class)]
#[CoversClass(RegistrarAuditoriaDaCorrecaoDaUnidadeUseCase::class)]
final class CorrigirContatoDaUnidadeUseCaseTest extends TestCase
{
    private const CAMPOS = ['responsavel' => 'Maria Nova', 'email' => 'nova@exemplo.com', 'telefone' => '(11) 98888-7777', 'cpf' => '529.982.247-25'];

    private Tenant $tenant;
    private User $ator;
    private Assembleia $assembleia;
    private PautaDaAssembleia $pauta;
    private UnidadeDaAssembleia $unidade;

    /** @var list<object> */
    private array $persistidos = [];

    protected function setUp(): void
    {
        $this->tenant = new Tenant();
        $this->ator = (new User())->setEmail('gestora@exemplo.com');
        $this->assembleia = new Assembleia($this->tenant, 'AGO 2026', PesoDoVoto::Unidade, 'Gestora');
        $this->pauta = new PautaDaAssembleia($this->assembleia, 1, 'Contas');
        new OpcaoDaPauta($this->pauta, 1, 'Sim');
        new OpcaoDaPauta($this->pauta, 2, 'Não');
        new OpcaoDaPauta($this->pauta, 0, 'Abstenção', true);
        $this->unidade = new UnidadeDaAssembleia($this->assembleia, '101', 'semente-antiga', 'hash-antigo', 'A', null, '0.250000', 'Maria Antiga', 'antiga@exemplo.com', '11911112222');
        $this->unidade->registrarEnvioDoLink(new \DateTimeImmutable('2026-12-15 08:00:00'));
        $this->assembleia->publicar();
        $this->pauta->abrir('Mesa', 1, null);
    }

    #[TestDox('Votação aberta: corrige os 4 campos, mantém link, hora do envio, hash da lista e o resto do cadastro')]
    public function testCorrige(): void
    {
        $this->assembleia->travarLista();
        $hashAntes = $this->assembleia->getHashDaLista();

        $this->caso(salvar: true)->executar($this->tenant, 7, 5, self::CAMPOS, $this->ator);

        self::assertSame('Maria Nova', $this->unidade->getResponsavel());
        self::assertSame('nova@exemplo.com', $this->unidade->getEmail());
        self::assertSame('11988887777', $this->unidade->getTelefone());
        self::assertSame('52998224725', $this->unidade->getCpf());
        self::assertSame('semente-antiga', $this->unidade->getSemente(), 'o link não muda');
        self::assertSame('hash-antigo', $this->unidade->getTokenHash());
        self::assertSame('2026-12-15 08:00:00', $this->unidade->getLinkEnviadoEm()?->format('Y-m-d H:i:s'), 'a hora do envio não some');
        self::assertSame('101', $this->unidade->getIdentificacao());
        self::assertSame('A', $this->unidade->getBloco());
        self::assertSame('0.250000', $this->unidade->getFracao());
        self::assertTrue($this->unidade->isApta());
        self::assertSame($hashAntes, Assembleia::hashDasUnidades($this->assembleia->getUnidades()->toArray()), 'o hash conferível não muda');
        self::assertSame($hashAntes, $this->assembleia->getHashDaLista());
    }

    #[TestDox('A trilha leva quem, a assembleia e os NOMES dos campos que mudaram, nunca os valores')]
    public function testTrilhaSemDadoPessoal(): void
    {
        $this->caso(salvar: true)->executar($this->tenant, 7, 5, [...self::CAMPOS, 'telefone' => '11911112222'], $this->ator);

        self::assertCount(1, $this->persistidos);
        $log = $this->persistidos[0];
        self::assertInstanceOf(AuditLog::class, $log);
        self::assertSame('voto_corri', $log->getAction());
        self::assertSame('gestora@exemplo.com', $log->getActorEmail());
        $mudancas = $log->getChanges();
        self::assertSame(['responsavel', 'email', 'cpf'], $mudancas['campos']);
        $texto = json_encode($mudancas, \JSON_UNESCAPED_UNICODE);
        foreach (['Maria', 'exemplo.com', '1191111', '52998224725', '529.982'] as $dado) {
            self::assertStringNotContainsString($dado, (string) $texto);
        }
    }

    #[TestDox('Nada mudou: não grava, não registra trilha e não recusa')]
    public function testSemMudanca(): void
    {
        $this->caso(salvar: false)->executar($this->tenant, 7, 5, ['responsavel' => 'Maria Antiga', 'email' => 'antiga@exemplo.com', 'telefone' => '11911112222', 'cpf' => ''], $this->ator);

        self::assertSame([], $this->persistidos);
    }

    #[TestDox('Dados inválidos (e-mail, CPF) são recusados sem gravar')]
    public function testInvalidos(): void
    {
        foreach ([['email' => 'sem-arroba'], ['cpf' => '529.982.247-26']] as $troca) {
            try {
                $this->caso(salvar: false)->executar($this->tenant, 7, 5, [...self::CAMPOS, ...$troca], $this->ator);
                self::fail('devia recusar');
            } catch (OperacaoInvalidaNaAssembleiaException) {
                self::assertSame('Maria Antiga', $this->unidade->getResponsavel());
            }
        }
        self::assertSame([], $this->persistidos);
    }

    #[TestDox('Unidade que já votou: responsável e CPF não mudam; e-mail e telefone mudam')]
    public function testJaVotou(): void
    {
        foreach ([['responsavel' => 'Outro Nome'], ['cpf' => '529.982.247-25']] as $troca) {
            try {
                $this->caso(salvar: false, jaVotou: true)->executar($this->tenant, 7, 5, [...self::CAMPOS, ...$troca], $this->ator);
                self::fail('devia recusar');
            } catch (OperacaoInvalidaNaAssembleiaException $e) {
                self::assertSame('voto.assembleia.gestor.unidades.corrigir.ja_votou', $e->getMessage());
            }
        }
        self::assertSame('Maria Antiga', $this->unidade->getResponsavel());
        self::assertNull($this->unidade->getCpf());

        $this->caso(salvar: true, jaVotou: true)->executar($this->tenant, 7, 5, ['responsavel' => 'Maria Antiga', 'email' => 'novo@exemplo.com', 'telefone' => '(11) 97777-6666', 'cpf' => ''], $this->ator);
        self::assertSame('novo@exemplo.com', $this->unidade->getEmail());
        self::assertSame('11977776666', $this->unidade->getTelefone());
        self::assertSame('Maria Antiga', $this->unidade->getResponsavel());
    }

    #[TestDox('Antes da abertura: recusa (o caminho é a edição completa)')]
    public function testAntesDaAbertura(): void
    {
        $assembleia = new Assembleia($this->tenant, 'Outra', PesoDoVoto::Unidade, 'Gestora');
        $unidade = new UnidadeDaAssembleia($assembleia, '1', 's', 'h');

        $this->expectException(OperacaoInvalidaNaAssembleiaException::class);
        $this->caso(salvar: false, assembleia: $assembleia, unidade: $unidade)->executar($this->tenant, 7, 5, self::CAMPOS, $this->ator);
    }

    #[TestDox('Assembleia encerrada: recusa sem gravar')]
    public function testEncerrada(): void
    {
        $this->pauta->encerrar('Mesa', 'Encerrada pela mesa');

        $this->expectException(OperacaoInvalidaNaAssembleiaException::class);
        $this->expectExceptionMessage('voto.assembleia.gestor.unidades.corrigir.encerrada');
        $this->caso(salvar: false)->executar($this->tenant, 7, 5, self::CAMPOS, $this->ator);
    }

    #[TestDox('Unidade ou assembleia de outro escritório: não encontrada')]
    public function testOutroEscritorio(): void
    {
        $assembleias = $this->createMock(AssembleiaRepository::class);
        $assembleias->method('buscarDoEscritorio')->willReturn(null);

        $this->expectException(AssembleiaNaoEncontradaException::class);
        $this->montar($assembleias, $this->createMock(UnidadeDaAssembleiaRepository::class), $this->createMock(ParticipacaoNaPautaRepository::class))
            ->executar($this->tenant, 7, 5, self::CAMPOS, $this->ator);
    }

    private function caso(bool $salvar, bool $jaVotou = false, ?Assembleia $assembleia = null, ?UnidadeDaAssembleia $unidade = null): CorrigirContatoDaUnidadeUseCase
    {
        $assembleia ??= $this->assembleia;
        $unidade ??= $this->unidade;
        $assembleias = $this->createMock(AssembleiaRepository::class);
        $assembleias->method('buscarDoEscritorio')->with(7, $this->tenant)->willReturn($assembleia);
        $unidades = $this->createMock(UnidadeDaAssembleiaRepository::class);
        $unidades->method('buscarDaAssembleia')->with(5, $assembleia)->willReturn($unidade);
        $unidades->expects($salvar ? self::once() : self::never())->method('salvar');
        $participacoes = $this->createMock(ParticipacaoNaPautaRepository::class);
        $participacoes->method('unidadeJaParticipou')->willReturn($jaVotou);

        return $this->montar($assembleias, $unidades, $participacoes);
    }

    private function montar(AssembleiaRepository $assembleias, UnidadeDaAssembleiaRepository $unidades, ParticipacaoNaPautaRepository $participacoes): CorrigirContatoDaUnidadeUseCase
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(function (object $o): void {
            $this->persistidos[] = $o;
        });

        return new CorrigirContatoDaUnidadeUseCase(
            $assembleias,
            $unidades,
            $participacoes,
            new LeitorDaListaDeUnidades(),
            new SerializacaoDaConfiguracao(new LockFactory(new InMemoryStore())),
            new RegistrarAuditoriaDaCorrecaoDaUnidadeUseCase($em),
            new IdentityTranslator(),
        );
    }
}
