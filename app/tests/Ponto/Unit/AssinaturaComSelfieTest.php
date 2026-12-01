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
use App\Ponto\Entity\ConfiguracaoDoPonto;
use App\Ponto\Entity\JornadaColaborador;
use App\Ponto\Repository\ConfiguracaoDoPontoRepository;
use App\Ponto\Repository\JornadaColaboradorRepository;
use App\Ponto\Service\AssinaturaComSelfie;
use App\Ponto\Service\FuncoesDoPonto;
use App\Ponto\Service\HistoricoDeJornadas;
use App\Service\PermissionChecker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * A regra de quando a assinatura da folha pede selfie e localização (spec ponto-folha-code128-e-selfie, M16.1, §3):
 * `exige = Global liberado E (pessoa !== null ? pessoa : escritório)`, com a escolha da pessoa vinda da versão da
 * jornada que vale na data.
 */
#[CoversClass(AssinaturaComSelfie::class)]
#[Group('ponto')]
final class AssinaturaComSelfieTest extends TestCase
{
    /** @return iterable<string, array{bool, bool, ?bool, bool}> */
    public static function combinacoes(): iterable
    {
        foreach ([true, false] as $global) {
            foreach ([true, false] as $escritorio) {
                foreach ([null, true, false] as $pessoa) {
                    $esperado = $global && ($pessoa ?? $escritorio);
                    $nome = sprintf('Global %s, escritório %s, pessoa %s', $global ? 'ligado' : 'desligado', $escritorio ? 'ligado' : 'desligado', $pessoa === null ? 'segue o escritório' : ($pessoa ? 'ligada' : 'desligada'));

                    yield $nome => [$global, $escritorio, $pessoa, $esperado];
                }
            }
        }
    }

    #[DataProvider('combinacoes')]
    #[TestDox('$_dataName')]
    public function testCombinacoes(bool $global, bool $escritorio, ?bool $pessoa, bool $esperado): void
    {
        $tenant = new Tenant();
        $jornada = (new JornadaColaborador())->setValeAPartirDe(new \DateTimeImmutable('2026-01-01'))->setAssinaturaComSelfie($pessoa);

        $regra = $this->regra($global, $escritorio, HistoricoDeJornadas::deUma($jornada));

        self::assertSame($esperado, $regra->exige(new User(), $tenant, new \DateTimeImmutable('2026-11-02')));
        self::assertSame($global, $regra->liberadaPeloMaster());
        self::assertSame($escritorio, $regra->padraoDoEscritorio($tenant));
    }

    #[TestDox('Sem jornada pessoal: segue o escritório')]
    public function testSemJornadaSegueOEscritorio(): void
    {
        $data = new \DateTimeImmutable('2026-11-02');

        self::assertTrue($this->regra(true, true, null)->exige(new User(), new Tenant(), $data));
        self::assertFalse($this->regra(true, false, null)->exige(new User(), new Tenant(), $data));
    }

    #[TestDox('Jornada versionada: vale a escolha da versão vigente na data da assinatura')]
    public function testVersaoVigenteNaData(): void
    {
        $antiga = (new JornadaColaborador())->setValeAPartirDe(new \DateTimeImmutable('2026-01-01'))->setAssinaturaComSelfie(true);
        $nova = (new JornadaColaborador())->setValeAPartirDe(new \DateTimeImmutable('2026-11-01'))->setAssinaturaComSelfie(false);
        $regra = $this->regra(true, false, HistoricoDeJornadas::das([$antiga, $nova]));

        self::assertTrue($regra->exige(new User(), new Tenant(), new \DateTimeImmutable('2026-10-31')));
        self::assertFalse($regra->exige(new User(), new Tenant(), new \DateTimeImmutable('2026-11-01')));
    }

    #[TestDox('Aba Jornada: sem a liberação do Master, null (a chave não aparece); senão, a escolha da versão ou o escritório')]
    public function testNaAbaDaJornada(): void
    {
        $tenant = new Tenant();
        $semEscolha = new JornadaColaborador();
        $desligada = (new JornadaColaborador())->setAssinaturaComSelfie(false);

        self::assertNull($this->regra(false, true, null)->naAbaDaJornada($desligada, $tenant));
        self::assertTrue($this->regra(true, true, null)->naAbaDaJornada(null, $tenant), 'sem jornada, segue o escritório');
        self::assertTrue($this->regra(true, true, null)->naAbaDaJornada($semEscolha, $tenant), 'sem escolha, segue o escritório');
        self::assertFalse($this->regra(true, true, null)->naAbaDaJornada($desligada, $tenant), 'a escolha da pessoa vale mais');
        self::assertFalse($this->regra(true, false, null)->naAbaDaJornada(null, $tenant));
    }

    private function regra(bool $global, bool $escritorio, ?HistoricoDeJornadas $historico): AssinaturaComSelfie
    {
        $estados = $this->createStub(RecursoEstadoRepository::class);
        $gravados = [];
        if (!$global) {
            $gravados[FuncoesDoPonto::ASSINATURA_COM_SELFIE] = new RecursoEstado(FuncoesDoPonto::ASSINATURA_COM_SELFIE);
            $gravados[FuncoesDoPonto::ASSINATURA_COM_SELFIE]->desativar(null, null, null, new \DateTimeImmutable('2026-11-01'));
        }
        $estados->method('todosPorChave')->willReturn($gravados);
        $recursos = new RecursosDoSistema($estados, new MockClock('2026-11-09 10:00:00'), $this->createStub(Security::class), new RegraDosMasters($this->createStub(ContasDoSistemaRepository::class)), new RequestStack(), new NullLogger());
        $configuracao = null;
        if ($escritorio) {
            $configuracao = new ConfiguracaoDoPonto(new Tenant());
            $configuracao->definir(FuncoesDoPonto::ASSINATURA_COM_SELFIE, true, new User(), new \DateTimeImmutable());
        }
        $configuracoes = $this->createStub(ConfiguracaoDoPontoRepository::class);
        $configuracoes->method('doTenant')->willReturn($configuracao);
        $jornadas = $this->createStub(JornadaColaboradorRepository::class);
        $jornadas->method('historicoDe')->willReturn($historico);

        return new AssinaturaComSelfie(new FuncoesDoPonto($recursos, $configuracoes, $this->createStub(PermissionChecker::class)), $jornadas);
    }
}
