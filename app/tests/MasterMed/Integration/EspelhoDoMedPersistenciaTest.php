<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Integration;

use App\MasterMed\Entity\MedConferenciaDiaria;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedConsumoDoMes;
use App\MasterMed\Entity\MedCorrecaoDaConferencia;
use App\MasterMed\Entity\MedFatoRecebido;
use App\MasterMed\Entity\MedInscricao;
use App\MasterMed\Entity\MedIntegracao;
use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Entity\MedSiteDoDia;
use App\MasterMed\Entity\MedUsuario;
use App\MasterMed\Enum\EstadoDaConferencia;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\MasterMed\Enum\OrigemDaVisita;
use App\MasterMed\Enum\PapelDoUsuario;
use App\MasterMed\Enum\ResultadoDoFato;
use App\MasterMed\Enum\SecaoDaConferencia;
use App\MasterMed\Enum\SentidoDaIntegracao;
use App\MasterMed\Enum\SituacaoDaConta;
use App\MasterMed\Enum\SituacaoDoUsuario;
use App\MasterMed\Enum\TipoDaCorrecao;
use App\MasterMed\Enum\TipoDaInscricao;
use App\MasterMed\Repository\MedConferenciaDiariaRepository;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Repository\MedConsumoDoMesRepository;
use App\MasterMed\Repository\MedCorrecaoDaConferenciaRepository;
use App\MasterMed\Repository\MedFatoRecebidoRepository;
use App\MasterMed\Repository\MedInscricaoRepository;
use App\MasterMed\Repository\MedIntegracaoRepository;
use App\MasterMed\Repository\MedOrdemRepository;
use App\MasterMed\Repository\MedUsuarioRepository;
use App\Shared\Contract\Auditavel;
use App\Shared\Contract\TenantAware;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Master Med P1: as 9 tabelas do espelho persistem e voltam do banco, as chaves únicas barram duplicata, os métodos
 * de consulta dos repositórios respondem e o filtro `tenant` do Doctrine não toca nenhuma entidade Med*.
 */
