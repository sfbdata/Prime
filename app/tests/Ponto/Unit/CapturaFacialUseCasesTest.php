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
use App\Ponto\DTO\CapturaFacialInput;
use App\Ponto\DTO\CapturaFacialOutput;
use App\Ponto\DTO\FacialDaBatida;
use App\Ponto\Entity\CadastroFacialDoPonto;
use App\Ponto\Entity\ConfiguracaoDoPonto;
use App\Ponto\Exception\CadastroFacialRecusadoException;
use App\Ponto\Facial\CofreDoTemplateFacial;
use App\Ponto\Facial\ResultadoFacial;
use App\Ponto\Repository\CadastroFacialDoPontoRepository;
use App\Ponto\Repository\ConfiguracaoDoPontoRepository;
use App\Ponto\Repository\TrilhaDoPontoRepository;
use App\Ponto\Service\AcessoAoCadastroFacial;
use App\Ponto\Service\ChavesDoHmacDoPonto;
use App\Ponto\Service\FuncoesDoPonto;
use App\Ponto\Service\TrilhaDoPonto;
use App\Ponto\UseCase\CadastrarFacialPelaCameraUseCase;
use App\Ponto\UseCase\GravarTemplateFacialUseCase;
use App\Ponto\UseCase\ConferirRegistroSemFacialUseCase;
use App\Ponto\UseCase\RegistrarFacialNaoConferidaUseCase;
use App\Service\PermissionChecker;
use App\Tests\Ponto\Support\MotorFacialDeTeste;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

/**
 * A captura da câmera do cadastro facial e o "Registrar sem facial" (M19.1): contadores de tentativa, o limiar de 3 falhas
 * seguidas, o motor fora do ar que não conta como falha da pessoa, e as recusas antes de chamar o motor.
 */
#[CoversClass(CadastrarFacialPelaCameraUseCase::class)]
#[CoversClass(RegistrarFacialNaoConferidaUseCase::class)]
#[CoversClass(ConferirRegistroSemFacialUseCase::class)]
#[CoversClass(CapturaFacialOutput::class)]
#[CoversClass(AcessoAoCadastroFacial::class)]
#[Group('ponto')]
final class CapturaFacialUseCasesTest extends TestCase
{
    use TrilhaDoPontoDeTesteTrait;

    private const CHAVE = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    private Tenant $escritorio;
    private User $pessoa;
    private CadastroFacialDoPontoRepository&MockObject $cadastros;
    private CadastroFacialDoPonto $cadastro;

    protected function setUp(): void
    {
        $this->escritorio = new Tenant();
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($this->escritorio, 7);
        $this->pessoa = (new User())->setEmail('ana@teste.com')->setFullName('Ana');
        (new \ReflectionProperty(User::class, 'id'))->setValue($this->pessoa, 70);
        $this->cadastro = CadastroFacialDoPonto::autorizado($this->escritorio, $this->pessoa, 1, null, null, new \DateTimeImmutable('2026-11-20'));
        $this->cadastros = $this->createMock(CadastroFacialDoPontoRepository::class);
        $this->cadastros->method('daPessoa')->willReturn($this->cadastro);
        $this->cadastros->method('daPessoaTravado')->willReturn($this->cadastro);
    }

    #[TestDox('Prova de vida aprovada: grava o template cifrado, zera as falhas seguidas, soma a tentativa e passa o lado ao motor')]
    public function testAprovada(): void
    {
        $this->cadastro->registrarTentativa(false);
        $this->cadastro->registrarTentativa(false);
        $motor = MotorFacialDeTeste::aprovando();

        $saida = $this->caso($motor)->executar($this->captura('direita'));

        self::assertTrue($saida->ok);
        self::assertSame(['ok' => true, 'situacao' => 'autorizado', 'desde' => '20/11/2026', 'falhasSeguidas' => 0], $saida->paraJson());
        self::assertTrue($this->cadastro->temTemplate());
        self::assertSame([3, 2, 0], [$this->cadastro->getTentativas(), $this->cadastro->getFalhas(), $this->cadastro->getFalhasSeguidas()]);
        self::assertSame([['lado' => 'direita', 'quadros' => 6]], $motor->chamadas);
        self::assertCount(128, (new CofreDoTemplateFacial(self::CHAVE))->decifrar((string) $this->cadastro->templateCifrado(), $this->escritorio, $this->pessoa));
        self::assertSame([], $this->eventosDaTrilha, 'o cadastro pela câmera não entra na trilha');
    }

