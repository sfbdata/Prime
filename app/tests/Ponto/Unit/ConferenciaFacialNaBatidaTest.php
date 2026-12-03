<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Master\Entity\RecursoEstado;
use App\Master\Repository\ContasDoSistemaRepository;
use App\Master\Repository\RecursoEstadoRepository;
use App\Master\Service\RecursosDoSistema;
use App\Master\Service\RegraDosMasters;
use App\Ponto\DTO\ConferenciaFacialOutput;
use App\Ponto\DTO\DadosDoComprovante;
use App\Ponto\DTO\FacialDaBatida;
use App\Ponto\Entity\CadastroFacialDoPonto;
use App\Ponto\Entity\ConfiguracaoDoPonto;
use App\Ponto\Entity\RegistroPonto;
use App\Ponto\Exception\CadastroFacialRecusadoException;
use App\Ponto\Facial\AjustesDaFacial;
use App\Ponto\Facial\CadastroFacialRecemFeito;
use App\Ponto\Facial\CofreDoTemplateFacial;
use App\Ponto\Facial\DesafioDaFacial;
use App\Ponto\Facial\ResultadoFacial;
use App\Ponto\Repository\CadastroFacialDoPontoRepository;
use App\Ponto\Repository\ConfiguracaoDoPontoRepository;
use App\Ponto\Service\AcessoAoCadastroFacial;
use App\Ponto\Service\ConferenciaDoRostoNaBatida;
use App\Ponto\Service\FacialDaBatidaNoPedido;
use App\Ponto\Service\FuncoesDoPonto;
use App\Ponto\UseCase\ConferirRegistroSemFacialUseCase;
use App\Ponto\UseCase\RegistrarFacialDaBatidaUseCase;
use App\Ponto\UseCase\RegistrarFacialNaoConferidaUseCase;
use App\Service\PermissionChecker;
use App\Shared\Contract\ConfiguracaoDaPlataforma;
use App\Tests\Ponto\Support\MotorFacialDeTeste;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * A conferência do rosto na batida (M19.1, PR 4): o desafio de uso único, o limite, o motor (dublê), a comparação com o
 * template decifrado, a falha contada sem a batida, o acerto sem gravar; e o que a facial leva para a transação da batida.
 */
#[CoversClass(ConferenciaDoRostoNaBatida::class)]
#[CoversClass(FacialDaBatidaNoPedido::class)]
#[CoversClass(RegistrarFacialDaBatidaUseCase::class)]
#[CoversClass(ConferenciaFacialOutput::class)]
#[CoversClass(FacialDaBatida::class)]
#[Group('ponto')]
final class ConferenciaFacialNaBatidaTest extends TestCase
{
    use TrilhaDoPontoDeTesteTrait;

    private const CHAVE = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    private Tenant $escritorio;
    private User $pessoa;
    private CadastroFacialDoPonto $cadastro;
    private MockClock $relogio;
    private Session $sessao;
    private RateLimiterFactory $limite;

    protected function setUp(): void
    {
        $this->escritorio = new Tenant();
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($this->escritorio, 7);
        $this->pessoa = (new User())->setEmail('ana@teste.com')->setFullName('Ana');
        (new \ReflectionProperty(User::class, 'id'))->setValue($this->pessoa, 70);
        $this->cadastro = CadastroFacialDoPonto::autorizado($this->escritorio, $this->pessoa, 1, null, null, new \DateTimeImmutable('2026-11-20'));
        $this->cadastro->gravarTemplate((new CofreDoTemplateFacial(self::CHAVE))->cifrar(self::rosto(), $this->escritorio, $this->pessoa), 1, CadastroFacialDoPonto::MODELO_SFACE);
        $this->relogio = new MockClock('2026-12-02 09:00:00');
        $this->sessao = new Session(new MockArraySessionStorage());
        $this->limite = new RateLimiterFactory(['id' => 'ponto_facial_tentativas', 'policy' => 'sliding_window', 'limit' => 5, 'interval' => '10 minutes'], new InMemoryStorage());
    }

