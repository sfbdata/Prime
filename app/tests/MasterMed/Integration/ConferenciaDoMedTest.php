<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Integration;

use App\MasterMed\Command\ConferirEspelhoDoMedCommand;
use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\DTO\ResultadoDaConferencia;
use App\MasterMed\DTO\RetratoDaConta;
use App\MasterMed\DTO\RetratoDaIndicacao;
use App\MasterMed\DTO\RetratoDoArtigo;
use App\MasterMed\DTO\RetratoDoChamado;
use App\MasterMed\Entity\MedConferenciaDiaria;
use App\MasterMed\Entity\MedConsumoDoMes;
use App\MasterMed\Entity\MedArtigo;
use App\MasterMed\Entity\MedChamado;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedIndicacao;
use App\MasterMed\Entity\MedCorrecaoDaConferencia;
use App\MasterMed\Entity\MedIntegracao;
use App\MasterMed\Entity\MedUsuario;
use App\MasterMed\Enum\EstadoDaConferencia;
use App\MasterMed\Enum\EstadoDaIntegracao;
use App\MasterMed\Enum\PapelDoUsuario;
use App\MasterMed\Enum\SecaoDaConferencia;
use App\MasterMed\Enum\SentidoDaIntegracao;
use App\MasterMed\Enum\SituacaoDaConta;
use App\MasterMed\Enum\SituacaoDoUsuario;
use App\MasterMed\Enum\TipoDaCorrecao;
use App\MasterMed\Repository\MedArtigoRepository;
use App\MasterMed\Repository\MedChamadoRepository;
use App\MasterMed\Repository\MedConferenciaDiariaRepository;
use App\MasterMed\Repository\MedConsumoDoMesRepository;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Repository\MedIntegracaoRepository;
use App\MasterMed\Repository\MedIndicacaoRepository;
use App\MasterMed\Repository\MedUsuarioRepository;
use App\MasterMed\Service\AssinaturaDoMed;
use App\MasterMed\Service\ConexaoComOMed;
use App\MasterMed\Service\ConferidorDeArtigosDoMed;
use App\MasterMed\Service\ConferidorDeChamadosDoMed;
use App\MasterMed\Service\ConferidorDeConsumoDoMed;
use App\MasterMed\Service\ConferidorDeContasDoMed;
use App\MasterMed\Service\ConferidorDeIndicacoesDoMed;
use App\MasterMed\Service\ConferidorDeUsuariosDoMed;
use App\MasterMed\Service\LeitorDoRetratoDoMed;
use App\MasterMed\Service\ListaFechadaDosFatos;
use App\MasterMed\Service\PlanejadorDaConferencia;
use App\MasterMed\Service\RegistroDeSegurancaDoMed;
use App\MasterMed\UseCase\ConferirEspelhoDoMedUseCase;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use App\Shared\Scheduler\AgendaDeTarefas;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Application as Console;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Conferência diária do espelho do Master Med pelo retrato do Med (spec master-med 7.2(a), 7.3 e 13, PR 5b). O Med é
 * um MockHttpClient que serve páginas por seção e guarda cada chamada; o relógio é de mentira. A assinatura do GET é
 * recalculada aqui com o segredo do .env.test, sem passar pela AssinaturaDoMed.
 */
#[CoversClass(ConferirEspelhoDoMedUseCase::class)]
#[CoversClass(LeitorDoRetratoDoMed::class)]
#[CoversClass(PlanejadorDaConferencia::class)]
#[CoversClass(ConferidorDeContasDoMed::class)]
#[CoversClass(ConferidorDeUsuariosDoMed::class)]
#[CoversClass(ConferidorDeConsumoDoMed::class)]
#[CoversClass(ConferirEspelhoDoMedCommand::class)]
#[CoversClass(MedConferenciaDiaria::class)]
final class ConferenciaDoMedTest extends KernelTestCase
{
    private const URL = 'https://med.teste.invalid';
    private const CAMINHO = '/api/bluejus/v1/retrato';
    private const PADRAO_UUID_V4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';
    private const SECOES = ['contas', 'usuarios', 'inscricoes', 'consumo', 'chamados', 'artigos', 'indicacoes'];
    private const ANTES = '2026-12-10 08:00:00';

    private EntityManagerInterface $em;

    private MockClock $relogio;

    /** @var list<array{url: string, secao: string, depois: ?string, caminho: string, cabecalhos: array<string, string>, corpo: string, limites: list<mixed>}> */
    private array $chamadas = [];

    /** @var array<string, list<string|MockResponse>> as páginas que o Med falso devolve, por seção; sem página: vazia */
    private array $paginas = [];