    #[TestDox('Prova de vida recusada: nada de template, soma tentativa, falha e falha seguida, e devolve o motivo; com 3 seguidas libera "Registrar sem facial"')]
    public function testRecusadaSomaFalhas(): void
    {
        $motor = new MotorFacialDeTeste(ResultadoFacial::recusado(ResultadoFacial::MOTIVO_DESAFIO_NAO_CUMPRIDO));
        $caso = $this->caso($motor);

        $primeira = $caso->executar($this->captura('esquerda'));
        $segunda = $caso->executar($this->captura('esquerda'));
        self::assertFalse($primeira->ok);
        self::assertSame(ResultadoFacial::MOTIVO_DESAFIO_NAO_CUMPRIDO, $primeira->motivo);
        self::assertSame([1, 2], [$primeira->falhasSeguidas, $segunda->falhasSeguidas]);
        self::assertFalse($segunda->podeRegistrarSemFacial());

        $terceira = $caso->executar($this->captura('esquerda'));
        self::assertSame(3, $terceira->falhasSeguidas);
        self::assertTrue($terceira->podeRegistrarSemFacial());
        self::assertFalse($this->cadastro->temTemplate());
        self::assertSame([3, 3, 3], [$this->cadastro->getTentativas(), $this->cadastro->getFalhas(), $this->cadastro->getFalhasSeguidas()]);
        self::assertSame(CapturaFacialOutput::GRUPO_GIRO, CapturaFacialOutput::grupoDoMotivo($terceira->motivo));
    }

    #[TestDox('O texto da recusa vem do grupo do motivo: giro, imagem ilegível e o resto é "rosto não reconhecido"')]
    public function testGrupoDoMotivo(): void
    {
        self::assertSame('giro', CapturaFacialOutput::grupoDoMotivo(ResultadoFacial::MOTIVO_DESAFIO_NAO_CUMPRIDO));
        self::assertSame('imagem', CapturaFacialOutput::grupoDoMotivo(ResultadoFacial::MOTIVO_QUADROS_INVALIDOS));
        foreach ([ResultadoFacial::MOTIVO_SEM_ROSTO, ResultadoFacial::MOTIVO_MAIS_DE_UM_ROSTO, ResultadoFacial::MOTIVO_ROSTO_PEQUENO, ResultadoFacial::MOTIVO_QUADROS_IGUAIS, ResultadoFacial::MOTIVO_ROSTOS_DIFERENTES] as $motivo) {
            self::assertSame('nao_reconhecido', CapturaFacialOutput::grupoDoMotivo($motivo), $motivo);
        }
    }

    #[TestDox('Motor fora do ar ou não configurado: recusa (indisponivel), não conta como falha da pessoa e nada grava')]
    public function testMotorForaDoAr(): void
    {
        $this->cadastros->expects(self::never())->method('salvar');

        $this->recusa(CadastroFacialRecusadoException::INDISPONIVEL, fn () => $this->caso(new MotorFacialDeTeste(ResultadoFacial::indisponivel()))->executar($this->captura('esquerda')));
        $this->recusa(CadastroFacialRecusadoException::INDISPONIVEL, fn () => $this->caso(new MotorFacialDeTeste(ResultadoFacial::indisponivel(), configurado: false))->executar($this->captura('esquerda')));
        self::assertSame([0, 0, 0], [$this->cadastro->getTentativas(), $this->cadastro->getFalhas(), $this->cadastro->getFalhasSeguidas()]);
    }