    #[TestDox('Acerto: "conferido" sem gravar nada, com o lado do desafio entregue ao motor')]
    public function testAcerto(): void
    {
        $motor = MotorFacialDeTeste::aprovando();
        $desafio = $this->desafio();

        $saida = $this->conferencia($motor)->conferir($this->pessoa, $this->escritorio, $this->sessao, $this->pedido($desafio['id']));

        self::assertTrue($saida->conferiu());
        self::assertSame([['lado' => $desafio['lado'], 'quadros' => 6]], $motor->chamadas);
        self::assertSame([0, 0], [$this->cadastro->getTentativas(), $this->cadastro->getFalhasSeguidas()], 'o acerto entra no COMMIT da batida');
    }

    #[TestDox('Rosto diferente do template: falha `rostos_diferentes`, contada já (tentativa, falha e falha seguida)')]
    public function testRostoDiferente(): void
    {
        $motor = new MotorFacialDeTeste(ResultadoFacial::aprovado(array_map(static fn (float $v): float => -$v, self::rosto())));

        $saida = $this->conferencia($motor)->conferir($this->pessoa, $this->escritorio, $this->sessao, $this->pedido($this->desafio()['id']));

        self::assertTrue($saida->recusou());
        self::assertSame([ResultadoFacial::MOTIVO_ROSTOS_DIFERENTES, 1, 422, false], [$saida->motivo, $saida->falhasSeguidas, $saida->status, $saida->batidaNormal]);
        self::assertSame('ponto_servidor.facial.erro.nao_reconhecido.titulo', $saida->chaveDoTitulo);
        self::assertSame([1, 1, 1], [$this->cadastro->getTentativas(), $this->cadastro->getFalhas(), $this->cadastro->getFalhasSeguidas()]);
    }

    #[TestDox('O limiar é o do Master: a mesma similaridade (0,5) confere com 0,363 e falha com 0,600')]
    public function testLimiarDoMaster(): void
    {
        // Um vetor a 60 graus do template: metade na direção dele, o resto numa direção perpendicular.
        $perpendicular = [];
        foreach (array_chunk(self::rosto(), 2) as [$a, $b]) {
            array_push($perpendicular, -$b, $a);
        }
        $vetor = array_map(static fn (float $r, float $p): float => $r * 0.5 + $p * sqrt(0.75), self::rosto(), $perpendicular);
        $motor = new MotorFacialDeTeste(ResultadoFacial::aprovado($vetor));

        self::assertTrue($this->conferencia($motor)->conferir($this->pessoa, $this->escritorio, $this->sessao, $this->pedido($this->desafio()['id']))->conferiu());

        $exigente = $this->conferencia($motor, limiar: '0.600')->conferir($this->pessoa, $this->escritorio, $this->sessao, $this->pedido($this->desafio()['id']));
        self::assertSame(ResultadoFacial::MOTIVO_ROSTOS_DIFERENTES, $exigente->motivo);
    }

    #[TestDox('Recusa da prova de vida: falha com o motivo do motor; na terceira, oferece o "Registrar sem facial"')]
    public function testRecusaDoMotor(): void
    {
        $motor = new MotorFacialDeTeste(ResultadoFacial::recusado(ResultadoFacial::MOTIVO_DESAFIO_NAO_CUMPRIDO));
        $conferencia = $this->conferencia($motor);

        foreach ([1, 2, 3] as $vez) {
            $saida = $conferencia->conferir($this->pessoa, $this->escritorio, $this->sessao, $this->pedido($this->desafio()['id']));
            self::assertSame([ResultadoFacial::MOTIVO_DESAFIO_NAO_CUMPRIDO, $vez, $vez >= 3], [$saida->motivo, $saida->falhasSeguidas, $saida->semFacial()]);
        }
        self::assertSame('ponto_servidor.facial.erro.giro.titulo', $saida->chaveDoTitulo);
    }

    #[TestDox('Motor fora do ar ou template ilegível: indisponível e nenhuma falha contada')]
    public function testIndisponivel(): void
    {
        $saida = $this->conferencia(new MotorFacialDeTeste(ResultadoFacial::indisponivel()))->conferir($this->pessoa, $this->escritorio, $this->sessao, $this->pedido($this->desafio()['id']));
        self::assertTrue($saida->estaIndisponivel());

        $this->cadastro->gravarTemplate('lixo-que-nao-abre', 1, CadastroFacialDoPonto::MODELO_SFACE);
        $saida = $this->conferencia(MotorFacialDeTeste::aprovando())->conferir($this->pessoa, $this->escritorio, $this->sessao, $this->pedido($this->desafio()['id']));
        self::assertTrue($saida->estaIndisponivel());
        self::assertSame([0, 0], [$this->cadastro->getTentativas(), $this->cadastro->getFalhas()]);
    }

