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
use App\Ponto\DTO\DecisaoFacialInput;
use App\Ponto\DTO\SituacaoFacialOutput;
use App\Ponto\Entity\CadastroFacialDoPonto;
use App\Ponto\Entity\ConfiguracaoDoPonto;
use App\Ponto\Exception\CadastroFacialRecusadoException;
use App\Ponto\Facial\CofreDoTemplateFacial;
use App\Ponto\Facial\ResultadoFacial;
use App\Ponto\Repository\CadastroFacialDoPontoRepository;
use App\Ponto\Repository\ConfiguracaoDoPontoRepository;
use App\Ponto\Service\AcessoAoCadastroFacial;
use App\Ponto\Service\FuncoesDoPonto;
use App\Ponto\UseCase\AutorizarFacialUseCase;
use App\Ponto\UseCase\ExcluirCadastroFacialUseCase;
use App\Ponto\UseCase\GravarTemplateFacialUseCase;
use App\Ponto\UseCase\RecusarFacialUseCase;
use App\Service\PermissionChecker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Os casos de uso do cadastro facial da própria pessoa (M19.1): autorizar, recusar, excluir e gravar o template.
 * Todos exigem o módulo do ponto e a facial valendo (Master e escritório) ANTES da transação; cada decisão grava o
 * evento na trilha do Ponto sem nenhum dado biométrico.
 */
#[CoversClass(AutorizarFacialUseCase::class)]
#[CoversClass(RecusarFacialUseCase::class)]
#[CoversClass(ExcluirCadastroFacialUseCase::class)]
#[CoversClass(GravarTemplateFacialUseCase::class)]
#[CoversClass(AcessoAoCadastroFacial::class)]
#[CoversClass(SituacaoFacialOutput::class)]
#[Group('ponto')]
final class CadastroFacialUseCasesTest extends TestCase
{
    use TrilhaDoPontoDeTesteTrait;

    private const CHAVE = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    private Tenant $escritorio;
    private User $pessoa;
    private CadastroFacialDoPontoRepository&MockObject $cadastros;

    protected function setUp(): void
    {
        $this->escritorio = new Tenant();
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($this->escritorio, 7);
        $this->pessoa = (new User())->setEmail('ana@teste.com')->setFullName('Ana');
        (new \ReflectionProperty(User::class, 'id'))->setValue($this->pessoa, 70);
        $this->cadastros = $this->createMock(CadastroFacialDoPontoRepository::class);
    }

    #[TestDox('Sem o módulo do ponto: autorizar, recusar e gravar o template recusam (sem_modulo) sem travar nem gravar nada')]
    public function testSemModulo(): void
    {
        $this->cadastros->expects(self::never())->method('daPessoaTravado');
        $this->cadastros->expects(self::never())->method('salvar');

        foreach ($this->acoes(modulo: false) as $acao) {
            $this->recusa(CadastroFacialRecusadoException::SEM_MODULO, $acao);
        }
        self::assertSame([], $this->eventosDaTrilha);
    }

    #[TestDox('Facial desligada pelo Master ou pelo escritório: autorizar, recusar e gravar o template recusam (desligada) sem travar nem gravar nada')]
    public function testFacialDesligada(): void
    {
        $this->cadastros->expects(self::never())->method('daPessoaTravado');

        foreach ([$this->acoes(global: false), $this->acoes(escritorio: false)] as $acoes) {
            foreach ($acoes as $acao) {
                $this->recusa(CadastroFacialRecusadoException::DESLIGADA, $acao);
            }
        }
        self::assertSame([], $this->eventosDaTrilha);
    }