    #[TestDox('Cofre sem chave: recusa (indisponivel) antes de chamar o motor')]
    public function testCofreSemChave(): void
    {
        $motor = MotorFacialDeTeste::aprovando();

        $this->recusa(CadastroFacialRecusadoException::INDISPONIVEL, fn () => $this->caso($motor, new CofreDoTemplateFacial(''))->executar($this->captura('esquerda')));
        self::assertSame([], $motor->chamadas);
    }

    #[TestDox('Sem autorização (sem cadastro ou recusado) e com template já gravado: recusa antes de chamar o motor')]
    public function testSemAutorizacaoEJaCadastrado(): void
    {
        $motor = MotorFacialDeTeste::aprovando();
        $recusado = CadastroFacialDoPonto::recusado($this->escritorio, $this->pessoa, 1, null, null, new \DateTimeImmutable('2026-11-20'));
        $repositorio = $this->createStub(CadastroFacialDoPontoRepository::class);
        $repositorio->method('daPessoa')->willReturnOnConsecutiveCalls(null, $recusado);

        foreach ([1, 2] as $vez) {
            $this->recusa(CadastroFacialRecusadoException::SEM_AUTORIZACAO, fn () => $this->caso($motor, null, $repositorio)->executar($this->captura('esquerda')));
        }

        $this->cadastro->gravarTemplate('ja-tem', 1, CadastroFacialDoPonto::MODELO_SFACE);
        $this->recusa(CadastroFacialRecusadoException::JA_CADASTRADO, fn () => $this->caso($motor)->executar($this->captura('esquerda')));
        self::assertSame([], $motor->chamadas);
    }

    #[TestDox('Sem o módulo do ponto ou com a facial desligada: recusa antes de qualquer coisa')]
    public function testSemModuloOuDesligada(): void
    {
        $motor = MotorFacialDeTeste::aprovando();

        $this->recusa(CadastroFacialRecusadoException::SEM_MODULO, fn () => $this->caso($motor, null, null, $this->acesso(modulo: false))->executar($this->captura('esquerda')));
        $this->recusa(CadastroFacialRecusadoException::DESLIGADA, fn () => $this->caso($motor, null, null, $this->acesso(global: false))->executar($this->captura('esquerda')));
        $this->recusa(CadastroFacialRecusadoException::DESLIGADA, fn () => $this->caso($motor, null, null, $this->acesso(escritorio: false))->executar($this->captura('esquerda')));
        self::assertSame([], $motor->chamadas);
    }

    #[TestDox('O botão facial: aparece sem cadastro, com a autorização sem template e com o template (PR 4); some com a recusa')]
    public function testOferecerNaBatida(): void
    {
        $recusado = CadastroFacialDoPonto::recusado($this->escritorio, $this->pessoa, 1, null, null, new \DateTimeImmutable('2026-11-20'));
        $comTemplate = CadastroFacialDoPonto::autorizado($this->escritorio, $this->pessoa, 1, null, null, new \DateTimeImmutable('2026-11-20'));
        $comTemplate->gravarTemplate('x', 1, CadastroFacialDoPonto::MODELO_SFACE);

        self::assertTrue(AcessoAoCadastroFacial::oferecerNaBatida(null));
        self::assertTrue(AcessoAoCadastroFacial::oferecerNaBatida($this->cadastro));
        self::assertFalse(AcessoAoCadastroFacial::oferecerNaBatida($recusado));
        self::assertTrue(AcessoAoCadastroFacial::oferecerNaBatida($comTemplate));
        // A conferência do rosto só com a autorização e o template.
        self::assertFalse(AcessoAoCadastroFacial::confereNaBatida(null));
        self::assertFalse(AcessoAoCadastroFacial::confereNaBatida($this->cadastro));
        self::assertFalse(AcessoAoCadastroFacial::confereNaBatida($recusado));
        self::assertTrue(AcessoAoCadastroFacial::confereNaBatida($comTemplate));
        self::assertFalse(AcessoAoCadastroFacial::podeRegistrarSemFacial(2));
        self::assertTrue(AcessoAoCadastroFacial::podeRegistrarSemFacial(3));
    }

