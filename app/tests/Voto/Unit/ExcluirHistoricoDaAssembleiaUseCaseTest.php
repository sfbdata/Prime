<?php

declare(strict_types=1);

namespace App\Tests\Voto\Unit;

use App\Entity\Audit\AuditLog;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Armazenamento\FonteDeConteudo;
use App\Voto\Armazenamento\ChavesDoVoto;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\OpcaoDaPauta;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\EstadoDaPauta;
use App\Voto\Enum\PesoDoVoto;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\HistoricoDaAssembleiaRepository;
use App\Voto\Repository\ParticipacaoNaPautaRepository;
use App\Voto\Repository\PautaDaAssembleiaRepository;
use App\Voto\Service\ComprovanteDoVoto;
use App\Voto\Service\FotosDasCandidaturas;
use App\Voto\Service\SeloDeIntegridadeDaAssembleia;
use App\Voto\Service\SerializacaoDaConfiguracao;
use App\Voto\Service\TransacaoDoVoto;
use App\Voto\UseCase\ExcluirHistoricoDaAssembleiaUseCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * Excluir o histórico da assembleia (spec voto-excluir-historico-0912, §8): só com EXCLUIR, só com a ordem do dia toda
 * encerrada, só do próprio escritório; o selo antes de apagar, a trilha `voto_exclh` sem dado de votante e as fotos fora
 * do armazenamento só depois do COMMIT.
 */
#[CoversClass(ExcluirHistoricoDaAssembleiaUseCase::class)]
#[CoversClass(Assembleia::class)]
final class ExcluirHistoricoDaAssembleiaUseCaseTest extends TestCase
{
    use ComFotosDasCandidaturas;

    private const RECUSA = 'O histórico só pode ser excluído com todas as votações encerradas.';

    private Tenant $tenant;
    private User $ator;
    private Assembleia $assembleia;
    private PautaDaAssembleia $contas;
    private PautaDaAssembleia $sindico;
    private AssembleiaRepository&MockObject $assembleias;
    private HistoricoDaAssembleiaRepository&MockObject $historico;

    /** @var list<AuditLog> */
    private array $trilhas = [];

    /** @var list<int> ids travados, na ordem */
    private array $travadas = [];

    private bool $falharNaTrilha = false;

    protected function setUp(): void
    {
        $this->tenant = new Tenant();
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($this->tenant, 5);
        $this->ator = (new User())->setEmail('comissao@exemplo.com');
        (new \ReflectionProperty(User::class, 'id'))->setValue($this->ator, 77);
        $this->assembleia = new Assembleia($this->tenant, 'AGO 2026', PesoDoVoto::Unidade, 'Gestora');
        self::definirId(Assembleia::class, $this->assembleia, 9);
        // Ids fora da ordem de criação: o travamento segue o id crescente.
        $this->sindico = $this->pauta(2, 'Síndico(a)', 31, [311, 312]);
        $this->contas = $this->pauta(1, 'Contas', 30, [301, 302]);
        new UnidadeDaAssembleia($this->assembleia, '101', str_repeat('a', 32), str_repeat('b', 64));
        $this->assembleia->publicar(new \DateTimeImmutable('-3 hours'));

        $this->assembleias = $this->createMock(AssembleiaRepository::class);
        $this->assembleias->method('buscarDoEscritorio')->willReturnCallback(
            fn (int $id, Tenant $t): ?Assembleia => 9 === $id && $t === $this->tenant ? $this->assembleia : null,
        );
        $this->historico = $this->createMock(HistoricoDaAssembleiaRepository::class);
        $this->historico->method('apagar')->willReturnCallback(function (): array {
            $this->ordem[] = 'apagar';

            return ['votos_nominais' => 0, 'participacoes' => 3, 'ocorrencias_da_votacao' => 1, 'ocorrencias_da_unidade' => 0, 'mensagens_da_mesa' => 2, 'opcoes' => 4, 'unidades' => 1];
        });
        $this->historico->method('gravarEEsquecer')->willReturnCallback(function (): void {
            $this->ordem[] = 'gravar';
        });
        $this->historico->method('registrarTrilha')->willReturnCallback(function (AuditLog $trilha): void {
            if ($this->falharNaTrilha) {
                throw new \RuntimeException('banco caiu');
            }
            $this->trilhas[] = $trilha;
        });
    }