    #[TestDox('Desafio vencido, de outro id ou reusado: recusa `desafio`, o motor não é chamado e nada conta')]
    public function testDesafio(): void
    {
        $motor = MotorFacialDeTeste::aprovando();
        $conferencia = $this->conferencia($motor);

        $vencido = $this->desafio();
        $this->relogio->sleep(DesafioDaFacial::VALIDADE_EM_SEGUNDOS + 1);
        self::assertSame(ConferenciaFacialOutput::MOTIVO_DESAFIO, $conferencia->conferir($this->pessoa, $this->escritorio, $this->sessao, $this->pedido($vencido['id']))->motivo);

        $this->desafio();
        self::assertSame(ConferenciaFacialOutput::MOTIVO_DESAFIO, $conferencia->conferir($this->pessoa, $this->escritorio, $this->sessao, $this->pedido(str_repeat('0', 32)))->motivo);

        $usado = $this->desafio();
        self::assertTrue($conferencia->conferir($this->pessoa, $this->escritorio, $this->sessao, $this->pedido($usado['id']))->conferiu());
        self::assertSame(ConferenciaFacialOutput::MOTIVO_DESAFIO, $conferencia->conferir($this->pessoa, $this->escritorio, $this->sessao, $this->pedido($usado['id']))->motivo);

        self::assertCount(1, $motor->chamadas);
        self::assertSame([0, 0], [$this->cadastro->getTentativas(), $this->cadastro->getFalhas()]);
    }

    #[TestDox('Sexta tentativa em 10 minutos: 429 com a batida pelo sistema, sem chamar o motor')]
    public function testLimite(): void
    {
        $motor = new MotorFacialDeTeste(ResultadoFacial::recusado(ResultadoFacial::MOTIVO_SEM_ROSTO));
        $conferencia = $this->conferencia($motor);
        for ($i = 0; $i < 5; ++$i) {
            $conferencia->conferir($this->pessoa, $this->escritorio, $this->sessao, $this->pedido($this->desafio()['id']));
        }

        $saida = $conferencia->conferir($this->pessoa, $this->escritorio, $this->sessao, $this->pedido($this->desafio()['id']));

        self::assertSame([ConferenciaFacialOutput::MOTIVO_LIMITE, 429, true], [$saida->motivo, $saida->status, $saida->batidaNormal]);
        self::assertCount(5, $motor->chamadas);
    }

    #[TestDox('Quadros fora da forma: recusa sem consumir o desafio, sem limite e sem motor')]
    public function testQuadrosInvalidos(): void
    {
        $motor = MotorFacialDeTeste::aprovando();
        $desafio = $this->desafio();

        $saida = $this->conferencia($motor)->conferir($this->pessoa, $this->escritorio, $this->sessao, ['desafio' => $desafio['id'], 'quadros' => ['nao-e-jpeg']]);

        self::assertSame(ResultadoFacial::MOTIVO_QUADROS_INVALIDOS, $saida->motivo);
        self::assertSame([], $motor->chamadas);
        self::assertTrue($this->conferencia($motor)->conferir($this->pessoa, $this->escritorio, $this->sessao, $this->pedido($desafio['id']))->conferiu(), 'o desafio continuou valendo');
    }

    #[TestDox('A facial não se aplica (sem template, recusou, desligada, motor ou cofre sem configuração): 422 com a batida pelo sistema, sem motor')]
    public function testNaoSeAplica(): void
    {
        $motor = MotorFacialDeTeste::aprovando();
        $semTemplate = CadastroFacialDoPonto::autorizado($this->escritorio, $this->pessoa, 1, null, null, new \DateTimeImmutable('2026-11-20'));
        $recusado = CadastroFacialDoPonto::recusado($this->escritorio, $this->pessoa, 1, null, null, new \DateTimeImmutable('2026-11-20'));

        $casos = [
            ['sem_cadastro', $this->conferencia($motor, cadastro: $semTemplate)],
            ['sem_cadastro', $this->conferencia($motor, cadastro: $recusado)],
            ['sem_cadastro', $this->conferencia($motor, semCadastro: true)],
            ['desligada', $this->conferencia($motor, global: false)],
            ['indisponivel', $this->conferencia($motor, cofre: new CofreDoTemplateFacial(''))],
            ['indisponivel', $this->conferencia(new MotorFacialDeTeste(ResultadoFacial::indisponivel(), configurado: false))],
        ];
        foreach ($casos as [$motivo, $conferencia]) {
            $saida = $conferencia->conferir($this->pessoa, $this->escritorio, $this->sessao, $this->pedido($this->desafio()['id']));
            self::assertSame([$motivo, 422, true], [$saida->motivo, $saida->status, $saida->batidaNormal], $motivo);
        }
        self::assertSame([], $motor->chamadas);
    }