#[CoversNothing]
final class EspelhoDoMedPersistenciaTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    private \DateTimeImmutable $agora;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->agora = new \DateTimeImmutable('2026-12-10 12:00:00');
    }

    private function conta(int $idNoMed = 1, SituacaoDaConta $situacao = SituacaoDaConta::Ativa): MedConta
    {
        return new MedConta(
            idNoMed: $idNoMed,
            criadaEm: new \DateTimeImmutable('2026-01-05'),
            instanteDoUltimoFato: $this->agora,
            criadoEm: $this->agora,
            atualizadoEm: $this->agora,
            nomeDoMedico: 'Dra. Teste',
            uf: 'SP',
            situacao: $situacao,
            motivosDoSite: ['sem_crm'],
        );
    }

    private function gravar(object ...$objetos): void
    {
        foreach ($objetos as $o) {
            $this->em->persist($o);
        }
        $this->em->flush();
        $this->em->clear();
    }

    private function ordem(string $id, EstadoDaOrdem $estado, ?MedConta $conta, \DateTimeImmutable $expira, ?\DateTimeImmutable $proxima = null): MedOrdem
    {
        return new MedOrdem($id, 'conta.suspender', 'Master Teste', $this->agora, $expira, conta: $conta, estado: $estado, proximaTentativaEm: $proxima);
    }

    #[TestDox('A conta persiste e volta com enums, JSON e padrões')]
    public function testContaPersisteELe(): void
    {
        $this->gravar($this->conta(10));

        $lida = self::getContainer()->get(MedContaRepository::class)->porIdNoMed('med', 10);
        self::assertInstanceOf(MedConta::class, $lida);
        self::assertSame('SP', $lida->getUf());
        self::assertSame(SituacaoDaConta::Ativa, $lida->getSituacao());
        self::assertSame(['sem_crm'], $lida->getMotivosDoSite());
        self::assertSame('2026-01-05', $lida->getCriadaEm()->format('Y-m-d'));
        self::assertNull(self::getContainer()->get(MedContaRepository::class)->porIdNoMed('med', 99));
    }

    #[TestDox('Totais por situação e lista por situação da conta')]
    public function testConsultasDaConta(): void
    {
        $this->gravar($this->conta(1), $this->conta(2), $this->conta(3, SituacaoDaConta::Suspensa));
        $repo = self::getContainer()->get(MedContaRepository::class);

        $totais = $repo->totaisPorSituacao();
        self::assertSame(2, $totais['ativa']);
        self::assertSame(1, $totais['suspensa']);
        self::assertCount(1, $repo->daSituacao(SituacaoDaConta::Suspensa));
    }

    #[TestDox('Usuário, inscrição e consumo persistem e as consultas respondem')]
    public function testUsuarioInscricaoEConsumo(): void
    {
        $conta = $this->conta();
        $this->em->persist($conta);
        $this->gravar(
            new MedUsuario($conta, 5, 'Ana', PapelDoUsuario::Titular, SituacaoDoUsuario::Ativo, $this->agora, $this->agora, $this->agora),
            new MedUsuario($conta, 6, 'Beto', PapelDoUsuario::Secretaria, SituacaoDoUsuario::Removido, $this->agora, $this->agora, $this->agora),
            new MedInscricao($conta, 'SP', '12345', TipoDaInscricao::Principal, $this->agora, $this->agora, $this->agora, rqe: '99'),
            new MedConsumoDoMes($conta, '2026-12', $this->agora, $this->agora, $this->agora, atendimentos: 7, documentos: 3, armazenamentoUsado: 5_000_000_000),
        );
        $conta = self::getContainer()->get(MedContaRepository::class)->porIdNoMed('med', 1);

        $usuarios = self::getContainer()->get(MedUsuarioRepository::class);
        self::assertSame(1, $usuarios->contarAtivosDaConta($conta));
        self::assertSame(['Ana', 'Beto'], array_map(static fn (MedUsuario $u) => $u->getNome(), $usuarios->daConta($conta)));
        self::assertSame(PapelDoUsuario::Secretaria, $usuarios->daContaPeloIdNoMed($conta, 6)?->getPapel());

        $inscricoes = self::getContainer()->get(MedInscricaoRepository::class);
        self::assertCount(1, $inscricoes->filaDeRevisao());
        self::assertSame('99', $inscricoes->porUfENumero('SP', '12345')[0]->getRqe());

        $consumo = self::getContainer()->get(MedConsumoDoMesRepository::class);
        self::assertSame(5_000_000_000, $consumo->daContaNoMes($conta, '2026-12')?->getArmazenamentoUsado());
        self::assertSame(['atendimentos' => 7, 'documentos' => 3, 'armazenamentoUsado' => 5_000_000_000], $consumo->totaisDoMes('2026-12'));
        self::assertSame(0, $consumo->totaisDoMes('2020-01')['atendimentos']);
        self::assertSame(1, $consumo->apagarAnterioresA('2027-01'));
    }

    #[TestDox('Fato recebido: consulta pelo id, contagem por resultado e purga por corte')]
    public function testFatoRecebido(): void
    {
        $this->gravar(
            new MedFatoRecebido(str_repeat('a', 36), 'med-1', 'conta.atualizada', $this->agora, ResultadoDoFato::Recusado, str_repeat('b', 64), motivo: 'assinatura'),
            new MedFatoRecebido(str_repeat('c', 36), 'med-1', 'conta.atualizada', $this->agora->modify('-100 days'), ResultadoDoFato::Aceito, str_repeat('d', 64)),
        );
        $repo = self::getContainer()->get(MedFatoRecebidoRepository::class);

        self::assertSame('assinatura', $repo->porIdDaMensagem(str_repeat('a', 36))?->getMotivo());
        self::assertSame(1, $repo->contarDesde(ResultadoDoFato::Recusado, $this->agora->modify('-1 day')));
        self::assertSame(0, $repo->contarDesde(ResultadoDoFato::Aceito, $this->agora->modify('-1 day')));
        self::assertSame(1, $repo->apagarRecebidosAntesDe($this->agora->modify('-90 days')));
        self::assertNull($repo->porIdDaMensagem(str_repeat('c', 36)));
    }

    #[TestDox('Ordem: auditável, reenvio, expiração e abertas da conta')]
    public function testOrdem(): void
    {
        self::assertTrue(is_subclass_of(MedOrdem::class, Auditavel::class));
        $conta = $this->conta();
        $this->em->persist($conta);
        $this->gravar(
            $this->ordem(str_repeat('1', 36), EstadoDaOrdem::Pendente, $conta, $this->agora->modify('+1 day'), $this->agora->modify('-1 minute')),
            $this->ordem(str_repeat('2', 36), EstadoDaOrdem::Pendente, $conta, $this->agora->modify('+1 day'), $this->agora->modify('+1 hour')),
            $this->ordem(str_repeat('3', 36), EstadoDaOrdem::Entregue, $conta, $this->agora->modify('-1 minute')),
            $this->ordem(str_repeat('4', 36), EstadoDaOrdem::Confirmada, $conta, $this->agora->modify('-1 day')),
        );
        $repo = self::getContainer()->get(MedOrdemRepository::class);
        $conta = self::getContainer()->get(MedContaRepository::class)->porIdNoMed('med', 1);

        self::assertSame(EstadoDaOrdem::Pendente, $repo->porIdDaOrdem(str_repeat('1', 36))?->getEstado());
        self::assertSame([str_repeat('1', 36)], array_map(static fn (MedOrdem $o) => $o->getIdDaOrdem(), $repo->pendentesParaReenviar($this->agora)));
        self::assertSame([str_repeat('3', 36)], array_map(static fn (MedOrdem $o) => $o->getIdDaOrdem(), $repo->abertasVencidas($this->agora)));
        self::assertCount(3, $repo->abertasDaConta($conta));
    }

    #[TestDox('Integração, conferência diária e correções persistem; última boa e purga em cascata')]
    public function testIntegracaoEConferencia(): void
    {
        $dia = new \DateTimeImmutable('2026-12-09');
        $boa = new MedConferenciaDiaria($dia, $this->agora, estado: EstadoDaConferencia::Boa, correcoes: 1);
        $falha = new MedConferenciaDiaria($dia->modify('-1 day'), $this->agora, estado: EstadoDaConferencia::Falhou, motivo: 'med_fora_do_ar');
        $this->em->persist($boa);
        $this->gravar(
            $boa,
            $falha,
            new MedCorrecaoDaConferencia($boa, SecaoDaConferencia::Contas, 10, TipoDaCorrecao::Campo, $this->agora, campo: 'situacao'),
            new MedIntegracao('med-1', SentidoDaIntegracao::Fatos, $this->agora, $this->agora),
        );

        $conferencias = self::getContainer()->get(MedConferenciaDiariaRepository::class);
        $ultima = $conferencias->ultimaBoa();
        self::assertInstanceOf(MedConferenciaDiaria::class, $ultima);
        self::assertSame(1, $ultima->getCorrecoes());
        $correcoes = self::getContainer()->get(MedCorrecaoDaConferenciaRepository::class);
        self::assertSame('situacao', $correcoes->daConferencia($ultima)[0]->getCampo());

        $integracao = self::getContainer()->get(MedIntegracaoRepository::class);
        self::assertSame('med-1', $integracao->daChaveENoSentido('med-1', SentidoDaIntegracao::Fatos)?->getIdDaChave());
        self::assertNull($integracao->daChaveENoSentido('med-1', SentidoDaIntegracao::Ordens));
        self::assertCount(1, $integracao->todasPorChave());

        self::assertSame(2, $conferencias->apagarAnterioresA($dia->modify('+1 day')));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM med_correcao_da_conferencia'));
    }

    /** @return iterable<string, array{string}> */
    public static function duplicatas(): iterable
    {
        yield 'med_conta (produto, id_no_med)' => ['conta'];
        yield 'med_usuario (conta, id_no_med)' => ['usuario'];
        yield 'med_consumo_do_mes (conta, mes)' => ['consumo'];
        yield 'med_fato_recebido id_da_mensagem' => ['fato'];
        yield 'med_ordem id_da_ordem' => ['ordem'];
        yield 'med_integracao (chave, sentido)' => ['integracao'];
        yield 'med_site_do_dia (conta, dia, origem)' => ['visitas'];
    }

    #[DataProvider('duplicatas')]
    #[TestDox('A chave única barra a duplicata: $chave')]
    public function testUnicaBarraDuplicata(string $chave): void
    {
        $conta = $this->conta();
        $this->em->persist($conta);
        $this->em->flush();
        $fabrica = fn (): object => match ($chave) {
            'conta' => $this->conta(),
            'usuario' => new MedUsuario($conta, 5, 'Ana', PapelDoUsuario::Titular, SituacaoDoUsuario::Ativo, $this->agora, $this->agora, $this->agora),
            'consumo' => new MedConsumoDoMes($conta, '2026-12', $this->agora, $this->agora, $this->agora),
            'fato' => new MedFatoRecebido(str_repeat('a', 36), 'med-1', 't', $this->agora, ResultadoDoFato::Aceito, str_repeat('b', 64)),
            'ordem' => $this->ordem(str_repeat('1', 36), EstadoDaOrdem::Pendente, null, $this->agora),
            'integracao' => new MedIntegracao('med-1', SentidoDaIntegracao::Fatos, $this->agora, $this->agora),
            'visitas' => new MedSiteDoDia($conta, $this->agora->modify('-3 days'), OrigemDaVisita::Site, $this->agora, $this->agora, $this->agora, 10, 1),
        };
        if ($chave !== 'conta') {
            $this->em->persist($fabrica());
            $this->em->flush();
        }
        $this->em->persist($fabrica());

        $this->expectException(UniqueConstraintViolationException::class);
        $this->em->flush();
    }

    #[TestDox('O CRM repetido na mesma conta é barrado')]
    public function testInscricaoRepetidaBarrada(): void
    {
        $conta = $this->conta();
        $this->em->persist($conta);
        foreach ([1, 2] as $_) {
            $this->em->persist(new MedInscricao($conta, 'SP', '12345', TipoDaInscricao::Principal, $this->agora, $this->agora, $this->agora));
        }

        $this->expectException(UniqueConstraintViolationException::class);
        $this->em->flush();
    }

    #[TestDox('O filtro tenant do Doctrine, ligado, não toca as entidades Med* e nenhuma é TenantAware')]
    public function testFiltroDeTenantNaoTocaOMed(): void
    {
        $this->gravar($this->conta(77));
        $this->em->getFilters()->enable('tenant')->setParameter('tenant', 999999, 'integer');

        self::assertNotNull(self::getContainer()->get(MedContaRepository::class)->porIdNoMed('med', 77));
        self::assertGreaterThanOrEqual(1, (int) $this->em->createQuery('SELECT COUNT(c.id) FROM ' . MedConta::class . ' c')->getSingleScalarResult());

        foreach ([MedConta::class, MedUsuario::class, MedInscricao::class, MedConsumoDoMes::class, MedFatoRecebido::class, MedOrdem::class, MedIntegracao::class, MedConferenciaDiaria::class, MedCorrecaoDaConferencia::class] as $classe) {
            self::assertFalse(is_subclass_of($classe, TenantAware::class), $classe);
        }
    }
}