    #[TestDox('Registrar sem facial ligado à batida: só com 3 falhas seguidas, grava "Facial não conferida" com o nome, o registro e o motivo, e zera as falhas seguidas')]
    public function testRegistrarSemFacial(): void
    {
        $caso = new RegistrarFacialNaoConferidaUseCase($this->acesso(), $this->cadastros, $this->trilhaDeTeste());
        $conferir = new ConferirRegistroSemFacialUseCase($this->acesso(), $this->cadastros);

        $this->cadastro->registrarTentativa(false);
        $this->cadastro->registrarTentativa(false);
        $this->recusa(CadastroFacialRecusadoException::SEM_FALHAS, fn () => $caso->executar($this->pessoa, $this->escritorio, 501, FacialDaBatida::MOTIVO_FALHAS));
        $this->recusa(CadastroFacialRecusadoException::SEM_FALHAS, fn () => $conferir->executar($this->pessoa, $this->escritorio));
        self::assertSame([], $this->eventosDaTrilha);

        $this->cadastro->registrarTentativa(false);
        self::assertSame('autorizado', $conferir->executar($this->pessoa, $this->escritorio)->situacao);
        self::assertSame([], $this->eventosDaTrilha, 'conferir não grava');
        self::assertTrue($caso->executar($this->pessoa, $this->escritorio, 501, FacialDaBatida::MOTIVO_FALHAS));

        self::assertSame([['facial_nao_conferida', 7, ['colaborador_id' => 70, 'colaborador' => 'Ana', 'registro_id' => 501, 'motivo' => 'falhas']]], array_map(static fn (array $e): array => [$e['acao'], $e['tenant_id'], $e['detalhe']], $this->eventosDaTrilha));
        // As falhas seguidas foram consumidas pelo evento; as tentativas e as falhas totais ficam (medição).
        self::assertSame(0, $this->cadastro->getFalhasSeguidas());
        self::assertSame(3, $this->cadastro->getFalhas());
        self::assertSame(3, $this->cadastro->getTentativas());
        // Sem novas falhas, o segundo "Registrar sem facial" é recusado e a trilha não ganha outro evento.
        $this->recusa(CadastroFacialRecusadoException::SEM_FALHAS, fn () => $caso->executar($this->pessoa, $this->escritorio, 502, FacialDaBatida::MOTIVO_FALHAS));
        self::assertCount(1, $this->eventosDaTrilha);
    }