    #[TestDox('Autorizar pela primeira vez: cria o cadastro da própria pessoa no escritório, com IP e navegador, e registra "Facial autorizada" só com o nome')]
    public function testAutorizarPrimeiraVez(): void
    {
        $this->cadastros->expects(self::once())->method('daPessoaTravado')->with($this->escritorio, $this->pessoa)->willReturn(null);
        $gravado = null;
        $this->cadastros->expects(self::once())->method('salvar')->willReturnCallback(static function (CadastroFacialDoPonto $c, bool $flush) use (&$gravado): void {
            self::assertTrue($flush);
            $gravado = $c;
        });

        $saida = $this->autorizar()->executar($this->decisao());

        self::assertInstanceOf(CadastroFacialDoPonto::class, $gravado);
        self::assertSame([$this->escritorio, $this->pessoa, true, '10.0.0.1', 'Firefox'], [$gravado->getTenant(), $gravado->getUser(), $gravado->estaAutorizado(), $gravado->getIp(), $gravado->getNavegador()]);
        self::assertSame(['situacao' => 'autorizado', 'desde' => '01/12/2026'], $saida->paraJson());
        self::assertSame([['facial_autorizada', 7, 70, ['colaborador_id' => 70, 'colaborador' => 'Ana']]], $this->eventos());
    }

    #[TestDox('Autorizar de novo com o mesmo texto: nada grava, a trilha não repete')]
    public function testAutorizarDeNovoNaoRepete(): void
    {
        $existente = CadastroFacialDoPonto::autorizado($this->escritorio, $this->pessoa, CadastroFacialDoPonto::VERSAO_DO_TEXTO, null, null, new \DateTimeImmutable('2026-11-20'));
        $this->cadastros->method('daPessoaTravado')->willReturn($existente);
        $this->cadastros->expects(self::never())->method('salvar');

        self::assertSame(['situacao' => 'autorizado', 'desde' => '20/11/2026'], $this->autorizar()->executar($this->decisao())->paraJson());
        self::assertSame([], $this->eventosDaTrilha);
    }

    #[TestDox('Autorizar depois de recusar: a autorização substitui a recusa e entra na trilha')]
    public function testAutorizarDepoisDeRecusar(): void
    {
        $existente = CadastroFacialDoPonto::recusado($this->escritorio, $this->pessoa, 1, null, null, new \DateTimeImmutable('2026-11-20'));
        $this->cadastros->method('daPessoaTravado')->willReturn($existente);
        $this->cadastros->expects(self::once())->method('salvar')->with(self::identicalTo($existente), true);

        $this->autorizar()->executar($this->decisao());

        self::assertTrue($existente->estaAutorizado());
        self::assertSame(['facial_autorizada'], array_column($this->eventosDaTrilha, 'acao'));
    }

    #[TestDox('Recusar depois de autorizar: o template sai na hora e "Facial não autorizada" entra na trilha, sem dado biométrico')]
    public function testRecusarApagaOTemplate(): void
    {
        $existente = CadastroFacialDoPonto::autorizado($this->escritorio, $this->pessoa, 1, null, null, new \DateTimeImmutable('2026-11-20'));
        $existente->gravarTemplate('cifrado', 1, CadastroFacialDoPonto::MODELO_SFACE);
        $this->cadastros->method('daPessoaTravado')->willReturn($existente);
        $this->cadastros->expects(self::once())->method('salvar')->with(self::identicalTo($existente), true);

        $saida = $this->recusar()->executar($this->decisao());

        self::assertFalse($existente->temTemplate());
        self::assertSame('recusado', $saida->situacao);
        self::assertSame([['facial_nao_autorizada', 7, 70, ['colaborador_id' => 70, 'colaborador' => 'Ana']]], $this->eventos());
    }

    #[TestDox('Recusar pela primeira vez cria a recusa; recusar de novo não repete')]
    public function testRecusarPrimeiraVezENaoRepete(): void
    {
        $recusa = null;
        $this->cadastros->method('daPessoaTravado')->willReturnCallback(static function () use (&$recusa): ?CadastroFacialDoPonto {
            return $recusa;
        });
        $this->cadastros->expects(self::once())->method('salvar')->willReturnCallback(static function (CadastroFacialDoPonto $c) use (&$recusa): void {
            $recusa = $c;
        });

        $this->recusar()->executar($this->decisao());
        $this->recusar()->executar($this->decisao());

        self::assertInstanceOf(CadastroFacialDoPonto::class, $recusa);
        self::assertFalse($recusa->estaAutorizado());
        self::assertSame(['facial_nao_autorizada'], array_column($this->eventosDaTrilha, 'acao'));
    }

