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
use App\Voto\Service\HistoricoDoEnvioDeLinks;
use App\Voto\Service\LeitorDaListaDeUnidades;
use App\Voto\Service\SerializacaoDaConfiguracao;
use App\Voto\Service\TransacaoDoVoto;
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

    /** @var list<string> */
    private array $passos = [];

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

    #[TestDox('Votação aberta: corrige os 4 campos, mantém link, hash da lista e o resto do cadastro; o e-mail novo ainda não recebeu o link')]
    public function testCorrige(): void
    {
        $this->assembleia->travarLista();
        $hashAntes = $this->assembleia->getHashDaLista();

        self::assertTrue($this->caso(salvar: true)->executar($this->tenant, 7, 5, self::CAMPOS, $this->ator), 'a tela lembra do Reenviar');

        self::assertSame('Maria Nova', $this->unidade->getResponsavel());
        self::assertSame('nova@exemplo.com', $this->unidade->getEmail());
        self::assertSame('11988887777', $this->unidade->getTelefone());
        self::assertSame('52998224725', $this->unidade->getCpf());
        self::assertSame('semente-antiga', $this->unidade->getSemente(), 'o link não muda');
        self::assertSame('hash-antigo', $this->unidade->getTokenHash());
        self::assertNull($this->unidade->getLinkEnviadoEm(), 'o link foi para o endereço antigo');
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

        self::assertCount(2, $this->persistidos, 'a trilha da correção e o "e-mail trocado" do histórico do envio');
        $troca = $this->persistidos[1];
        self::assertInstanceOf(AuditLog::class, $troca);
        self::assertSame(['voto_envlk', 'email_trocado'], [$troca->getAction(), $troca->getChanges()['resultado']]);
        self::assertStringNotContainsString('exemplo.com', (string) json_encode($troca->getChanges()));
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

    #[TestDox('Corrigir com a votação aberta apaga a marca Corrigir do dado corrigido; campo vazio também resolve; inválido segue recusado')]
    public function testApagaAMarca(): void
    {
        $marca = new \ReflectionProperty(UnidadeDaAssembleia::class, 'marcaCorrigir');
        $marca->setValue($this->unidade, ['cpf' => '123', 'email' => 'ana@']);

        // Valor inválido: recusa, marca fica.
        try {
            $this->caso(salvar: false)->executar($this->tenant, 7, 5, [...self::CAMPOS, 'cpf' => '123'], $this->ator);
            self::fail('devia recusar');
        } catch (OperacaoInvalidaNaAssembleiaException) {
            self::assertSame(['cpf' => '123', 'email' => 'ana@'], $this->unidade->getMarcaCorrigir());
        }

        // Só o e-mail corrigido e o CPF deixado vazio: as duas marcas saem, a trilha leva só os nomes.
        $this->caso(salvar: true)->executar($this->tenant, 7, 5, ['responsavel' => 'Maria Antiga', 'email' => 'certo@exemplo.com', 'telefone' => '11911112222', 'cpf' => ''], $this->ator);

        self::assertSame([], $this->unidade->getMarcaCorrigir());
        self::assertFalse($this->unidade->precisaCorrigir());
        self::assertNull($this->unidade->getCpf());
        $log = $this->persistidos[0];
        self::assertInstanceOf(AuditLog::class, $log);
        self::assertSame(['email', 'cpf'], $log->getChanges()['campos']);
        self::assertStringNotContainsString('123', (string) json_encode($log->getChanges()));
    }

    #[TestDox('Unidade que já votou com CPF marcado: deixar o CPF vazio resolve a marca; digitar um CPF novo continua travado')]
    public function testJaVotouComMarca(): void
    {
        $marca = new \ReflectionProperty(UnidadeDaAssembleia::class, 'marcaCorrigir');
        $marca->setValue($this->unidade, ['cpf' => '123']);
        try {
            $this->caso(salvar: false, jaVotou: true)->executar($this->tenant, 7, 5, ['responsavel' => 'Maria Antiga', 'email' => 'antiga@exemplo.com', 'telefone' => '11911112222', 'cpf' => '529.982.247-25'], $this->ator);
            self::fail('devia recusar');
        } catch (OperacaoInvalidaNaAssembleiaException $e) {
            self::assertSame('voto.assembleia.gestor.unidades.corrigir.ja_votou_com_marca', $e->getMessage(), 'a mensagem diz que deixar o CPF vazio resolve');
        }

        $this->caso(salvar: true, jaVotou: true)->executar($this->tenant, 7, 5, ['responsavel' => 'Maria Antiga', 'email' => 'antiga@exemplo.com', 'telefone' => '11911112222', 'cpf' => ''], $this->ator);
        self::assertSame([], $this->unidade->getMarcaCorrigir());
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

    #[TestDox('Trava a linha da unidade DENTRO da transação e só então confere a participação (o voto trava a mesma linha antes de inserir)')]
    public function testTravaAntesDeConferir(): void
    {
        $this->caso(salvar: true, jaVotou: false)->executar($this->tenant, 7, 5, self::CAMPOS, $this->ator);

        self::assertSame(['begin', 'trava_unidade', 'confere_participacao', 'commit'], $this->passos);
    }

    #[TestDox('Trocar o e-mail descarta o código de acesso pendente e a marca do envio; o link e o limite de pedidos ficam')]
    public function testTrocarEmailDescartaCodigo(): void
    {
        $this->unidade->emitirCodigo('hash-do-codigo', 'hash-do-desafio', new \DateTimeImmutable('2026-12-15 08:00:00'));

        $this->caso(salvar: true)->executar($this->tenant, 7, 5, ['responsavel' => 'Maria Antiga', 'email' => 'outro@exemplo.com', 'telefone' => '11911112222', 'cpf' => ''], $this->ator);

        self::assertFalse($this->unidade->confirmarCodigo('hash-do-codigo', 'hash-do-desafio', new \DateTimeImmutable('2026-12-15 08:01:00')), 'o código pendente não vale mais');
        self::assertSame('semente-antiga', $this->unidade->getSemente());
        self::assertSame('hash-antigo', $this->unidade->getTokenHash());
        self::assertNull($this->unidade->getLinkEnviadoEm());
    }

    #[TestDox('Apagar o e-mail também limpa a marca do envio, mas não pede o Reenviar (não há para onde mandar)')]
    public function testApagarEmail(): void
    {
        $pede = $this->caso(salvar: true)->executar($this->tenant, 7, 5, ['responsavel' => 'Maria Antiga', 'email' => '', 'telefone' => '11911112222', 'cpf' => ''], $this->ator);

        self::assertFalse($pede);
        self::assertNull($this->unidade->getEmail());
        self::assertNull($this->unidade->getLinkEnviadoEm());
    }

    #[TestDox('Mudar só o telefone não descarta o código pendente nem a hora do envio')]
    public function testSemTrocarEmailMantemCodigo(): void
    {
        $this->unidade->emitirCodigo('hash-do-codigo', 'hash-do-desafio', new \DateTimeImmutable('2026-12-15 08:00:00'));

        self::assertFalse($this->caso(salvar: true)->executar($this->tenant, 7, 5, ['responsavel' => 'Maria Antiga', 'email' => 'antiga@exemplo.com', 'telefone' => '(11) 97777-6666', 'cpf' => ''], $this->ator));
        self::assertSame('2026-12-15 08:00:00', $this->unidade->getLinkEnviadoEm()?->format('Y-m-d H:i:s'));

        self::assertTrue($this->unidade->confirmarCodigo('hash-do-codigo', 'hash-do-desafio', new \DateTimeImmutable('2026-12-15 08:01:00')));
    }

    #[TestDox('Todas as pautas retiradas, pauta suspensa e simulação: a correção segue liberada')]
    public function testLiberadaEmRetiradaSuspensaESimulacao(): void
    {
        // Suspensa: a votação não acabou.
        $this->pauta->suspender('Pausa', 'Mesa');
        $this->caso(salvar: true)->executar($this->tenant, 7, 5, self::CAMPOS, $this->ator);
        self::assertSame('Maria Nova', $this->unidade->getResponsavel());

        // Simulação (a marca só se define em rascunho; depois a votação abre normalmente).
        $simulada = new Assembleia($this->tenant, 'Simulação', PesoDoVoto::Unidade, 'Gestora');
        $simulada->definirSimulacao(true);
        $pauta = new PautaDaAssembleia($simulada, 1, 'Contas');
        new OpcaoDaPauta($pauta, 1, 'Sim');
        new OpcaoDaPauta($pauta, 2, 'Não');
        new OpcaoDaPauta($pauta, 0, 'Abstenção', true);
        $unidade = new UnidadeDaAssembleia($simulada, '1', 's', 'h', '', null, null, 'Antiga');
        $simulada->publicar();
        $pauta->abrir('Mesa', 1, null);
        $this->caso(salvar: true, assembleia: $simulada, unidade: $unidade)->executar($this->tenant, 7, 5, self::CAMPOS, $this->ator);
        self::assertSame('Maria Nova', $unidade->getResponsavel());
    }

    #[TestDox('Todas as pautas retiradas (nenhuma chegou a abrir): vale a edição completa; a correção de contato recusa e não grava')]
    public function testTodasRetiradas(): void
    {
        $assembleia = new Assembleia($this->tenant, 'Retiradas', PesoDoVoto::Unidade, 'Gestora');
        $pauta = new PautaDaAssembleia($assembleia, 1, 'Contas');
        new OpcaoDaPauta($pauta, 1, 'Sim');
        new OpcaoDaPauta($pauta, 2, 'Não');
        new OpcaoDaPauta($pauta, 0, 'Abstenção', true);
        $unidade = new UnidadeDaAssembleia($assembleia, '1', 's', 'h');
        $assembleia->publicar();
        $pauta->retirarDePauta('Fora de pauta', 'Mesa');
        self::assertFalse($assembleia->acabou());
        self::assertTrue($assembleia->podeAlterarUnidades());

        $this->expectException(OperacaoInvalidaNaAssembleiaException::class);
        $this->expectExceptionMessage('voto.assembleia.gestor.unidades.corrigir.antes_da_abertura');
        $this->caso(salvar: false, assembleia: $assembleia, unidade: $unidade)->executar($this->tenant, 7, 5, self::CAMPOS, $this->ator);
    }

    private function caso(bool $salvar, bool $jaVotou = false, ?Assembleia $assembleia = null, ?UnidadeDaAssembleia $unidade = null): CorrigirContatoDaUnidadeUseCase
    {
        $assembleia ??= $this->assembleia;
        $unidade ??= $this->unidade;
        $assembleias = $this->createMock(AssembleiaRepository::class);
        $assembleias->method('buscarDoEscritorio')->with(7, $this->tenant)->willReturn($assembleia);
        $unidades = $this->createMock(UnidadeDaAssembleiaRepository::class);
        $unidades->method('buscarDaAssembleia')->with(5, $assembleia)->willReturn($unidade);
        $unidades->method('buscarDaAssembleiaTravada')->willReturnCallback(function (int $id, Assembleia $a) use ($assembleia, $unidade): ?UnidadeDaAssembleia {
            $this->passos[] = 'trava_unidade';

            return 5 === $id && $a === $assembleia ? $unidade : null;
        });
        $unidades->expects($salvar ? self::once() : self::never())->method('salvar');
        $participacoes = $this->createMock(ParticipacaoNaPautaRepository::class);
        $participacoes->method('unidadeJaParticipou')->willReturnCallback(function () use ($jaVotou): bool {
            $this->passos[] = 'confere_participacao';

            return $jaVotou;
        });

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
            $this->transacao(),
            new HistoricoDoEnvioDeLinks($em),
            new IdentityTranslator(),
        );
    }

    /** Transação de mentira que anota begin/commit/rollback em $this->passos. */
    private function transacao(): TransacaoDoVoto
    {
        $anotar = function (string $passo): void {
            $this->passos[] = $passo;
        };

        return new class ($anotar) implements TransacaoDoVoto {
            public function __construct(private readonly \Closure $anotar)
            {
            }

            public function executar(callable $trabalho): mixed
            {
                ($this->anotar)('begin');
                try {
                    $resultado = $trabalho();
                    ($this->anotar)('commit');

                    return $resultado;
                } catch (\Throwable $erro) {
                    ($this->anotar)('rollback');
                    throw $erro;
                }
            }

            public function gravar(): void
            {
            }
        };
    }
}