    #[TestDox('Sem câmera, recusa, sem internet e motor fora do ar: o evento ligado entra sem exigir falhas e sem zerá-las; sem autorização, nada')]
    public function testOutrosMotivosSemFacial(): void
    {
        $this->cadastro->registrarTentativa(false);
        $caso = new RegistrarFacialNaoConferidaUseCase($this->acesso(), $this->cadastros, $this->trilhaDeTeste());

        foreach ([FacialDaBatida::MOTIVO_SEM_CAMERA, FacialDaBatida::MOTIVO_RECUSA, FacialDaBatida::MOTIVO_SEM_INTERNET, FacialDaBatida::MOTIVO_INDISPONIVEL] as $i => $motivo) {
            self::assertTrue($caso->executar($this->pessoa, $this->escritorio, 600 + $i, $motivo), $motivo);
        }

        self::assertSame(['sem_camera', 'recusa', 'sem_internet', 'indisponivel'], array_map(static fn (array $e): string => $e['detalhe']['motivo'], $this->eventosDaTrilha));
        self::assertSame([600, 601, 602, 603], array_map(static fn (array $e): int => $e['detalhe']['registro_id'], $this->eventosDaTrilha));
        self::assertSame(1, $this->cadastro->getFalhasSeguidas(), 'só o "Registrar sem facial" consome as falhas');

        $recusado = CadastroFacialDoPonto::recusado($this->escritorio, $this->pessoa, 1, null, null, new \DateTimeImmutable('2026-11-20'));
        $repositorio = $this->createStub(CadastroFacialDoPontoRepository::class);
        $repositorio->method('daPessoaTravado')->willReturnOnConsecutiveCalls(null, $recusado);
        $semAutorizacao = new RegistrarFacialNaoConferidaUseCase($this->acesso(), $repositorio, $this->trilhaDeTeste());
        self::assertFalse($semAutorizacao->executar($this->pessoa, $this->escritorio, 700, FacialDaBatida::MOTIVO_SEM_CAMERA));
        self::assertFalse($semAutorizacao->executar($this->pessoa, $this->escritorio, 701, FacialDaBatida::MOTIVO_RECUSA));
        self::assertCount(4, $this->eventosDaTrilha);
    }

    #[TestDox('"Vai gravar o evento?" (a coluna facial_conferida antes do INSERT): a mesma regra do executar, sem gravar nada')]
    public function testVaiGravarSegueARegraDoEvento(): void
    {
        $caso = new RegistrarFacialNaoConferidaUseCase($this->acesso(), $this->cadastros, $this->trilhaDeTeste());
        self::assertTrue($caso->vaiGravar($this->pessoa, $this->escritorio, FacialDaBatida::MOTIVO_SEM_CAMERA));
        self::assertTrue($caso->vaiGravar($this->pessoa, $this->escritorio, FacialDaBatida::MOTIVO_INDISPONIVEL));
        $this->recusa(CadastroFacialRecusadoException::SEM_FALHAS, fn () => $caso->vaiGravar($this->pessoa, $this->escritorio, FacialDaBatida::MOTIVO_FALHAS));

        $recusado = CadastroFacialDoPonto::recusado($this->escritorio, $this->pessoa, 1, null, null, new \DateTimeImmutable('2026-11-20'));
        $repositorio = $this->createStub(CadastroFacialDoPontoRepository::class);
        $repositorio->method('daPessoaTravado')->willReturnOnConsecutiveCalls(null, $recusado);
        $semAutorizacao = new RegistrarFacialNaoConferidaUseCase($this->acesso(), $repositorio, $this->trilhaDeTeste());
        self::assertFalse($semAutorizacao->vaiGravar($this->pessoa, $this->escritorio, FacialDaBatida::MOTIVO_SEM_CAMERA), 'sem cadastro');
        self::assertFalse($semAutorizacao->vaiGravar($this->pessoa, $this->escritorio, FacialDaBatida::MOTIVO_RECUSA), 'recusou a facial');
        self::assertFalse((new RegistrarFacialNaoConferidaUseCase($this->acesso(global: false), $this->cadastros, $this->trilhaDeTeste()))->vaiGravar($this->pessoa, $this->escritorio, FacialDaBatida::MOTIVO_SEM_CAMERA), 'facial desligada');
        self::assertSame([], $this->eventosDaTrilha, 'decidir não grava');
    }