    #[TestDox('Decisão da batida: rosto conferido vira o método facial; motor fora do ar vira o evento `indisponivel`; recusa não grava')]
    public function testDecisaoDaConferencia(): void
    {
        $conferida = $this->decisao(MotorFacialDeTeste::aprovando())->decidir($this->pessoa, $this->escritorio, $this->sessao, ['facial' => $this->pedido($this->desafio()['id'])], false);
        self::assertTrue($conferida->conferida);
        self::assertSame(DadosDoComprovante::METODO_FACIAL, $conferida->metodo());

        $fora = $this->decisao(new MotorFacialDeTeste(ResultadoFacial::indisponivel()))->decidir($this->pessoa, $this->escritorio, $this->sessao, ['facial' => $this->pedido($this->desafio()['id'])], false);
        self::assertSame([false, 'indisponivel', true, DadosDoComprovante::METODO_SISTEMA], [$fora->conferida, $fora->motivoSemFacial, $fora->peloSistemaPorIndisponivel(), $fora->metodo()]);

        $recusada = $this->decisao(new MotorFacialDeTeste(ResultadoFacial::recusado(ResultadoFacial::MOTIVO_SEM_ROSTO)))->decidir($this->pessoa, $this->escritorio, $this->sessao, ['facial' => $this->pedido($this->desafio()['id'])], false);
        self::assertSame(ResultadoFacial::MOTIVO_SEM_ROSTO, $recusada->recusa?->motivo);
    }

    #[TestDox('Facial obrigatória: sem facial nem semFacial recusa; da fila sem internet entra como `sem_internet`; o semFacial válido passa')]
    public function testObrigatoria(): void
    {
        $decisao = $this->decisao(MotorFacialDeTeste::aprovando(), obrigatoria: true);

        self::assertSame(ConferenciaFacialOutput::MOTIVO_OBRIGATORIA, $decisao->decidir($this->pessoa, $this->escritorio, $this->sessao, [], false)->recusa?->motivo);
        self::assertSame('sem_internet', $decisao->decidir($this->pessoa, $this->escritorio, $this->sessao, [], true)->motivoSemFacial);
        self::assertSame('sem_internet', $decisao->decidir($this->pessoa, $this->escritorio, $this->sessao, ['facial' => $this->pedido('x')], true)->motivoSemFacial, 'a fila nunca confere rosto');
        foreach (['sem_camera', 'recusa', 'sem_internet'] as $motivo) {
            self::assertSame($motivo, $decisao->decidir($this->pessoa, $this->escritorio, $this->sessao, ['semFacial' => ['motivo' => $motivo]], false)->motivoSemFacial);
        }
        self::assertSame(ConferenciaFacialOutput::MOTIVO_OBRIGATORIA, $decisao->decidir($this->pessoa, $this->escritorio, $this->sessao, ['semFacial' => ['motivo' => 'outro']], false)->recusa?->motivo, 'motivo fora da lista é ignorado');
    }