    #[TestDox('Excluir: apaga a linha da própria pessoa e registra "Cadastro facial excluído"; sem cadastro, nada muda e a trilha fica')]
    public function testExcluir(): void
    {
        $existente = CadastroFacialDoPonto::autorizado($this->escritorio, $this->pessoa, 1, null, null, new \DateTimeImmutable('2026-11-20'));
        $this->cadastros->expects(self::exactly(2))->method('daPessoaTravado')->with($this->escritorio, $this->pessoa)->willReturnOnConsecutiveCalls($existente, null);
        $this->cadastros->expects(self::once())->method('remover')->with(self::identicalTo($existente), true);

        self::assertSame(['situacao' => 'sem_cadastro', 'desde' => null], $this->excluir()->executar($this->pessoa, $this->escritorio)->paraJson());
        self::assertSame(['situacao' => 'sem_cadastro', 'desde' => null], $this->excluir()->executar($this->pessoa, $this->escritorio)->paraJson());
        self::assertSame([['cadastro_facial_excluido', 7, 70, ['colaborador_id' => 70, 'colaborador' => 'Ana']]], $this->eventos());
    }

    #[TestDox('LGPD: excluir não depende da facial valendo nem do módulo do ponto (o caso de uso nem recebe a porta de acesso)')]
    public function testExcluirSemExigirAcesso(): void
    {
        $existente = CadastroFacialDoPonto::autorizado($this->escritorio, $this->pessoa, 1, null, null, new \DateTimeImmutable('2026-11-20'));
        $this->cadastros->expects(self::once())->method('daPessoaTravado')->with($this->escritorio, $this->pessoa)->willReturn($existente);
        $this->cadastros->expects(self::once())->method('remover')->with(self::identicalTo($existente), true);

        self::assertSame('sem_cadastro', $this->excluir()->executar($this->pessoa, $this->escritorio)->situacao);
        self::assertSame(['cadastro_facial_excluido'], array_column($this->eventosDaTrilha, 'acao'));
        $parametros = (new \ReflectionMethod(ExcluirCadastroFacialUseCase::class, '__construct'))->getParameters();
        self::assertNotContains(AcessoAoCadastroFacial::class, array_map(static fn (\ReflectionParameter $p): string => (string) $p->getType(), $parametros));
    }

    #[TestDox('Gravar o template: cifra com o escritório e a pessoa, guarda as versões e não entra na trilha')]
    public function testGravarTemplate(): void
    {
        $existente = CadastroFacialDoPonto::autorizado($this->escritorio, $this->pessoa, 1, null, null, new \DateTimeImmutable('2026-11-20'));
        $this->cadastros->method('daPessoaTravado')->willReturn($existente);
        $this->cadastros->expects(self::once())->method('salvar')->with(self::identicalTo($existente), true);
        $cofre = new CofreDoTemplateFacial(self::CHAVE);

        $this->gravar($cofre)->executar($this->pessoa, $this->escritorio, ResultadoFacial::aprovado(self::vetor()));

        self::assertSame([1, 'sface_2021dec'], [$existente->getVersaoChave(), $existente->getVersaoModelo()]);
        self::assertCount(128, $cofre->decifrar((string) $existente->templateCifrado(), $this->escritorio, $this->pessoa));
        self::assertSame([], $this->eventosDaTrilha);
    }