    /** @var list<array{string, string, array<mixed>}> nível, mensagem e contexto de cada registro de segurança */
    private array $registros = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->relogio = new MockClock(new \DateTimeImmutable('2026-12-11 10:00:00'));
    }

    #[TestDox('1. retrato completo e igual ao espelho: boa, 7 seções, 0 correções, nada muda')]
    public function testRetratoIgualAoEspelho(): void
    {
        $conta = $this->contaNoEspelho(101);
        $this->usuarioNoEspelho($conta, 7);
        $this->consumoNoEspelho($conta);
        $this->chamadoNoEspelho($conta);
        $this->indicacaoNoEspelho($conta);
        $this->artigoNoEspelho($conta);
        $this->paginas = [
            'contas' => [self::pagina('contas', [self::item('conta.atualizada', self::dadosDaConta(101))])],
            'usuarios' => [self::pagina('usuarios', [self::item('usuario.atualizado', self::dadosDoUsuario(101, 7))])],
            'consumo' => [self::pagina('consumo', [self::item('consumo.do_mes', self::dadosDoConsumo(101))])],
            'chamados' => [self::pagina('chamados', [self::item('chamado.atualizado', self::dadosDoChamado(101))])],
            'artigos' => [self::pagina('artigos', [self::item('artigo.atualizado', self::dadosDoArtigo(101))])],
            'indicacoes' => [self::pagina('indicacoes', [self::item('indicacao.atualizada', self::dadosDaIndicacao(101))])],
        ];

        $resultado = $this->conferir();

        self::assertSame([EstadoDaConferencia::Boa, null, 6, 0], [$resultado->estado, $resultado->motivo, $resultado->itensLidos, $resultado->correcoes]);
        self::assertSame(self::SECOES, array_column($this->chamadas, 'secao'), 'uma página por seção, na ordem do contrato');
        $conferencia = $this->ultimaConferencia();
        self::assertSame([7, 6, 0], [$conferencia['secoes_lidas'], $conferencia['itens_lidos'], $conferencia['correcoes']]);
        self::assertSame('2026-12-11 10:00:00', $conferencia['terminada_em']);
        self::assertSame([], $this->correcoes());
        self::assertSame(self::ANTES, $this->conexaoDoBanco()->fetchOne('SELECT atualizado_em FROM med_conta WHERE id_no_med = 101'), 'nada mudou na conta');
        self::assertSame(self::ANTES, $this->conexaoDoBanco()->fetchOne('SELECT atualizado_em FROM med_usuario'), 'nada mudou no usuário');
        self::assertSame(self::ANTES, $this->conexaoDoBanco()->fetchOne('SELECT atualizado_em FROM med_consumo_do_mes'), 'nada mudou no consumo');
    }

    #[TestDox('2. campo diferente: corrigido a favor do Med, uma correção Campo por campo (só o nome), em conta, usuário e consumo')]
    public function testCampoDiferenteCorrigido(): void
    {
        $conta = $this->contaNoEspelho(102);
        $this->usuarioNoEspelho($conta, 8);
        $this->consumoNoEspelho($conta);
        $this->paginas = [
            'contas' => [self::pagina('contas', [self::item('conta.atualizada', self::dadosDaConta(102, ['situacaoDaConta' => 'suspensa']))])],
            'usuarios' => [self::pagina('usuarios', [self::item('usuario.atualizado', self::dadosDoUsuario(102, 8, ['nome' => 'Nome Corrigido']))])],
            'consumo' => [self::pagina('consumo', [self::item('consumo.do_mes', self::dadosDoConsumo(102, ['atendimentos' => 99, 'limiteDeUsuarios' => 5]))])],
        ];

        $resultado = $this->conferir();

        self::assertSame([EstadoDaConferencia::Boa, 4], [$resultado->estado, $resultado->correcoes]);
        $this->em->clear();
        $conta = $this->conta(102);
        self::assertSame(SituacaoDaConta::Suspensa, $conta->getSituacao());
        self::assertSame('2026-12-11 10:00:00', $conta->getInstanteDoUltimoFato()->format('Y-m-d H:i:s'), 'o instante da página vira o do último fato');
        self::assertSame([5, 'Nome Corrigido'], [$conta->getLimiteDeUsuarios(), $this->usuario($conta, 8)->getNome()]);
        self::assertSame(99, $this->consumo($conta)->getAtendimentos());
        self::assertSame([
            ['contas', 102, 'campo', 102, 'situacaoDaConta'],
            ['usuarios', 8, 'campo', 102, 'nome'],
            ['consumo', 102, 'campo', 102, 'atendimentos'],
            ['consumo', 102, 'campo', 102, 'limiteDeUsuarios'],
        ], $this->correcoes());
        self::assertStringNotContainsString('suspensa', json_encode($this->correcoes(), \JSON_THROW_ON_ERROR), 'a correção não guarda valor');
    }

    #[TestDox('3. conta nova no retrato é criada (Criado); conta fora do retrato sai (Removido), com usuários e consumo por CASCADE')]
    public function testContaNovaCriadaEContaSumidaRemovida(): void
    {
        $sumida = $this->contaNoEspelho(201);
        $this->usuarioNoEspelho($sumida, 1);
        $this->usuarioNoEspelho($sumida, 2);
        $this->consumoNoEspelho($sumida);
        foreach ([202, 203, 204] as $id) {
            $this->contaNoEspelho($id);
        }
        $itens = array_map(static fn (int $id): array => self::item('conta.atualizada', self::dadosDaConta($id)), [202, 203, 204, 205]);
        $this->paginas = [
            'contas' => [self::pagina('contas', $itens)],
            'usuarios' => [self::pagina('usuarios', [self::item('usuario.atualizado', self::dadosDoUsuario(205, 9))])],
            'consumo' => [self::pagina('consumo', [self::item('consumo.do_mes', self::dadosDoConsumo(205))])],
        ];

        $resultado = $this->conferir();

        self::assertSame(EstadoDaConferencia::Boa, $resultado->estado);
        $banco = $this->conexaoDoBanco();
        self::assertSame([202, 203, 204, 205], array_map('intval', $banco->fetchFirstColumn('SELECT id_no_med FROM med_conta ORDER BY id_no_med')));
        self::assertSame([9], array_map('intval', $banco->fetchFirstColumn('SELECT id_no_med FROM med_usuario')), 'os usuários da conta removida saíram por CASCADE');
        self::assertSame(1, (int) $banco->fetchOne('SELECT COUNT(*) FROM med_consumo_do_mes'), 'só o consumo da conta nova');
        $this->em->clear();
        self::assertSame(3, $this->conta(205)->getLimiteDeUsuarios(), 'o limite do consumo foi para a conta nova');
        self::assertSame([
            ['contas', 205, 'criado', 205, null],
            ['contas', 201, 'removido', 201, null],
            ['usuarios', 9, 'criado', 205, null],
            ['consumo', 205, 'criado', 205, null],
        ], $this->correcoes(), 'a remoção da conta é a única correção dos usuários dela');
    }

    #[TestDox('3b. chamado e indicação: novo é criado, diferente é corrigido (só o nome do campo), o que sumiu do retrato sai, de conta fora do espelho é ignorado')]
    public function testChamadosEIndicacoesCriadosCorrigidosERemovidos(): void
    {
        $conta = $this->contaNoEspelho(210);
        $this->chamadoNoEspelho($conta);
        $this->chamadoNoEspelho($conta, 2);
        $this->indicacaoNoEspelho($conta);
        $this->indicacaoNoEspelho($conta, 2);
        $this->paginas = [
            'contas' => [self::pagina('contas', [self::item('conta.atualizada', self::dadosDaConta(210))])],
            'chamados' => [self::pagina('chamados', [
                self::item('chamado.atualizado', self::dadosDoChamado(210, ['situacao' => 'respondido', 'assunto' => 'Texto do Med'])),
                self::item('chamado.atualizado', self::dadosDoChamado(210, [], 3)),
                self::item('chamado.atualizado', self::dadosDoChamado(999, [], 4)),
            ])],
            'indicacoes' => [self::pagina('indicacoes', [
                self::item('indicacao.atualizada', self::dadosDaIndicacao(210, ['situacao' => 'conta_criada'])),
                self::item('indicacao.atualizada', self::dadosDaIndicacao(210, [], 3)),
            ])],
        ];

        $resultado = $this->conferir();

        self::assertSame(EstadoDaConferencia::Boa, $resultado->estado);
        $banco = $this->conexaoDoBanco();
        self::assertSame([1, 3], array_map('intval', $banco->fetchFirstColumn('SELECT id_no_med FROM med_chamado ORDER BY id_no_med')), 'o 2 saiu, o 3 entrou, o da conta 999 não');
        self::assertSame([1, 3], array_map('intval', $banco->fetchFirstColumn('SELECT id_no_med FROM med_indicacao ORDER BY id_no_med')));
        self::assertSame(['respondido', 'Texto do Med'], array_values($banco->fetchNumeric('SELECT situacao, assunto FROM med_chamado WHERE id_no_med = 1') ?: []));
        self::assertSame([
            ['chamados', 1, 'campo', 210, 'assunto'],
            ['chamados', 1, 'campo', 210, 'situacao'],
            ['chamados', 3, 'criado', 210, null],
            ['chamados', 2, 'removido', 210, null],
            ['indicacoes', 1, 'campo', 210, 'situacao'],
            ['indicacoes', 3, 'criado', 210, null],
            ['indicacoes', 2, 'removido', 210, null],
        ], $this->correcoes());
        self::assertStringNotContainsString('Texto do Med', json_encode($this->correcoes(), \JSON_THROW_ON_ERROR), 'a correção não guarda o texto');
    }

    #[TestDox('3c. trava remocoes_demais também pelos chamados: 11 a remover de uma conta que fica abandona sem mexer em nada')]
    public function testTravaRemocoesDemaisDeChamados(): void
    {
        $conta = $this->contaNoEspelho(211);
        foreach (range(1, 11) as $id) {
            $this->chamadoNoEspelho($conta, $id);
        }
        $this->paginas = ['contas' => [self::pagina('contas', [self::item('conta.atualizada', self::dadosDaConta(211))])]];

        $resultado = $this->conferir();

        self::assertSame([EstadoDaConferencia::Abandonada, 'remocoes_demais'], [$resultado->estado, $resultado->motivo]);
        self::assertSame(11, (int) $this->conexaoDoBanco()->fetchOne('SELECT COUNT(*) FROM med_chamado'));
        self::assertSame(11, $this->registros[0][2]['chamadosARemover']);
        self::assertSame([], $this->correcoes());
    }

    #[TestDox('3d. trava remocoes_demais também pelas indicações: 11 a remover de uma conta que fica abandona sem mexer em nada')]
    public function testTravaRemocoesDemaisDeIndicacoes(): void
    {
        $conta = $this->contaNoEspelho(212);
        foreach (range(1, 11) as $id) {
            $this->indicacaoNoEspelho($conta, $id);
        }
        $this->paginas = ['contas' => [self::pagina('contas', [self::item('conta.atualizada', self::dadosDaConta(212))])]];

        $resultado = $this->conferir();

        self::assertSame([EstadoDaConferencia::Abandonada, 'remocoes_demais'], [$resultado->estado, $resultado->motivo]);
        self::assertSame(11, (int) $this->conexaoDoBanco()->fetchOne('SELECT COUNT(*) FROM med_indicacao'));
        self::assertSame(11, $this->registros[0][2]['indicacoesARemover']);
        self::assertSame([], $this->correcoes());
    }

    #[TestDox('3e. artigo: novo é criado, diferente é corrigido (só o nome do campo, nunca título nem autor), o que sumiu do retrato sai, de conta fora do espelho é ignorado')]
    public function testArtigosCriadosCorrigidosERemovidos(): void
    {
        $conta = $this->contaNoEspelho(213);
        $this->artigoNoEspelho($conta);
        $this->artigoNoEspelho($conta, 2);
        $this->paginas = [
            'contas' => [self::pagina('contas', [self::item('conta.atualizada', self::dadosDaConta(213))])],
            'artigos' => [self::pagina('artigos', [
                self::item('artigo.atualizado', self::dadosDoArtigo(213, ['situacao' => 'bloqueado', 'motivo' => 'superlativo', 'titulo' => 'Título do Med', 'autor' => 'Autor do Med'])),
                self::item('artigo.atualizado', self::dadosDoArtigo(213, [], 3)),
                self::item('artigo.atualizado', self::dadosDoArtigo(999, [], 4)),
            ])],
        ];

        $resultado = $this->conferir();

        self::assertSame(EstadoDaConferencia::Boa, $resultado->estado);
        $banco = $this->conexaoDoBanco();
        self::assertSame([1, 3], array_map('intval', $banco->fetchFirstColumn('SELECT id_no_med FROM med_artigo ORDER BY id_no_med')), 'o 2 saiu, o 3 entrou, o da conta 999 não');
        self::assertSame(['bloqueado', 'superlativo', 'Título do Med'], array_values($banco->fetchNumeric('SELECT situacao, motivo, titulo FROM med_artigo WHERE id_no_med = 1') ?: []));
        self::assertSame([
            ['artigos', 1, 'campo', 213, 'titulo'],
            ['artigos', 1, 'campo', 213, 'autor'],
            ['artigos', 1, 'campo', 213, 'motivo'],
            ['artigos', 1, 'campo', 213, 'situacao'],
            ['artigos', 3, 'criado', 213, null],
            ['artigos', 2, 'removido', 213, null],
        ], $this->correcoes());
        $guardado = json_encode($this->correcoes(), \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('Título do Med', $guardado, 'a correção não guarda o título');
        self::assertStringNotContainsString('Autor do Med', $guardado, 'nem o autor');
    }

    #[TestDox('3f. trava remocoes_demais também pelos artigos: 11 a remover de uma conta que fica abandona sem mexer em nada')]
    public function testTravaRemocoesDemaisDeArtigos(): void
    {
        $conta = $this->contaNoEspelho(214);
        foreach (range(1, 11) as $id) {
            $this->artigoNoEspelho($conta, $id);
        }
        $this->paginas = ['contas' => [self::pagina('contas', [self::item('conta.atualizada', self::dadosDaConta(214))])]];

        $resultado = $this->conferir();

        self::assertSame([EstadoDaConferencia::Abandonada, 'remocoes_demais'], [$resultado->estado, $resultado->motivo]);
        self::assertSame(11, (int) $this->conexaoDoBanco()->fetchOne('SELECT COUNT(*) FROM med_artigo'));
        self::assertSame([11, 11], [$this->registros[0][2]['artigosARemover'], $this->registros[0][2]['artigosNoEspelho']]);
        self::assertSame([], $this->correcoes());
    }

    #[TestDox('3g. artigo de conta removida sai por CASCADE e não conta para a trava dos artigos')]
    public function testArtigosDeContaRemovidaSaemPorCascade(): void
    {
        $sumida = $this->contaNoEspelho(215);
        foreach (range(1, 12) as $id) {
            $this->artigoNoEspelho($sumida, $id);
        }
        foreach ([216, 217, 218] as $id) {
            $this->contaNoEspelho($id);
        }
        $this->paginas = ['contas' => [self::pagina('contas', array_map(static fn (int $id): array => self::item('conta.atualizada', self::dadosDaConta($id)), [216, 217, 218]))]];

        $resultado = $this->conferir();

        self::assertSame(EstadoDaConferencia::Boa, $resultado->estado);
        self::assertSame(0, (int) $this->conexaoDoBanco()->fetchOne('SELECT COUNT(*) FROM med_artigo'));
        self::assertSame([['contas', 215, 'removido', 215, null]], $this->correcoes(), 'só a conta conta como correção');
    }

    #[TestDox('3h. artigo guardado como rascunho e ausente do retrato (o Med só traz o que não é rascunho) sai como qualquer outro ausente')]
    public function testRascunhoAusenteDoRetratoSai(): void
    {
        $conta = $this->contaNoEspelho(219);
        $this->artigoNoEspelho($conta, 1);
        $this->conexaoDoBanco()->executeStatement("UPDATE med_artigo SET situacao = 'rascunho' WHERE id_no_med = 1");
        $this->paginas = ['contas' => [self::pagina('contas', [self::item('conta.atualizada', self::dadosDaConta(219))])]];

        $resultado = $this->conferir();

        self::assertSame(EstadoDaConferencia::Boa, $resultado->estado);
        self::assertSame(0, (int) $this->conexaoDoBanco()->fetchOne('SELECT COUNT(*) FROM med_artigo'));
    }

    #[TestDox('4. trava remocoes_demais: retrato de contas vazio com 10 contas no espelho abandona, nada muda, e o registro leva só as contagens')]
    public function testTravaRemocoesDemaisDeContas(): void
    {
        foreach (range(301, 310) as $id) {
            $this->usuarioNoEspelho($this->contaNoEspelho($id), 1);
        }

        $resultado = $this->conferir();

        self::assertSame([EstadoDaConferencia::Abandonada, 'remocoes_demais', 0], [$resultado->estado, $resultado->motivo, $resultado->correcoes]);
        self::assertSame(10, (int) $this->conexaoDoBanco()->fetchOne('SELECT COUNT(*) FROM med_conta'));
        self::assertSame(10, (int) $this->conexaoDoBanco()->fetchOne('SELECT COUNT(*) FROM med_usuario'));
        self::assertSame([], $this->correcoes());
        self::assertSame([['warning', 'med_api.conferencia_abandonada', [
            'motivo' => 'remocoes_demais',
            'contasARemover' => 10,
            'contasNoEspelho' => 10,
            'usuariosARemover' => 0,
            'usuariosNoEspelho' => 10,
            'chamadosARemover' => 0,
            'chamadosNoEspelho' => 0,
            'indicacoesARemover' => 0,
            'indicacoesNoEspelho' => 0,
            'artigosARemover' => 0,
            'artigosNoEspelho' => 0,
        ]]], $this->registros);
    }

    #[TestDox('4b. trava remocoes_demais também pelos usuários: 11 usuários a remover de uma conta que fica')]
    public function testTravaRemocoesDemaisDeUsuarios(): void
    {
        $conta = $this->contaNoEspelho(311);
        foreach (range(1, 11) as $id) {
            $this->usuarioNoEspelho($conta, $id);
        }
        $this->paginas = ['contas' => [self::pagina('contas', [self::item('conta.atualizada', self::dadosDaConta(311))])]];

        $resultado = $this->conferir();

        self::assertSame([EstadoDaConferencia::Abandonada, 'remocoes_demais'], [$resultado->estado, $resultado->motivo]);
        self::assertSame(11, (int) $this->conexaoDoBanco()->fetchOne('SELECT COUNT(*) FROM med_usuario'));
        self::assertSame(['contasARemover' => 0, 'contasNoEspelho' => 1, 'usuariosARemover' => 11, 'usuariosNoEspelho' => 11, 'chamadosARemover' => 0, 'chamadosNoEspelho' => 0, 'indicacoesARemover' => 0, 'indicacoesNoEspelho' => 0, 'artigosARemover' => 0, 'artigosNoEspelho' => 0], array_diff_key($this->registros[0][2], ['motivo' => true]));
    }

    #[TestDox('5. campo proibido (cpf) num item abandona: nada aplicado, nem nas seções anteriores; o registro não tem o valor')]
    public function testCampoProibidoAbandona(): void
    {
        $this->contaNoEspelho(401);
        $this->paginas = [
            'contas' => [self::pagina('contas', [self::item('conta.atualizada', self::dadosDaConta(401, ['situacaoDaConta' => 'suspensa'])), self::item('conta.atualizada', self::dadosDaConta(402))])],
            'usuarios' => [self::pagina('usuarios', [self::item('usuario.atualizado', self::dadosDoUsuario(401, 3, ['cpf' => '123.456.789-00']))])],
        ];

        $resultado = $this->conferir();

        self::assertSame([EstadoDaConferencia::Abandonada, 'campo_proibido:cpf'], [$resultado->estado, $resultado->motivo]);
        self::assertSame(['contas', 'usuarios'], array_column($this->chamadas, 'secao'), 'parou na seção com o campo proibido');
        $this->em->clear();
        self::assertSame(SituacaoDaConta::Ativa, $this->conta(401)->getSituacao(), 'a correção da seção anterior não foi aplicada');
        self::assertNull(self::getContainer()->get(MedContaRepository::class)->porIdNoMed('med', 402), 'nem a criação');
        self::assertSame(0, (int) $this->conexaoDoBanco()->fetchOne('SELECT COUNT(*) FROM med_usuario'));
        self::assertSame([], $this->correcoes());
        self::assertNull($this->integracaoDasOrdens(), 'a ligação não recebe conferência abandonada');
        self::assertSame([['warning', 'med_api.conferencia_abandonada', ['motivo' => 'campo_proibido:cpf']]], $this->registros);
        self::assertStringNotContainsString('123.456', json_encode($this->registros, \JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{string, array<string, list<string|array{string, array<string, mixed>}>>}> */
    public static function respostasQueAbandonam(): iterable
    {
        $boa = self::pagina('contas', [self::item('conta.atualizada', self::dadosDaConta(501, ['situacaoDaConta' => 'suspensa']))]);
        yield 'item de tipo errado' => ['tipo_invalido', ['contas' => [self::pagina('contas', [self::item('conta.criada', self::dadosDaConta(501, ['situacaoDaConta' => 'suspensa']))])]]];
        yield 'seção trocada' => ['secao_trocada', ['contas' => [self::pagina('usuarios', [])]]];
        yield 'chave a mais no envelope' => ['formato_invalido', ['contas' => ['{"versao":1,"secao":"contas","itens":[],"proximo":null,"pagina":1}']]];
        yield 'chave a menos no envelope' => ['formato_invalido', ['contas' => ['{"versao":1,"secao":"contas","itens":[]}']]];
        yield 'versão 2' => ['formato_invalido', ['contas' => ['{"versao":2,"secao":"contas","itens":[],"proximo":null}']]];
        yield 'chave a mais no item' => ['formato_invalido', ['contas' => [self::pagina('contas', [['tipo' => 'conta.atualizada', 'dados' => self::dadosDaConta(501), 'extra' => 1]])]]];
        yield 'não é JSON' => ['formato_invalido', ['contas' => ['<html>ok</html>']]];
        yield 'inscrição com item' => ['inscricao_com_item', ['contas' => [$boa], 'inscricoes' => [self::pagina('inscricoes', [self::item('inscricao.atualizada', ['uf' => 'SP'])])]]];
        yield 'cursor repetido' => ['cursor_repetido', ['contas' => [self::pagina('contas', [], 'abc'), self::pagina('contas', [], 'abc')]]];
        yield 'cursor fora do formato' => ['formato_invalido', ['contas' => [self::pagina('contas', [], 'a b')]]];
        yield 'item repetido' => ['item_repetido', ['contas' => [self::pagina('contas', [self::item('conta.atualizada', self::dadosDaConta(501)), self::item('conta.atualizada', self::dadosDaConta(501))])]]];
        yield 'campo desconhecido num chamado' => ['campo_desconhecido:apelido', ['contas' => [$boa], 'chamados' => [self::pagina('chamados', [self::item('chamado.atualizado', self::dadosDoChamado(501) + ['apelido' => 'x'])])]]];
        yield 'valor fora num artigo' => ['valor_invalido:situacao', ['contas' => [$boa], 'artigos' => [self::pagina('artigos', [self::item('artigo.atualizado', ['situacao' => 'qualquer'] + self::dadosDoArtigo(501))])]]];
        yield 'resposta acima de 4 MiB' => ['resposta_grande_demais', ['contas' => [$boa . str_repeat(' ', 4 * 1024 * 1024)]]];
    }

    /** @param array<string, list<string|array{string, array<string, mixed>}>> $paginas */
    #[DataProvider('respostasQueAbandonam')]
    #[TestDox('6. abandona sem aplicar nada: $_dataName')]
    public function testRespostaForaDoContratoAbandona(string $motivo, array $paginas): void
    {
        $this->contaNoEspelho(501);
        foreach ($paginas as $secao => $lista) {
            $this->paginas[$secao] = array_map(static fn (string|array $p): string|MockResponse => \is_array($p) ? new MockResponse($p[0], $p[1]) : $p, $lista);
        }

        $resultado = $this->conferir();

        self::assertSame([EstadoDaConferencia::Abandonada, $motivo], [$resultado->estado, $resultado->motivo]);
        $this->em->clear();
        self::assertSame(SituacaoDaConta::Ativa, $this->conta(501)->getSituacao());
        self::assertSame(self::ANTES, $this->conexaoDoBanco()->fetchOne('SELECT atualizado_em FROM med_conta'));
        self::assertSame([], $this->correcoes());
        self::assertSame([['warning', 'med_api.conferencia_abandonada', ['motivo' => $motivo]]], $this->registros);
        self::assertSame('abandonada', $this->ultimaConferencia()['estado']);
    }

    #[TestDox('7. Med fora do ar, 500 e 401: falhou, espelho intacto, a última conferência boa continua a anterior')]
    public function testFalhasNaoMexemNoEspelho(): void
    {
        $this->contaNoEspelho(601);
        $anterior = new MedConferenciaDiaria(new \DateTimeImmutable('2026-12-10'), new \DateTimeImmutable('2026-12-10 04:40:00'));
        $anterior->terminarBoa(new \DateTimeImmutable('2026-12-10 04:41:00'), 7, 0, 0);
        $this->em->persist($anterior);
        $this->em->flush();
        $diferente = self::pagina('contas', [self::item('conta.atualizada', self::dadosDaConta(601, ['situacaoDaConta' => 'suspensa']))]);
        $casos = [
            'sem_resposta' => ['contas' => [new MockResponse('', ['error' => 'host fora do ar'])]],
            'http_500' => ['contas' => [$diferente], 'usuarios' => [new MockResponse('{"erro":"interno"}', ['http_code' => 500])]],
            'http_401' => ['contas' => [new MockResponse('{"erro":"assinatura_invalida","mensagem":"x"}', ['http_code' => 401])]],
        ];

        foreach ($casos as $motivo => $paginas) {
            $this->paginas = $paginas;
            $this->relogio->sleep(1);
            $resultado = $this->conferir();

            self::assertSame([EstadoDaConferencia::Falhou, $motivo], [$resultado->estado, $resultado->motivo], $motivo);
            $this->em->clear();
            self::assertSame(SituacaoDaConta::Ativa, $this->conta(601)->getSituacao(), $motivo);
            self::assertSame($anterior->getId(), self::getContainer()->get(MedConferenciaDiariaRepository::class)->ultimaBoa()?->getId(), $motivo);
        }
        self::assertSame([], $this->correcoes());
        self::assertSame([['warning', 'med_api.conferencia_recusada', ['status' => 401]]], $this->registros, 'só o 401 vai ao registro de segurança');
        self::assertSame(3, (int) $this->conexaoDoBanco()->fetchOne("SELECT COUNT(*) FROM med_conferencia_diaria WHERE estado = 'falhou'"));
    }

    #[TestDox('8. paginação: o pedido seguinte leva depois=<proximo>; o GET sai assinado com o caminho e a consulta exatos e o corpo vazio')]
    public function testPaginacaoEAssinatura(): void
    {
        $this->paginas = ['contas' => [
            self::pagina('contas', [self::item('conta.atualizada', self::dadosDaConta(701))], 7),
            self::pagina('contas', [self::item('conta.atualizada', self::dadosDaConta(702))], 'pag-2.b~x'),
            self::pagina('contas', [self::item('conta.atualizada', self::dadosDaConta(703))]),
        ]];

        $resultado = $this->conferir();

        self::assertSame([EstadoDaConferencia::Boa, 3, 3], [$resultado->estado, $resultado->itensLidos, $resultado->correcoes]);
        $contas = array_values(array_filter($this->chamadas, static fn (array $c): bool => $c['secao'] === 'contas'));
        self::assertSame([
            self::CAMINHO . '?secao=contas&limite=500',
            self::CAMINHO . '?secao=contas&depois=7&limite=500',
            self::CAMINHO . '?secao=contas&depois=pag-2.b~x&limite=500',
        ], array_column($contas, 'caminho'));
        self::assertSame(self::URL . self::CAMINHO . '?secao=usuarios&limite=500', $this->chamadas[3]['url']);
        $mensagens = [];
        foreach ($this->chamadas as $chamada) {
            $this->assertAssinada($chamada);
            $mensagens[] = $chamada['cabecalhos']['x-bluejus-mensagem'];
        }
        self::assertCount(9, array_unique($mensagens), 'uma mensagem nova por pedido');
    }

    #[TestDox('9. fato mais novo que a leitura não é desfeito nem removido pela conferência')]
    public function testFatoMaisNovoQueALeituraFica(): void
    {
        $this->contaNoEspelho(801, [], '2026-12-11 10:30:00');
        $this->contaNoEspelho(802, [], '2026-12-11 10:30:00');
        $this->paginas = ['contas' => [self::pagina('contas', [self::item('conta.atualizada', self::dadosDaConta(801, ['situacaoDaConta' => 'suspensa']))])]];

        $resultado = $this->conferir();

        self::assertSame([EstadoDaConferencia::Boa, 0], [$resultado->estado, $resultado->correcoes]);
        $this->em->clear();
        self::assertSame(SituacaoDaConta::Ativa, $this->conta(801)->getSituacao(), 'o fato chegou depois da leitura: não mexe');
        self::assertSame(802, $this->conta(802)->getIdNoMed(), 'criada depois da leitura: não sai');
    }

    #[TestDox('9b. chamado e indicação com fato mais novo que a leitura: não são desfeitos nem removidos')]
    public function testChamadoEIndicacaoMaisNovosQueALeituraFicam(): void
    {
        $conta = $this->contaNoEspelho(803);
        foreach ([1, 2] as $id) {
            $this->chamadoNoEspelho($conta, $id, '2026-12-11 10:30:00');
            $this->indicacaoNoEspelho($conta, $id, '2026-12-11 10:30:00');
        }
        $this->paginas = [
            'contas' => [self::pagina('contas', [self::item('conta.atualizada', self::dadosDaConta(803))])],
            'chamados' => [self::pagina('chamados', [self::item('chamado.atualizado', self::dadosDoChamado(803, ['situacao' => 'respondido']))])],
            'indicacoes' => [self::pagina('indicacoes', [self::item('indicacao.atualizada', self::dadosDaIndicacao(803, ['situacao' => 'conta_criada']))])],
        ];

        $resultado = $this->conferir();

        self::assertSame([EstadoDaConferencia::Boa, 0], [$resultado->estado, $resultado->correcoes]);
        $banco = $this->conexaoDoBanco();
        self::assertSame(['em_analise', 'em_analise'], $banco->fetchFirstColumn('SELECT situacao FROM med_chamado ORDER BY id_no_med'), 'o 1 não volta, o 2 não sai');
        self::assertSame(['convite_enviado', 'convite_enviado'], $banco->fetchFirstColumn('SELECT situacao FROM med_indicacao ORDER BY id_no_med'));
    }

    #[TestDox('9c. artigo com fato mais novo que a leitura: não é desfeito nem removido; o criado depois da leitura fica')]
    public function testArtigoMaisNovoQueALeituraFica(): void
    {
        $conta = $this->contaNoEspelho(804);
        foreach ([1, 2] as $id) {
            $this->artigoNoEspelho($conta, $id, '2026-12-11 10:30:00');
        }
        $this->paginas = [
            'contas' => [self::pagina('contas', [self::item('conta.atualizada', self::dadosDaConta(804))])],
            'artigos' => [self::pagina('artigos', [self::item('artigo.atualizado', self::dadosDoArtigo(804, ['situacao' => 'bloqueado', 'motivo' => 'superlativo']))])],
        ];

        $resultado = $this->conferir();

        self::assertSame([EstadoDaConferencia::Boa, 0], [$resultado->estado, $resultado->correcoes]);
        self::assertSame(['publicado', 'publicado'], $this->conexaoDoBanco()->fetchFirstColumn('SELECT situacao FROM med_artigo ORDER BY id_no_med'), 'o 1 não é desfeito, o 2 não sai');
    }

    #[TestDox('9d. artigo igual ao espelho, com resultado da conferência e data: zero correção')]
    public function testArtigoIgualGeraZeroCorrecao(): void
    {
        $conta = $this->contaNoEspelho(805);
        $this->artigoNoEspelho($conta);
        $this->conexaoDoBanco()->executeStatement("UPDATE med_artigo SET resultado_da_conferencia = 'a_revisar', motivo = NULL");
        $this->em->clear();
        $this->paginas = [
            'contas' => [self::pagina('contas', [self::item('conta.atualizada', self::dadosDaConta(805))])],
            'artigos' => [self::pagina('artigos', [self::item('artigo.atualizado', self::dadosDoArtigo(805, ['resultadoDaConferencia' => 'a_revisar']))])],
        ];

        $resultado = $this->conferir();

        self::assertSame([EstadoDaConferencia::Boa, 0], [$resultado->estado, $resultado->correcoes]);
        self::assertSame([], $this->correcoes());
    }

    #[TestDox('10. sem conexão configurada: o comando sai OK com o aviso, nenhuma chamada e nenhuma linha de conferência')]
    public function testSemConexao(): void
    {
        $tester = new CommandTester(new ConferirEspelhoDoMedCommand($this->useCase(new ConexaoComOMed('', '', ''))));
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('O Med ainda não está conectado.', $tester->getDisplay());

        $doContainer = new CommandTester((new Application(self::$kernel))->find('app:master-med:conferir'));
        self::assertSame(Command::SUCCESS, $doContainer->execute([]), 'a suíte não tem MED_API_URL');
        self::assertStringContainsString('O Med ainda não está conectado.', $doContainer->getDisplay());

        self::assertSame([], $this->chamadas);
        self::assertSame(0, (int) $this->conexaoDoBanco()->fetchOne('SELECT COUNT(*) FROM med_conferencia_diaria'));
    }

    #[TestDox('11. retenção: a conferência de 181 dias atrás sai com as correções; a de 179 fica')]
    public function testRetencao(): void
    {
        $velha = $this->conferenciaDeDiasAtras(181);
        $this->em->persist(new MedCorrecaoDaConferencia($velha, SecaoDaConferencia::Contas, 1, TipoDaCorrecao::Campo, new \DateTimeImmutable('2026-06-13 04:41:00'), 1, 'uf'));
        $recente = $this->conferenciaDeDiasAtras(179);
        $this->em->flush();
        $idDaVelha = $velha->getId();

        $resultado = $this->conferir();

        self::assertSame([EstadoDaConferencia::Boa, 1], [$resultado->estado, $resultado->apagadas]);
        $banco = $this->conexaoDoBanco();
        self::assertSame(0, (int) $banco->fetchOne('SELECT COUNT(*) FROM med_conferencia_diaria WHERE id = ?', [$idDaVelha]));
        self::assertSame(0, (int) $banco->fetchOne('SELECT COUNT(*) FROM med_correcao_da_conferencia WHERE conferencia_id = ?', [$idDaVelha]), 'as correções foram junto');
        self::assertSame(1, (int) $banco->fetchOne('SELECT COUNT(*) FROM med_conferencia_diaria WHERE id = ?', [$recente->getId()]));
        self::assertSame(2, (int) $banco->fetchOne('SELECT COUNT(*) FROM med_conferencia_diaria'), 'a de 179 dias e a de hoje');
    }

    #[TestDox('12. a ligação das ordens recebe ultimaConferenciaEm e o total de correções da conferência boa')]
    public function testIntegracaoDasOrdensRecebeAConferencia(): void
    {
        $agora = new \DateTimeImmutable('2026-12-01 09:00:00');
        $this->em->persist(new MedIntegracao($this->ambiente('MED_ORDENS_CHAVE_ID'), SentidoDaIntegracao::Ordens, $agora, $agora));
        $this->em->flush();
        $this->paginas = ['contas' => [self::pagina('contas', [
            self::item('conta.atualizada', self::dadosDaConta(901)),
            self::item('conta.atualizada', self::dadosDaConta(902)),
        ])]];

        $this->conferir();

        $this->em->clear();
        $integracao = $this->integracaoDasOrdens();
        self::assertNotNull($integracao);
        self::assertSame(['2026-12-11 10:00:00', 2, EstadoDaIntegracao::Ativa], [$integracao->getUltimaConferenciaEm()?->format('Y-m-d H:i:s'), $integracao->getCorrecoesDaUltimaConferencia(), $integracao->getEstado()]);
        self::assertSame(1, (int) $this->conexaoDoBanco()->fetchOne('SELECT COUNT(*) FROM med_integracao'), 'atualiza a linha que existe, sem criar outra');
    }

    #[TestDox('13. a tarefa está na agenda: app:master-med:conferir às 4h40 de Brasília')]
    public function testTarefaNaAgenda(): void
    {
        self::assertSame(['comando' => 'app:master-med:conferir --no-interaction', 'cron' => '40 4 * * *'], AgendaDeTarefas::tarefas()['app:master-med:conferir'] ?? null);
        self::assertSame('America/Sao_Paulo', AgendaDeTarefas::FUSO);
    }

    #[TestDox('14. erro inesperado na aplicação (o banco fecha o EntityManager): nada aplicado, conferência falhou com erro_ao_aplicar e o comando sai com falha')]
    public function testErroInesperadoNaoDeixaRodando(): void
    {
        $this->contaNoEspelho(1001);
        $this->paginas = [
            'contas' => [self::pagina('contas', [self::item('conta.atualizada', self::dadosDaConta(1001, ['situacaoDaConta' => 'suspensa']))])],
            'consumo' => [self::pagina('consumo', [self::item('consumo.do_mes', self::dadosDoConsumo(1001))])],
        ];
        $consumos = $this->createMock(MedConsumoDoMesRepository::class);
        $consumos->method('daContaNoMes')->willReturnCallback(function (): never {
            $this->em->close();

            throw new \RuntimeException('falha de banco com dado sigiloso');
        });
        $console = new Console();
        $console->setAutoExit(false);
        $console->addCommand(new ConferirEspelhoDoMedCommand($this->useCase($this->conexao(), $consumos)));
        $tester = new ApplicationTester($console);

        self::assertSame(Command::FAILURE, $tester->run(['command' => 'app:master-med:conferir']));

        $banco = $this->conexaoDoBanco();
        self::assertSame(['falhou', 'erro_ao_aplicar'], array_values($banco->fetchAssociative('SELECT estado, motivo FROM med_conferencia_diaria') ?: []));
        self::assertSame('ativa', $banco->fetchOne('SELECT situacao FROM med_conta WHERE id_no_med = 1001'), 'a transação voltou inteira');
        self::assertSame([], $this->correcoes());
        self::assertNull(self::getContainer()->get(MedConferenciaDiariaRepository::class)->ultimaBoa());
    }

    #[TestDox('15. limites da conta vêm do mês mais recente do retrato, mesmo com o mais novo primeiro')]
    public function testLimitesDoMesMaisRecente(): void
    {
        $this->contaNoEspelho(1101);
        $this->paginas = ['contas' => [self::pagina('contas', [self::item('conta.atualizada', self::dadosDaConta(1101))])], 'consumo' => [self::pagina('consumo', [
            self::item('consumo.do_mes', self::dadosDoConsumo(1101, ['mes' => '2026-12', 'limiteDeUsuarios' => 7])),
            self::item('consumo.do_mes', self::dadosDoConsumo(1101, ['mes' => '2026-11', 'limiteDeUsuarios' => 4])),
        ])]];

        $resultado = $this->conferir();

        self::assertSame([EstadoDaConferencia::Boa, 3], [$resultado->estado, $resultado->correcoes], json_encode($this->correcoes(), \JSON_THROW_ON_ERROR));
        $this->em->clear();
        self::assertSame(7, $this->conta(1101)->getLimiteDeUsuarios());
        self::assertSame([
            ['consumo', 1101, 'criado', 1101, null],
            ['consumo', 1101, 'campo', 1101, 'limiteDeUsuarios'],
            ['consumo', 1101, 'criado', 1101, null],
        ], $this->correcoes());
    }

    #[TestDox('16. motivosDoSite comparados como conjunto: a ordem não gera correção; com outra diferença, grava a ordem do Med')]
    public function testMotivosDoSiteComoConjunto(): void
    {
        $this->contaNoEspelho(1201, ['motivosDoSite' => ['registro_pendente', 'master']]);
        $this->contaNoEspelho(1202, ['motivosDoSite' => ['a', 'b']]);
        $this->paginas = ['contas' => [self::pagina('contas', [
            self::item('conta.atualizada', self::dadosDaConta(1201, ['motivosDoSite' => ['master', 'registro_pendente']])),
            self::item('conta.atualizada', self::dadosDaConta(1202, ['motivosDoSite' => ['b', 'a'], 'questionario' => 90])),
        ])]];

        $resultado = $this->conferir();

        self::assertSame([EstadoDaConferencia::Boa, 1], [$resultado->estado, $resultado->correcoes]);
        self::assertSame([['contas', 1202, 'campo', 1202, 'questionario']], $this->correcoes());
        $this->em->clear();
        self::assertSame(['registro_pendente', 'master'], $this->conta(1201)->getMotivosDoSite(), 'sem correção, nada é gravado');
        self::assertSame(['b', 'a'], $this->conta(1202)->getMotivosDoSite(), 'o valor gravado é o do Med');
    }

    #[TestDox('17. tetos: itens no total, páginas por seção e memória do processo abandonam com retrato_grande_demais')]
    public function testTetosDoRetrato(): void
    {
        $tresContas = array_map(static fn (int $id): array => self::item('conta.atualizada', self::dadosDaConta($id)), [1301, 1302, 1303]);
        $casos = [
            'itens' => [[2], [self::pagina('contas', $tresContas)]],
            'páginas' => [[100, 2], [self::pagina('contas', [], 1), self::pagina('contas', [], 2), self::pagina('contas', [])]],
            'memória' => [[100, 100, -1], [self::pagina('contas', [])]],
        ];

        foreach ($casos as $caso => [$tetos, $paginas]) {
            $this->paginas = ['contas' => $paginas];
            $this->relogio->sleep(1);
            $resultado = $this->useCase($this->conexao(), null, $tetos)->executar();

            self::assertSame([EstadoDaConferencia::Abandonada, 'retrato_grande_demais'], [$resultado->estado, $resultado->motivo], $caso);
        }
        self::assertSame(0, (int) $this->conexaoDoBanco()->fetchOne('SELECT COUNT(*) FROM med_conta'));
        self::assertSame(['1'], array_values(array_filter(array_column($this->chamadas, 'depois'))), 'a terceira página nem foi pedida');
    }

    #[TestDox('18. o comando sai com FAILURE na conferência abandonada e na que falhou')]
    public function testComandoSaiComFalha(): void
    {
        $tester = new CommandTester(new ConferirEspelhoDoMedCommand($this->useCase($this->conexao())));
        $this->paginas = ['contas' => [self::pagina('contas', [self::item('conta.criada', self::dadosDaConta(1401))])]];
        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('abandonada (tipo_invalido)', $tester->getDisplay());

        $this->relogio->sleep(1);
        $this->paginas = ['contas' => [new MockResponse('', ['http_code' => 503])]];
        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('falhou (http_503)', $tester->getDisplay());
    }

    #[TestDox('19. usuário de conta ausente do espelho e do retrato é ignorado: conta na soma, sem correção nem linha')]
    public function testUsuarioDeContaAusenteIgnorado(): void
    {
        $this->paginas = ['usuarios' => [self::pagina('usuarios', [self::item('usuario.atualizado', self::dadosDoUsuario(1999, 5))])]];

        $resultado = $this->conferir();

        self::assertSame([EstadoDaConferencia::Boa, 1, 0], [$resultado->estado, $resultado->itensLidos, $resultado->correcoes]);
        self::assertSame(0, (int) $this->conexaoDoBanco()->fetchOne('SELECT COUNT(*) FROM med_usuario'));
        self::assertSame([], $this->correcoes());
    }

    #[TestDox('20. conferência rodando há mais de uma hora (processo que caiu) vira falhou com processo_interrompido; a recente fica')]
    public function testConferenciaPresaViraInterrompida(): void
    {
        $agora = $this->relogio->now();
        $antiga = new MedConferenciaDiaria($agora->setTime(0, 0), $agora->modify('-61 minutes'));
        $recente = new MedConferenciaDiaria($agora->setTime(0, 0), $agora->modify('-30 minutes'));
        $this->em->persist($antiga);
        $this->em->persist($recente);
        $this->em->flush();
        [$idDaAntiga, $idDaRecente] = [$antiga->getId(), $recente->getId()];

        self::assertSame(EstadoDaConferencia::Boa, $this->conferir()->estado);

        $banco = $this->conexaoDoBanco();
        $estado = static fn (?int $id): array => array_values($banco->fetchAssociative('SELECT estado, motivo FROM med_conferencia_diaria WHERE id = ?', [$id]) ?: []);
        self::assertSame(['falhou', 'processo_interrompido'], $estado($idDaAntiga));
        self::assertSame(['rodando', null], $estado($idDaRecente));
    }

    #[TestDox('21. leitura que passa do prazo falha com prazo_esgotado, sem pedir a página seguinte')]
    public function testLeituraComPrazoEsgotado(): void
    {
        $this->paginas = ['contas' => [self::pagina('contas', [], 1), self::pagina('contas', [])]];
        $useCase = $this->useCase($this->conexao(), null, [3 => -1]);

        $resultado = $useCase->executar();

        self::assertSame([EstadoDaConferencia::Falhou, 'prazo_esgotado'], [$resultado->estado, $resultado->motivo]);
        self::assertSame([], $this->chamadas, 'nenhuma página pedida depois do prazo');
    }

    private function conferir(): ResultadoDaConferencia
    {
        return $this->useCase($this->conexao())->executar();
    }

    /** @param array{0?: int, 1?: int, 2?: int, 3?: int} $tetos itens, páginas por seção, memória e prazo do leitor */
    private function useCase(ConexaoComOMed $conexao, ?MedConsumoDoMesRepository $consumos = null, array $tetos = []): ConferirEspelhoDoMedUseCase
    {
        $c = self::getContainer();
        $leitor = new LeitorDoRetratoDoMed(
            $this->http(),
            $conexao,
            new AssinaturaDoMed(),
            new ListaFechadaDosFatos(),
            $this->relogio,
            $tetos[0] ?? LeitorDoRetratoDoMed::TETO_DE_ITENS,
            $tetos[1] ?? LeitorDoRetratoDoMed::TETO_DE_PAGINAS_POR_SECAO,
            $tetos[2] ?? LeitorDoRetratoDoMed::TETO_DE_MEMORIA,
            $tetos[3] ?? LeitorDoRetratoDoMed::PRAZO_DA_LEITURA,
        );

        return new ConferirEspelhoDoMedUseCase(
            $conexao,
            $leitor,
            new PlanejadorDaConferencia($c->get(MedContaRepository::class), $c->get(MedUsuarioRepository::class), $c->get(MedChamadoRepository::class), $c->get(MedIndicacaoRepository::class), $c->get(MedArtigoRepository::class)),
            new ConferidorDeContasDoMed($this->em),
            new ConferidorDeUsuariosDoMed($this->em),
            new ConferidorDeConsumoDoMed($consumos ?? $c->get(MedConsumoDoMesRepository::class), $this->em),
            new ConferidorDeChamadosDoMed($this->em),
            new ConferidorDeIndicacoesDoMed($this->em),
            new ConferidorDeArtigosDoMed($this->em),
            $c->get(MedConferenciaDiariaRepository::class),
            $c->get(MedIntegracaoRepository::class),
            new RegistroDeSegurancaDoMed($this->logger()),
            $c->get(EscopoDeAuditoriaDePlataforma::class),
            $this->em,
            $c->get(ManagerRegistry::class),
            $this->relogio,
        );
    }

    private function http(): MockHttpClient
    {
        return new MockHttpClient(function (string $metodo, string $url, array $opcoes): MockResponse {
            $cabecalhos = [];
            foreach ($opcoes['normalized_headers'] as $nome => $linhas) {
                $cabecalhos[$nome] = substr((string) $linhas[0], \strlen($nome) + 2);
            }
            $caminho = substr($url, \strlen(self::URL));
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $consulta);
            $secao = (string) ($consulta['secao'] ?? '');
            $this->chamadas[] = [
                'url' => $url,
                'metodo' => $metodo,
                'secao' => $secao,
                'depois' => isset($consulta['depois']) ? (string) $consulta['depois'] : null,
                'caminho' => $caminho,
                'cabecalhos' => $cabecalhos,
                'corpo' => (string) ($opcoes['body'] ?? ''),
                'limites' => [$opcoes['timeout'] ?? null, $opcoes['max_duration'] ?? null, $opcoes['max_redirects'] ?? null],
            ];
            $resposta = ($this->paginas[$secao] ?? []) === [] ? self::pagina($secao, []) : array_shift($this->paginas[$secao]);

            return $resposta instanceof MockResponse ? $resposta : new MockResponse($resposta);
        });
    }

    /** @param array<string, mixed> $chamada */
    private function assertAssinada(array $chamada): void
    {
        $cabecalhos = $chamada['cabecalhos'];
        $instante = $cabecalhos['x-bluejus-instante'];
        $texto = implode("\n", [$instante, $cabecalhos['x-bluejus-mensagem'], 'GET', $chamada['caminho'], hash('sha256', '')]);
        self::assertSame('GET', $chamada['metodo']);
        self::assertSame('', $chamada['corpo']);
        self::assertSame(self::URL . $chamada['caminho'], $chamada['url']);
        self::assertSame($this->ambiente('MED_ORDENS_CHAVE_ID'), $cabecalhos['x-bluejus-chave']);
        self::assertSame('2026-12-11T13:00:00Z', $instante, 'agora em UTC');
        self::assertMatchesRegularExpression(self::PADRAO_UUID_V4, $cabecalhos['x-bluejus-mensagem']);
        self::assertSame(hash_hmac('sha256', $texto, $this->ambiente('MED_ORDENS_SEGREDO')), $cabecalhos['x-bluejus-assinatura']);
        self::assertSame([30.0, 60.0, 0], $chamada['limites'], 'timeout 30, max_duration 60, sem redirecionamento');
    }

    private function logger(): AbstractLogger
    {
        $registros = &$this->registros;

        return new class ($registros) extends AbstractLogger {
            /** @param list<array{string, string, array<mixed>}> $registros */
            public function __construct(private array &$registros)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->registros[] = [(string) $level, (string) $message, $context];
            }
        };
    }

    /**
     * @param list<array<string, mixed>> $itens
     */
    private static function pagina(string $secao, array $itens, int|string|null $proximo = null): string
    {
        return json_encode(['versao' => 1, 'secao' => $secao, 'itens' => $itens, 'proximo' => $proximo], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param array<string, mixed> $dados
     *
     * @return array{tipo: string, dados: array<string, mixed>}
     */
    private static function item(string $tipo, array $dados): array
    {
        return ['tipo' => $tipo, 'dados' => $dados];
    }

    /**
     * @param array<string, mixed> $muda
     *
     * @return array<string, mixed>
     */
    private static function dadosDaConta(int $id, array $muda = []): array
    {
        return array_merge([
            'id' => $id,
            'nomeDoMedico' => 'Dra. Conta ' . $id,
            'especialidade' => 'Cardiologia',
            'cidade' => null,
            'uf' => 'SP',
            'modalidade' => 'presencial',
            'agenda' => 'aberta',
            'enderecoDoSite' => 'conta' . $id . '.bluejus.com.br',
            'situacaoDoSite' => 'publicado',
            'motivosDoSite' => [],
            'situacaoDaConta' => 'ativa',
            'questionario' => 80,
            'criadaEm' => '2026-11-01',
            'ultimoAcesso' => '2026-12-09',
        ], $muda);
    }

    /**
     * @param array<string, mixed> $muda
     *
     * @return array<string, mixed>
     */
    private static function dadosDoUsuario(int $conta, int $id, array $muda = []): array
    {
        return array_merge(['id' => $id, 'conta' => $conta, 'nome' => 'Usuária ' . $id, 'papel' => 'secretaria', 'situacao' => 'ativo'], $muda);
    }

    /**
     * @param array<string, mixed> $muda
     *
     * @return array<string, mixed>
     */
    private static function dadosDoConsumo(int $conta, array $muda = []): array
    {
        return array_merge([
            'conta' => $conta,
            'mes' => '2026-12',
            'atendimentos' => 10,
            'documentos' => 4,
            'armazenamentoUsadoBytes' => 2048,
            'armazenamentoLimiteBytes' => null,
            'usuarios' => 1,
            'limiteDeUsuarios' => 3,
        ], $muda);
    }

    /**
     * @param array<string, mixed> $muda
     *
     * @return array<string, mixed>
     */
    private static function dadosDoChamado(int $conta, array $muda = [], int $id = 1): array
    {
        return $muda + ['id' => $id, 'conta' => $conta, 'tipo' => 'duvida', 'assunto' => 'Acesso', 'abertoEm' => '2026-12-10T12:00:00Z', 'situacao' => 'em_analise', 'minutos' => null, 'valorDaHoraCentavos' => null, 'aprovadoEm' => null];
    }

    /**
     * @param array<string, mixed> $muda
     *
     * @return array<string, mixed>
     */
    private static function dadosDoArtigo(int $conta, array $muda = [], int $id = 1): array
    {
        return $muda + ['id' => $id, 'conta' => $conta, 'titulo' => 'Título', 'autor' => 'Dra. Autora', 'data' => '2026-12-01', 'resultadoDaConferencia' => null, 'motivo' => null, 'situacao' => 'publicado'];
    }

    /**
     * @param array<string, mixed> $muda
     *
     * @return array<string, mixed>
     */
    private static function dadosDaIndicacao(int $conta, array $muda = [], int $id = 1): array
    {
        return $muda + ['id' => $id, 'conta' => $conta, 'nomeDoIndicado' => 'Fulano', 'data' => '2026-12-01', 'situacao' => 'convite_enviado'];
    }

    /** @param array<string, mixed> $muda */
    private function contaNoEspelho(int $id, array $muda = [], string $instante = self::ANTES): MedConta
    {
        $momento = new \DateTimeImmutable($instante);
        $fato = new FatoDoMed('', 1, 'conta.atualizada', $momento, self::dadosDaConta($id, $muda));
        $conta = MedConta::doRetrato(RetratoDaConta::doFato($fato), $momento, new \DateTimeImmutable(self::ANTES));
        $conta->definirLimites(null, 3, new \DateTimeImmutable(self::ANTES));
        $this->em->persist($conta);
        $this->em->flush();

        return $conta;
    }

    private function usuarioNoEspelho(MedConta $conta, int $id): void
    {
        $antes = new \DateTimeImmutable(self::ANTES);
        $this->em->persist(new MedUsuario($conta, $id, 'Usuária ' . $id, PapelDoUsuario::Secretaria, SituacaoDoUsuario::Ativo, $antes, $antes, $antes));
        $this->em->flush();
    }

    private function chamadoNoEspelho(MedConta $conta, int $id = 1, string $instante = self::ANTES): void
    {
        $antes = new \DateTimeImmutable($instante);
        $retrato = RetratoDoChamado::doFato(new FatoDoMed('', 1, 'chamado.atualizado', $antes, self::dadosDoChamado($conta->getIdNoMed(), [], $id)));
        $this->em->persist(MedChamado::doRetrato($conta, $retrato, $antes, $antes));
        $this->em->flush();
    }

    private function artigoNoEspelho(MedConta $conta, int $id = 1, string $instante = self::ANTES): void
    {
        $antes = new \DateTimeImmutable($instante);
        $retrato = RetratoDoArtigo::doFato(new FatoDoMed('', 1, 'artigo.atualizado', $antes, self::dadosDoArtigo($conta->getIdNoMed(), [], $id)));
        $this->em->persist(MedArtigo::doRetrato($conta, $retrato, $antes, $antes));
        $this->em->flush();
    }

    private function indicacaoNoEspelho(MedConta $conta, int $id = 1, string $instante = self::ANTES): void
    {
        $antes = new \DateTimeImmutable($instante);
        $retrato = RetratoDaIndicacao::doFato(new FatoDoMed('', 1, 'indicacao.atualizada', $antes, self::dadosDaIndicacao($conta->getIdNoMed(), [], $id)));
        $this->em->persist(MedIndicacao::doRetrato($conta, $retrato, $antes, $antes));
        $this->em->flush();
    }

    private function consumoNoEspelho(MedConta $conta): void
    {
        $antes = new \DateTimeImmutable(self::ANTES);
        $this->em->persist(new MedConsumoDoMes($conta, '2026-12', $antes, $antes, $antes, 10, 4, 2048, 1));
        $this->em->flush();
    }

    private function conferenciaDeDiasAtras(int $dias): MedConferenciaDiaria
    {
        $dia = new \DateTimeImmutable(\sprintf('2026-12-11 -%d days', $dias));
        $conferencia = new MedConferenciaDiaria($dia, $dia->setTime(4, 40));
        $this->em->persist($conferencia);

        return $conferencia;
    }

    private function conta(int $idNoMed): MedConta
    {
        $conta = self::getContainer()->get(MedContaRepository::class)->porIdNoMed('med', $idNoMed);
        self::assertNotNull($conta);

        return $conta;
    }

    private function usuario(MedConta $conta, int $idNoMed): MedUsuario
    {
        $usuario = self::getContainer()->get(MedUsuarioRepository::class)->daContaPeloIdNoMed($conta, $idNoMed);
        self::assertNotNull($usuario);

        return $usuario;
    }

    private function consumo(MedConta $conta): MedConsumoDoMes
    {
        $consumo = self::getContainer()->get(MedConsumoDoMesRepository::class)->daContaNoMes($conta, '2026-12');
        self::assertNotNull($consumo);

        return $consumo;
    }

    /** @return list<array{string, int, string, ?int, ?string}> seção, idNoMed, tipo, conta e campo, na ordem gravada */
    private function correcoes(): array
    {
        return array_map(
            static fn (array $l): array => [$l['secao'], (int) $l['id_no_med'], $l['tipo_da_correcao'], $l['conta_id_no_med'] === null ? null : (int) $l['conta_id_no_med'], $l['campo']],
            $this->conexaoDoBanco()->fetchAllAssociative('SELECT secao, id_no_med, tipo_da_correcao, conta_id_no_med, campo FROM med_correcao_da_conferencia ORDER BY id'),
        );
    }

    /** @return array<string, mixed> */
    private function ultimaConferencia(): array
    {
        $linha = $this->conexaoDoBanco()->fetchAssociative('SELECT * FROM med_conferencia_diaria ORDER BY id DESC LIMIT 1');
        self::assertIsArray($linha);

        return $linha;
    }

    private function integracaoDasOrdens(): ?MedIntegracao
    {
        return self::getContainer()->get(MedIntegracaoRepository::class)->daChaveENoSentido($this->ambiente('MED_ORDENS_CHAVE_ID'), SentidoDaIntegracao::Ordens);
    }

    private function conexao(): ConexaoComOMed
    {
        return new ConexaoComOMed(self::URL, $this->ambiente('MED_ORDENS_CHAVE_ID'), $this->ambiente('MED_ORDENS_SEGREDO'));
    }

    private function conexaoDoBanco(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function ambiente(string $nome): string
    {
        $valor = $_ENV[$nome] ?? $_SERVER[$nome] ?? getenv($nome);
        self::assertIsString($valor);
        self::assertNotSame('', $valor);

        return $valor;
    }
}