    #[TestDox('Decisão (c): com a marca do cadastro recém-feito (a mesma pessoa, o mesmo escritório, até 90 s), a obrigatória passa uma vez como sistema, sem evento; de outra pessoa, de outro escritório ou vencida, não')]
    public function testObrigatoriaLogoDepoisDoCadastro(): void
    {
        $decisao = $this->decisao(MotorFacialDeTeste::aprovando(), obrigatoria: true);
        $marca = new CadastroFacialRecemFeito($this->relogio);

        $marca->marcar($this->sessao, 7, 70);
        self::assertEquals(FacialDaBatida::nenhuma(), $decisao->decidir($this->pessoa, $this->escritorio, $this->sessao, [], false));
        self::assertSame(ConferenciaFacialOutput::MOTIVO_OBRIGATORIA, $decisao->decidir($this->pessoa, $this->escritorio, $this->sessao, [], false)->recusa?->motivo, 'uso único');

        foreach ([[8, 70], [7, 71]] as [$escritorioId, $pessoaId]) {
            $marca->marcar($this->sessao, $escritorioId, $pessoaId);
            self::assertSame(ConferenciaFacialOutput::MOTIVO_OBRIGATORIA, $decisao->decidir($this->pessoa, $this->escritorio, $this->sessao, [], false)->recusa?->motivo);
        }

        $marca->marcar($this->sessao, 7, 70);
        $this->relogio->sleep(CadastroFacialRecemFeito::VALIDADE_EM_SEGUNDOS + 1);
        self::assertSame(ConferenciaFacialOutput::MOTIVO_OBRIGATORIA, $decisao->decidir($this->pessoa, $this->escritorio, $this->sessao, [], false)->recusa?->motivo, 'vencida');
        self::assertFalse($this->sessao->has(CadastroFacialRecemFeito::CHAVE_DA_SESSAO));
    }

    #[TestDox('Obrigatória não se aplica a quem não tem template, e a opcional sem facial é a batida de sempre')]
    public function testObrigatoriaSoComTemplate(): void
    {
        $semTemplate = CadastroFacialDoPonto::autorizado($this->escritorio, $this->pessoa, 1, null, null, new \DateTimeImmutable('2026-11-20'));

        self::assertEquals(FacialDaBatida::nenhuma(), $this->decisao(MotorFacialDeTeste::aprovando(), obrigatoria: true, cadastro: $semTemplate)->decidir($this->pessoa, $this->escritorio, $this->sessao, [], false));
        self::assertEquals(FacialDaBatida::nenhuma(), $this->decisao(MotorFacialDeTeste::aprovando(), obrigatoria: true, semCadastro: true)->decidir($this->pessoa, $this->escritorio, $this->sessao, [], false));
        self::assertEquals(FacialDaBatida::nenhuma(), $this->decisao(MotorFacialDeTeste::aprovando())->decidir($this->pessoa, $this->escritorio, $this->sessao, [], false));
        self::assertEquals(FacialDaBatida::nenhuma(), $this->decisao(MotorFacialDeTeste::aprovando())->decidir($this->pessoa, $this->escritorio, $this->sessao, [], true));
    }

    #[TestDox('"Registrar sem facial" na batida: com menos de 3 falhas recusa (`sem_falhas`); com 3, passa; com a facial desligada, a batida é a de sempre')]
    public function testSemFacialPorFalhas(): void
    {
        $pedido = ['semFacial' => ['motivo' => 'falhas']];
        self::assertSame('sem_falhas', $this->decisao(MotorFacialDeTeste::aprovando())->decidir($this->pessoa, $this->escritorio, $this->sessao, $pedido, false)->recusa?->motivo);

        foreach ([1, 2, 3] as $falha) {
            $this->cadastro->registrarTentativa(false);
        }
        self::assertSame('falhas', $this->decisao(MotorFacialDeTeste::aprovando())->decidir($this->pessoa, $this->escritorio, $this->sessao, $pedido, false)->motivoSemFacial);
        self::assertEquals(FacialDaBatida::nenhuma(), $this->decisao(MotorFacialDeTeste::aprovando(), global: false)->decidir($this->pessoa, $this->escritorio, $this->sessao, $pedido, false));
    }

    #[TestDox('Na transação da batida: o acerto soma a tentativa de sucesso; o semFacial grava o evento ligado; a batida de sempre não mexe em nada')]
    public function testRegistrarFacialDaBatida(): void
    {
        $this->cadastro->registrarTentativa(false);
        $caso = $this->registrarDaBatida();

        $caso->executar(FacialDaBatida::nenhuma(), $this->batidaGravada(FacialDaBatida::nenhuma(), $caso));
        self::assertSame([1, 1], [$this->cadastro->getTentativas(), $this->cadastro->getFalhasSeguidas()]);

        $caso->executar(FacialDaBatida::conferida(), $this->batidaGravada(FacialDaBatida::conferida(), $caso));
        self::assertSame([2, 0], [$this->cadastro->getTentativas(), $this->cadastro->getFalhasSeguidas()]);
        self::assertSame([], $this->eventosDaTrilha, 'o acerto não grava evento à parte: a batida já diz "facial"');

        $caso->executar(FacialDaBatida::semFacial('sem_camera'), $this->batidaGravada(FacialDaBatida::semFacial('sem_camera'), $caso));
        self::assertSame([['facial_nao_conferida', ['colaborador_id' => 70, 'colaborador' => 'Ana', 'registro_id' => 900, 'motivo' => 'sem_camera']]], array_map(static fn (array $e): array => [$e['acao'], $e['detalhe']], $this->eventosDaTrilha));
    }