    #[TestDox('Registrar sem facial sem cadastro ou recusado: recusa; com a facial desligada ou sem o módulo, a batida é a de sempre e nada grava')]
    public function testRegistrarSemFacialRecusas(): void
    {
        $recusado = CadastroFacialDoPonto::recusado($this->escritorio, $this->pessoa, 1, null, null, new \DateTimeImmutable('2026-11-20'));
        // Com 3 falhas seguidas, a única barreira que sobra é a da autorização (o ramo `!estaAutorizado()`).
        foreach ([1, 2, 3] as $falha) {
            $recusado->registrarTentativa(false);
        }
        $repositorio = $this->createStub(CadastroFacialDoPontoRepository::class);
        $repositorio->method('daPessoaTravado')->willReturnOnConsecutiveCalls(null, $recusado);
        $repositorio->method('daPessoa')->willReturnOnConsecutiveCalls(null, $recusado);

        foreach ([1, 2] as $vez) {
            $this->recusa(CadastroFacialRecusadoException::SEM_FALHAS, fn () => (new RegistrarFacialNaoConferidaUseCase($this->acesso(), $repositorio, $this->trilhaDeTeste()))->executar($this->pessoa, $this->escritorio, 501, FacialDaBatida::MOTIVO_FALHAS));
            $this->recusa(CadastroFacialRecusadoException::SEM_FALHAS, fn () => (new ConferirRegistroSemFacialUseCase($this->acesso(), $repositorio))->executar($this->pessoa, $this->escritorio));
        }
        self::assertFalse((new RegistrarFacialNaoConferidaUseCase($this->acesso(modulo: false), $this->cadastros, $this->trilhaDeTeste()))->executar($this->pessoa, $this->escritorio, 501, FacialDaBatida::MOTIVO_FALHAS));
        self::assertFalse((new RegistrarFacialNaoConferidaUseCase($this->acesso(global: false), $this->cadastros, $this->trilhaDeTeste()))->executar($this->pessoa, $this->escritorio, 501, FacialDaBatida::MOTIVO_FALHAS));
        $this->recusa(CadastroFacialRecusadoException::SEM_MODULO, fn () => (new ConferirRegistroSemFacialUseCase($this->acesso(modulo: false), $this->cadastros))->executar($this->pessoa, $this->escritorio));
        $this->recusa(CadastroFacialRecusadoException::DESLIGADA, fn () => (new ConferirRegistroSemFacialUseCase($this->acesso(global: false), $this->cadastros))->executar($this->pessoa, $this->escritorio));
        self::assertSame([], $this->eventosDaTrilha);
        self::assertSame(3, $recusado->getFalhasSeguidas(), 'a recusa não zera as falhas de quem não autorizou');
    }

    #[TestDox('Template gravado por outra aba enquanto o motor conferia: a conferência travada recusa (ja_cadastrado) e nada muda')]
    public function testTemplateGravadoNoMeioTempo(): void
    {
        $motor = MotorFacialDeTeste::aprovando();
        $semTemplate = CadastroFacialDoPonto::autorizado($this->escritorio, $this->pessoa, 1, null, null, new \DateTimeImmutable('2026-11-20'));
        $travado = CadastroFacialDoPonto::autorizado($this->escritorio, $this->pessoa, 1, null, null, new \DateTimeImmutable('2026-11-20'));
        $travado->gravarTemplate('da-outra-aba', 1, CadastroFacialDoPonto::MODELO_SFACE);
        $repositorio = $this->createMock(CadastroFacialDoPontoRepository::class);
        $repositorio->method('daPessoa')->willReturn($semTemplate);
        $repositorio->method('daPessoaTravado')->willReturn($travado);
        $repositorio->expects(self::never())->method('salvar');

        $this->recusa(CadastroFacialRecusadoException::JA_CADASTRADO, fn () => $this->caso($motor, null, $repositorio)->executar($this->captura('esquerda')));

        self::assertCount(1, $motor->chamadas);
        self::assertSame('da-outra-aba', $travado->templateCifrado());
        self::assertSame([0, 0, 0], [$travado->getTentativas(), $travado->getFalhas(), $travado->getFalhasSeguidas()]);
    }