    #[TestDox('Gravar o template sem autorização (sem cadastro ou recusado): recusa (sem_autorizacao) e nada grava')]
    public function testGravarSemAutorizacao(): void
    {
        $recusado = CadastroFacialDoPonto::recusado($this->escritorio, $this->pessoa, 1, null, null, new \DateTimeImmutable('2026-11-20'));
        $this->cadastros->method('daPessoaTravado')->willReturnOnConsecutiveCalls(null, $recusado);
        $this->cadastros->expects(self::never())->method('salvar');

        foreach ([1, 2] as $vez) {
            $this->recusa(CadastroFacialRecusadoException::SEM_AUTORIZACAO, fn () => $this->gravar()->executar($this->pessoa, $this->escritorio, ResultadoFacial::aprovado(self::vetor())));
        }
        self::assertFalse($recusado->temTemplate());
    }

    #[TestDox('Gravar o template com o cofre sem chave: recusa (indisponivel) antes de travar; resultado não aprovado é erro de quem chama')]
    public function testGravarSemChaveOuSemAprovacao(): void
    {
        $this->cadastros->expects(self::never())->method('daPessoaTravado');

        $this->recusa(CadastroFacialRecusadoException::INDISPONIVEL, fn () => $this->gravar(new CofreDoTemplateFacial(''))->executar($this->pessoa, $this->escritorio, ResultadoFacial::aprovado(self::vetor())));
        $this->expectException(\InvalidArgumentException::class);
        $this->gravar()->executar($this->pessoa, $this->escritorio, ResultadoFacial::recusado(ResultadoFacial::MOTIVO_SEM_ROSTO));
    }

    /** @return list<array{mixed, mixed, mixed, mixed}> ação, escritório, autor e detalhe de cada evento da trilha */
    private function eventos(): array
    {
        return array_map(static fn (array $e): array => [$e['acao'], $e['tenant_id'], $e['autor_id'], $e['detalhe']], $this->eventosDaTrilha);
    }

    private function decisao(): DecisaoFacialInput
    {
        return new DecisaoFacialInput($this->pessoa, $this->escritorio, '10.0.0.1', 'Firefox');
    }

    /** @return list<\Closure> */
    private function acoes(bool $modulo = true, bool $global = true, bool $escritorio = true): array
    {
        $acesso = $this->acesso($modulo, $global, $escritorio);

        return [
            fn () => $this->autorizar($acesso)->executar($this->decisao()),
            fn () => $this->recusar($acesso)->executar($this->decisao()),
            fn () => $this->gravar(null, $acesso)->executar($this->pessoa, $this->escritorio, ResultadoFacial::aprovado(self::vetor())),
        ];
    }

    private function autorizar(?AcessoAoCadastroFacial $acesso = null): AutorizarFacialUseCase
    {
        return new AutorizarFacialUseCase($acesso ?? $this->acesso(), $this->cadastros, $this->trilhaDeTeste(), new MockClock('2026-12-01 09:00:00'));
    }

    private function recusar(?AcessoAoCadastroFacial $acesso = null): RecusarFacialUseCase
    {
        return new RecusarFacialUseCase($acesso ?? $this->acesso(), $this->cadastros, $this->trilhaDeTeste(), new MockClock('2026-12-01 09:00:00'));
    }

    private function excluir(): ExcluirCadastroFacialUseCase
    {
        return new ExcluirCadastroFacialUseCase($this->cadastros, $this->trilhaDeTeste());
    }

    private function gravar(?CofreDoTemplateFacial $cofre = null, ?AcessoAoCadastroFacial $acesso = null): GravarTemplateFacialUseCase
    {
        return new GravarTemplateFacialUseCase($acesso ?? $this->acesso(), $this->cadastros, $cofre ?? new CofreDoTemplateFacial(self::CHAVE), $this->trilhaDeTeste());
    }

    /** A porta de verdade, com o Global do Master, a chave do escritório e o módulo do ponto escolhidos. */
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

    /** @return list<float> */
    private static function vetor(): array
    {
        return array_map(static fn (int $i): float => cos($i) / 4, range(0, 127));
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