    #[TestDox('Antes do INSERT, a coluna facial_conferida: true no rosto conferido, false só com o evento que vai ser gravado, nula no resto')]
    public function testMarcarAColunaDaBatida(): void
    {
        $caso = $this->registrarDaBatida();
        self::assertTrue($this->batidaMarcada(FacialDaBatida::conferida(), $caso)->getFacialConferida());
        self::assertFalse($this->batidaMarcada(FacialDaBatida::semFacial('sem_camera'), $caso)->getFacialConferida());
        self::assertFalse($this->batidaMarcada(FacialDaBatida::semFacial('indisponivel'), $caso)->getFacialConferida());
        self::assertNull($this->batidaMarcada(FacialDaBatida::nenhuma(), $caso)->getFacialConferida(), 'a batida de sempre e a 1ª depois do cadastro');

        // O evento não se aplica (sem cadastro, ou a facial desligada no Master): a coluna fica nula, nunca false sem evento.
        $semCadastro = $this->registrarDaBatida(semCadastro: true);
        $batida = $this->batidaMarcada(FacialDaBatida::semFacial('sem_camera'), $semCadastro);
        self::assertNull($batida->getFacialConferida());
        (new \ReflectionProperty(RegistroPonto::class, 'id'))->setValue($batida, 901);
        $semCadastro->executar(FacialDaBatida::semFacial('sem_camera'), $batida);
        self::assertNull($this->batidaMarcada(FacialDaBatida::semFacial('recusa'), $this->registrarDaBatida(global: false))->getFacialConferida());
        self::assertSame([], $this->eventosDaTrilha, 'coluna nula, nenhum evento');

        // "Registrar sem facial" sem as 3 falhas seguidas: recusa antes do INSERT, e a coluna não muda.
        $batida = (new RegistroPonto())->setUser($this->pessoa)->setTenant($this->escritorio);
        try {
            $caso->marcar(FacialDaBatida::semFacial('falhas'), $batida);
            self::fail('sem as falhas seguidas, a batida não grava');
        } catch (CadastroFacialRecusadoException $recusa) {
            self::assertSame(CadastroFacialRecusadoException::SEM_FALHAS, $recusa->motivo);
        }
        self::assertNull($batida->getFacialConferida());
    }

    #[TestDox('A coluna só se marca antes do INSERT: na batida gravada, o setter recusa (o banco só aceita INSERT)')]
    public function testColunaNaoMudaNaBatidaGravada(): void
    {
        $batida = (new RegistroPonto())->setUser($this->pessoa)->setTenant($this->escritorio);
        (new \ReflectionProperty(RegistroPonto::class, 'id'))->setValue($batida, 902);

        $this->expectException(\LogicException::class);
        $batida->setFacialConferida(true);
    }

    private function batidaMarcada(FacialDaBatida $facial, RegistrarFacialDaBatidaUseCase $caso): RegistroPonto
    {
        $batida = (new RegistroPonto())->setUser($this->pessoa)->setTenant($this->escritorio);
        $caso->marcar($facial, $batida);

        return $batida;
    }

    /** A batida como a transação a deixa: marcada antes do INSERT e com o id depois dele. */
    private function batidaGravada(FacialDaBatida $facial, RegistrarFacialDaBatidaUseCase $caso): RegistroPonto
    {
        $batida = $this->batidaMarcada($facial, $caso);
        (new \ReflectionProperty(RegistroPonto::class, 'id'))->setValue($batida, 900);

        return $batida;
    }

    /** @return array{id: string, lado: string} */
    private function desafio(): array
    {
        return (new DesafioDaFacial($this->relogio))->sortear($this->sessao, 7);
    }

    /** @return array{desafio: string, quadros: list<string>} */
    private function pedido(string $desafio): array
    {
        return ['desafio' => $desafio, 'quadros' => array_fill(0, 6, base64_encode("\xFF\xD8\xFF" . str_repeat('a', 100)))];
    }