    #[TestDox('Acerto: o template e a tentativa de sucesso são gravados dentro de uma transação só (o mesmo commit)')]
    public function testAcertoNumaTransacaoSo(): void
    {
        $profundidade = 0;
        $transacoes = 0;
        $gravacoes = [];
        $repositorioDaTrilha = $this->createStub(TrilhaDoPontoRepository::class);
        $repositorioDaTrilha->method('emTransacao')->willReturnCallback(static function (\Closure $trabalho) use (&$profundidade, &$transacoes): mixed {
            // Como o repositório de verdade: dentro de uma transação aberta, o trabalho roda nela.
            if ($profundidade === 0) {
                ++$transacoes;
            }
            ++$profundidade;
            try {
                return $trabalho();
            } finally {
                --$profundidade;
            }
        });
        $trilha = new TrilhaDoPonto($repositorioDaTrilha, new ChavesDoHmacDoPonto(null), new MockClock('2026-03-10 08:00:00'), new TokenStorage());
        $repositorio = $this->createMock(CadastroFacialDoPontoRepository::class);
        $repositorio->method('daPessoa')->willReturn($this->cadastro);
        $repositorio->method('daPessoaTravado')->willReturn($this->cadastro);
        $repositorio->method('salvar')->willReturnCallback(function () use (&$profundidade, &$gravacoes): void {
            $gravacoes[] = [$profundidade, $this->cadastro->temTemplate(), $this->cadastro->getTentativas()];
        });
        $acesso = $this->acesso();
        $cofre = new CofreDoTemplateFacial(self::CHAVE);
        $caso = new CadastrarFacialPelaCameraUseCase($acesso, $repositorio, $cofre, MotorFacialDeTeste::aprovando(), new GravarTemplateFacialUseCase($acesso, $repositorio, $cofre, $trilha), $trilha);

        self::assertTrue($caso->executar($this->captura('direita'))->ok);

        self::assertSame(1, $transacoes, 'uma transação só para o template e a tentativa');
        self::assertNotSame([], $gravacoes);
        foreach ($gravacoes as [$dentro]) {
            self::assertGreaterThanOrEqual(1, $dentro, 'toda gravação dentro da transação aberta');
        }
        self::assertSame([true, 1], \array_slice((array) end($gravacoes), 1), 'a última gravação leva o template e a tentativa');
    }

    private function captura(string $lado): CapturaFacialInput
    {
        return new CapturaFacialInput($this->pessoa, $this->escritorio, $lado, array_fill(0, 6, "\xFF\xD8\xFFquadro"));
    }

    private function caso(MotorFacialDeTeste $motor, ?CofreDoTemplateFacial $cofre = null, ?CadastroFacialDoPontoRepository $repositorio = null, ?AcessoAoCadastroFacial $acesso = null): CadastrarFacialPelaCameraUseCase
    {
        $acesso ??= $this->acesso();
        $cofre ??= new CofreDoTemplateFacial(self::CHAVE);
        $repositorio ??= $this->cadastros;
        $trilha = $this->trilhaDeTeste();

        return new CadastrarFacialPelaCameraUseCase($acesso, $repositorio, $cofre, $motor, new GravarTemplateFacialUseCase($acesso, $repositorio, $cofre, $trilha), $trilha);
    }

    private function acesso(bool $modulo = true, bool $global = true, bool $escritorio = true): AcessoAoCadastroFacial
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
        $configuracao->definir('ponto-facial', $escritorio, new User(), new \DateTimeImmutable('2026-11-01'));
        $configuracoes = $this->createStub(ConfiguracaoDoPontoRepository::class);
        $configuracoes->method('doTenant')->willReturn($configuracao);
        $permissoes = $this->createStub(PermissionChecker::class);
        $permissoes->method('canAccessModule')->willReturn($modulo);

        return new AcessoAoCadastroFacial($permissoes, new FuncoesDoPonto($recursos, $configuracoes, $permissoes));
    }

    private function recusa(string $motivo, \Closure $acao): void
    {
        try {
            $acao();
            self::fail('esperava a recusa ' . $motivo);
        } catch (CadastroFacialRecusadoException $e) {
            self::assertSame($motivo, $e->motivo);
        }
    }
}