    #[TestDox('Todas as pautas apuradas: apaga, marca a casca e grava UMA trilha voto_exclh com o selo e o autor')]
    public function testApuradasExclui(): void
    {
        $this->encerrar($this->contas);
        $this->encerrar($this->sindico);
        $agora = new \DateTimeImmutable('2026-12-09 15:00:00');

        $titulo = $this->caso()->executar($this->tenant, $this->ator, 9, 'Maria da Comissão', ' excluir ', $agora);

        self::assertSame('AGO 2026', $titulo);
        self::assertTrue($this->assembleia->historicoExcluido());
        self::assertEquals($agora, $this->assembleia->getHistoricoExcluidoEm());
        self::assertSame('Maria da Comissão', $this->assembleia->getHistoricoExcluidoPorNome());
        self::assertSame([30, 31], $this->travadas, 'trava as pautas em id crescente');
        self::assertSame(['apagar', 'gravar', 'commit'], $this->ordem);
        self::assertCount(1, $this->trilhas);
        $trilha = $this->trilhas[0];
        self::assertSame('voto_exclh', $trilha->getAction());
        self::assertSame(Assembleia::class, $trilha->getEntityClass());
        self::assertSame('9', $trilha->getEntityId());
        self::assertSame(5, $trilha->getTenantId());
        self::assertSame(77, $trilha->getActorUserId());
        self::assertSame('comissao@exemplo.com', $trilha->getActorEmail());
        $changes = $trilha->getChanges() ?? [];
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $changes['selo']);
        self::assertSame([30, 31], array_column($changes['pautas'], 'id'));
        self::assertSame(['unidades' => 1, 'ocorrencias_da_unidade' => 0, 'ocorrencias_da_votacao' => 1, 'votos_nominais' => 0, 'mensagens_da_mesa' => 2, 'fotos' => 0], $changes['apagados']);
    }

    #[TestDox('Uma pauta cancelada e a outra apurada: pode excluir')]
    public function testComCanceladaExclui(): void
    {
        $this->contas->abrir('Mesa', 1, null, new \DateTimeImmutable('-1 hour'));
        $this->contas->cancelar('Assembleia suspensa pelo síndico', 'Mesa', new \DateTimeImmutable('-30 minutes'));
        $this->encerrar($this->sindico);

        $this->caso()->executar($this->tenant, $this->ator, 9, 'Maria', 'EXCLUIR');

        self::assertTrue($this->assembleia->historicoExcluido());
    }

    #[TestDox('Pauta aberta com prazo vencido: o UseCase a encerra antes do selo, que leva o encerrada_em')]
    public function testPrazoVencidoEncerraESela(): void
    {
        $this->encerrar($this->contas);
        $this->sindico->abrir('Mesa', 1, new \DateTimeImmutable('-20 minutes'), new \DateTimeImmutable('-2 hours'));
        $selo = new SeloDeIntegridadeDaAssembleia(new ComprovanteDoVoto('segredo-de-teste'));

        $this->caso($selo)->executar($this->tenant, $this->ator, 9, 'Maria', 'EXCLUIR');

        self::assertSame(EstadoDaPauta::Encerrada, $this->sindico->getEstado());
        $encerradaEm = $this->sindico->getEncerradaEm();
        self::assertNotNull($encerradaEm);
        // O selo da trilha é o do dado com o encerramento gravado pelo próprio UseCase.
        $esperado = $selo->selar($this->assembleia, []);
        self::assertStringContainsString($encerradaEm->format(\DATE_ATOM), $esperado->json);
        self::assertSame($esperado->selo, ($this->trilhas[0]->getChanges() ?? [])['selo']);
    }

    #[TestDox('Recusa com pauta aberta, suspensa ou aguardando, sem pauta, em rascunho e já excluída: nada é apagado')]
    public function testRecusas(): void
    {
        $this->historico->expects(self::never())->method('apagar');
        $this->historico->expects(self::never())->method('registrarTrilha');

        $this->encerrar($this->contas);
        $this->esperaRecusa(self::RECUSA, 'aguardando');
        $this->sindico->abrir('Mesa', 1, null, new \DateTimeImmutable('-10 minutes'));
        $this->esperaRecusa(self::RECUSA, 'aberta');
        $this->sindico->suspender('Queda de energia', 'Mesa');
        $this->esperaRecusa(self::RECUSA, 'suspensa');

        $rascunho = new Assembleia($this->tenant, 'Rascunho', PesoDoVoto::Unidade, 'Gestora');
        $this->esperaRecusaDe($rascunho, self::RECUSA);
        // Sem pauta na ordem do dia: a única foi retirada depois de publicar.
        $semPauta = new Assembleia($this->tenant, 'Sem pauta', PesoDoVoto::Unidade, 'Gestora');
        $retirada = new PautaDaAssembleia($semPauta, 1, 'Contas');
        new OpcaoDaPauta($retirada, 1, 'Sim');
        new OpcaoDaPauta($retirada, 2, 'Não');
        new UnidadeDaAssembleia($semPauta, '101', str_repeat('e', 32), str_repeat('f', 64));
        $semPauta->publicar(new \DateTimeImmutable('-1 hour'));
        $retirada->retirarDePauta('Fora da ordem do dia', 'Mesa');
        $this->esperaRecusaDe($semPauta, self::RECUSA);
        $simulacao = new Assembleia($this->tenant, 'Treino', PesoDoVoto::Unidade, 'Gestora');
        $simulacao->definirSimulacao(true);
        $treino = new PautaDaAssembleia($simulacao, 1, 'Contas');
        new OpcaoDaPauta($treino, 1, 'Sim');
        new OpcaoDaPauta($treino, 2, 'Não');
        new UnidadeDaAssembleia($simulacao, '101', str_repeat('c', 32), str_repeat('d', 64));
        $simulacao->publicar(new \DateTimeImmutable('-2 hours'));
        $this->encerrar($treino);
        $this->esperaRecusaDe($simulacao, self::RECUSA);
    }

    #[TestDox('Já excluída: recusa a segunda exclusão, sem apagar nem gravar outra trilha')]
    public function testJaExcluidaRecusa(): void
    {
        $this->encerrar($this->contas);
        $this->encerrar($this->sindico);
        $this->assembleia->excluirHistorico('Maria', new \DateTimeImmutable('-1 minute'));
        $this->historico->expects(self::never())->method('apagar');
        $this->historico->expects(self::never())->method('registrarTrilha');

        $this->esperaRecusa('O histórico desta assembleia já foi excluído.', 'já excluída');
        self::assertSame('Maria', $this->assembleia->getHistoricoExcluidoPorNome());
    }

    #[TestDox('Confirmação vazia ou errada: recusa antes de ler, sem apagar e sem AuditLog')]
    public function testConfirmacaoErrada(): void
    {
        $this->encerrar($this->contas);
        $this->encerrar($this->sindico);
        $this->assembleias->expects(self::never())->method('buscarDoEscritorio');
        $this->historico->expects(self::never())->method('apagar');
        $this->historico->expects(self::never())->method('registrarTrilha');

        foreach (['', '   ', 'EXCLUI', 'excluir tudo', 'APAGAR'] as $digitado) {
            try {
                $this->caso()->executar($this->tenant, $this->ator, 9, 'Maria', $digitado);
                self::fail('Devia recusar: ' . $digitado);
            } catch (OperacaoInvalidaNaAssembleiaException $e) {
                self::assertSame('Escreva EXCLUIR para confirmar.', $e->getMessage());
            }
        }
        self::assertFalse($this->assembleia->historicoExcluido());
        self::assertSame([], $this->ordem);
    }

    #[TestDox('Outro escritório ou id inexistente: não encontrada, nada é apagado')]
    public function testPosse(): void
    {
        $this->encerrar($this->contas);
        $this->encerrar($this->sindico);
        $this->historico->expects(self::never())->method('apagar');
        $outro = new Tenant();
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($outro, 6);

        foreach ([[$outro, 9], [$this->tenant, 10]] as [$tenant, $id]) {
            try {
                $this->caso()->executar($tenant, $this->ator, $id, 'Maria', 'EXCLUIR');
                self::fail('Devia dar "não encontrada".');
            } catch (AssembleiaNaoEncontradaException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertFalse($this->assembleia->historicoExcluido());
    }

    #[TestDox('Fotos das candidaturas: colhidas antes de apagar e removidas do armazenamento só depois do COMMIT')]
    public function testFotosDepoisDoCommit(): void
    {
        $fotos = $this->fotosDasCandidaturas();
        $ana = $this->sindico->getOpcoesDeVoto()[0];
        $ana->definirFoto('0123456789abcdef0123456789abcdef.jpg');
        $this->armazenamento->gravar(ChavesDoVoto::fotoDaCandidatura($ana), FonteDeConteudo::deTexto('JPEG-DA-ANA'));
        $this->encerrar($this->contas);
        $this->encerrar($this->sindico);

        $this->caso(null, $fotos)->executar($this->tenant, $this->ator, 9, 'Maria', 'EXCLUIR');

        self::assertSame(['apagar', 'gravar', 'commit', 'excluir'], $this->ordem);
        self::assertFalse($this->armazenamento->existe(ChavesDoVoto::fotoDaCandidatura($ana)));
        self::assertSame(1, ($this->trilhas[0]->getChanges() ?? [])['apagados']['fotos']);
    }

    #[TestDox('Falha dentro da transação: desfaz e as fotos ficam no armazenamento')]
    public function testFalhaNaoRemoveFotos(): void
    {
        $fotos = $this->fotosDasCandidaturas();
        $ana = $this->sindico->getOpcoesDeVoto()[0];
        $ana->definirFoto('0123456789abcdef0123456789abcdef.jpg');
        $this->armazenamento->gravar(ChavesDoVoto::fotoDaCandidatura($ana), FonteDeConteudo::deTexto('JPEG-DA-ANA'));
        $this->encerrar($this->contas);
        $this->encerrar($this->sindico);
        $this->falharNaTrilha = true;

        try {
            $this->caso(null, $fotos)->executar($this->tenant, $this->ator, 9, 'Maria', 'EXCLUIR');
            self::fail('Devia propagar a falha.');
        } catch (\RuntimeException) {
            self::assertSame(['apagar', 'gravar', 'rollback'], $this->ordem);
        }
        self::assertTrue($this->armazenamento->existe(ChavesDoVoto::fotoDaCandidatura($ana)));
    }

    /** @param list<int> $idsDasOpcoes */
    private function pauta(int $ordem, string $titulo, int $id, array $idsDasOpcoes): PautaDaAssembleia
    {
        $pauta = new PautaDaAssembleia($this->assembleia, $ordem, $titulo);
        self::definirId(PautaDaAssembleia::class, $pauta, $id);
        foreach ($idsDasOpcoes as $i => $idDaOpcao) {
            self::definirId(OpcaoDaPauta::class, new OpcaoDaPauta($pauta, $i + 1, 'Opção ' . ($i + 1)), $idDaOpcao);
        }

        return $pauta;
    }

    private function encerrar(PautaDaAssembleia $pauta): void
    {
        $pauta->abrir('Mesa', 1, null, new \DateTimeImmutable('-1 hour'));
        $pauta->encerrar('Mesa', 'Fim da votação', new \DateTimeImmutable('-10 minutes'));
    }

    private function esperaRecusa(string $mensagem, string $caso): void
    {
        try {
            $this->caso()->executar($this->tenant, $this->ator, 9, 'Maria', 'EXCLUIR');
            self::fail('Devia recusar: ' . $caso);
        } catch (OperacaoInvalidaNaAssembleiaException $e) {
            self::assertSame($mensagem, $e->getMessage(), $caso);
        }
    }

    private function esperaRecusaDe(Assembleia $assembleia, string $mensagem): void
    {
        $anterior = $this->assembleia;
        $this->assembleia = $assembleia;
        try {
            $this->esperaRecusa($mensagem, $assembleia->getTitulo());
        } finally {
            $this->assembleia = $anterior;
        }
    }

    private function caso(?SeloDeIntegridadeDaAssembleia $selo = null, ?FotosDasCandidaturas $fotos = null): ExcluirHistoricoDaAssembleiaUseCase
    {
        $pautas = $this->createStub(PautaDaAssembleiaRepository::class);
        $pautas->method('buscarTravadaDaAssembleia')->willReturnCallback(function (int $id, Assembleia $assembleia): ?PautaDaAssembleia {
            $this->travadas[] = $id;
            foreach ($assembleia->getPautas() as $pauta) {
                if ($pauta->getId() === $id) {
                    return $pauta;
                }
            }

            return null;
        });
        $participacoes = $this->createStub(ParticipacaoNaPautaRepository::class);
        $participacoes->method('paraConferencia')->willReturn([]);

        return new ExcluirHistoricoDaAssembleiaUseCase(
            $this->assembleias,
            $pautas,
            $participacoes,
            $this->historico,
            $selo ?? new SeloDeIntegridadeDaAssembleia(new ComprovanteDoVoto('segredo-de-teste')),
            $this->transacao(),
            new SerializacaoDaConfiguracao(new LockFactory(new InMemoryStore())),
            $fotos ?? $this->fotosDasCandidaturas(),
        );
    }

    /** A transação de mentira: anota o COMMIT (ou o ROLLBACK) na mesma ordem em que o armazenamento anota a exclusão. */
    private function transacao(): TransacaoDoVoto
    {
        $ordem = &$this->ordem;

        return new class ($ordem) implements TransacaoDoVoto {
            /** @param list<string> $ordem */
            public function __construct(private array &$ordem)
            {
            }

            public function executar(callable $trabalho): mixed
            {
                try {
                    $feito = $trabalho();
                } catch (\Throwable $e) {
                    $this->ordem[] = 'rollback';

                    throw $e;
                }
                $this->ordem[] = 'commit';

                return $feito;
            }

            public function gravar(): void
            {
            }
        };
    }

    /** @param class-string $classe */
    private static function definirId(string $classe, object $entidade, int $id): void
    {
        (new \ReflectionProperty($classe, 'id'))->setValue($entidade, $id);
    }
}