    /** @return list<float> */
    private static function rosto(): array
    {
        return array_map(static fn (int $i): float => cos($i) / 4, range(0, 127));
    }

    private function conferencia(MotorFacialDeTeste $motor, ?CadastroFacialDoPonto $cadastro = null, bool $semCadastro = false, bool $global = true, ?CofreDoTemplateFacial $cofre = null, string $limiar = '0.363'): ConferenciaDoRostoNaBatida
    {
        return new ConferenciaDoRostoNaBatida($this->acesso($global), $this->cadastros($cadastro, $semCadastro), $motor, $cofre ?? new CofreDoTemplateFacial(self::CHAVE), new DesafioDaFacial($this->relogio), $this->limite, $this->ajustes($limiar), $this->trilhaDeTeste(), new NullLogger());
    }

    private function ajustes(string $limiar): AjustesDaFacial
    {
        $configuracao = $this->createStub(ConfiguracaoDaPlataforma::class);
        $configuracao->method('valor')->willReturn($limiar);

        return new AjustesDaFacial($configuracao);
    }

    private function decisao(MotorFacialDeTeste $motor, bool $obrigatoria = false, ?CadastroFacialDoPonto $cadastro = null, bool $semCadastro = false, bool $global = true): FacialDaBatidaNoPedido
    {
        $configuracao = new ConfiguracaoDoPonto($this->escritorio);
        $configuracao->definirOpcoesDaFacial($obrigatoria, false, 12, new User(), new \DateTimeImmutable('2026-11-01'));
        $configuracoes = $this->createStub(ConfiguracaoDoPontoRepository::class);
        $configuracoes->method('doTenant')->willReturn($configuracao);
        $cadastros = $this->cadastros($cadastro, $semCadastro);
        $acesso = $this->acesso($global);
        $cofre = new CofreDoTemplateFacial(self::CHAVE);

        return new FacialDaBatidaNoPedido($this->conferencia($motor, $cadastro, $semCadastro, $global), new ConferirRegistroSemFacialUseCase($acesso, $cadastros), $acesso, $cadastros, $configuracoes, $motor, $cofre, new CadastroFacialRecemFeito($this->relogio));
    }

    private function registrarDaBatida(bool $semCadastro = false, bool $global = true): RegistrarFacialDaBatidaUseCase
    {
        $trilha = $this->trilhaDeTeste();
        $cadastros = $this->cadastros(null, $semCadastro);

        return new RegistrarFacialDaBatidaUseCase($cadastros, new RegistrarFacialNaoConferidaUseCase($this->acesso($global), $cadastros, $trilha), $trilha);
    }

    private function cadastros(?CadastroFacialDoPonto $cadastro, bool $semCadastro): CadastroFacialDoPontoRepository
    {
        $linha = $semCadastro ? null : ($cadastro ?? $this->cadastro);
        $repositorio = $this->createStub(CadastroFacialDoPontoRepository::class);
        $repositorio->method('daPessoa')->willReturn($linha);
        $repositorio->method('daPessoaTravado')->willReturn($linha);

        return $repositorio;
    }

    private function acesso(bool $global = true): AcessoAoCadastroFacial
    {
        $estados = $this->createStub(RecursoEstadoRepository::class);
        $gravados = [];
        if (!$global) {
            $gravados['ponto-facial'] = new RecursoEstado('ponto-facial');
            $gravados['ponto-facial']->desativar(null, null, null, new \DateTimeImmutable('2026-11-01'));
        }
        $estados->method('todosPorChave')->willReturn($gravados);
        $recursos = new RecursosDoSistema($estados, new MockClock('2026-12-01 09:00:00'), $this->createStub(Security::class), new RegraDosMasters($this->createStub(ContasDoSistemaRepository::class)), new RequestStack(), new NullLogger());
        $configuracao = new ConfiguracaoDoPonto($this->escritorio);
        $configuracao->definir('ponto-facial', true, new User(), new \DateTimeImmutable('2026-11-01'));
        $configuracoes = $this->createStub(ConfiguracaoDoPontoRepository::class);
        $configuracoes->method('doTenant')->willReturn($configuracao);
        $permissoes = $this->createStub(PermissionChecker::class);
        $permissoes->method('canAccessModule')->willReturn(true);

        return new AcessoAoCadastroFacial($permissoes, new FuncoesDoPonto($recursos, $configuracoes, $permissoes));
    }
}
