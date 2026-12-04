<?php

declare(strict_types=1);

namespace App\Tests\Djen\Functional;

use App\Djen\Controller\ProcessosDaOabController;
use App\Djen\Repository\ProcessosDaOabRepository;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\Entity\NivelDeAcesso;
use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\PastaProcesso;
use App\Processo\Entity\Processo;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Pasta\Functional\CriaCenarioDoCadeadoFuncionalTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * Processo ligado a duas pastas, uma que a pessoa vê e outra que o cadeado esconde: a busca do modal "Vincular
 * processo" mostra só o número da pasta que ela vê e não casa pelo cliente da pasta escondida.
 */
#[CoversClass(ProcessosDaOabController::class)]
#[CoversClass(ProcessosDaOabRepository::class)]
#[Group('djen')]
final class PastaOcultaNoModalDeProcessoTest extends JusPrimeWebTestCase
{
    use CriaCenarioDoCadeadoFuncionalTrait;

    private const NUMERO = '07055555520268070001';

    private User $primario;
    private User $ana;
    private Tenant $tenant;
    private Pasta $pastaVisivel;
    private Pasta $pastaOculta;

    private function cenario(): void
    {
        $this->prepararCliente();
        [$this->primario, $this->tenant] = $this->criarEscritorio();
        $this->ana = $this->criarColaborador($this->tenant, 'Ana Equipe', ['modules.djen.view', 'modules.processos.view', 'resources.pasta.view', 'resources.pasta.edit']);
        $this->pastaOculta = $this->criarPasta($this->tenant, 'CLIENTE RESERVADO SA');
        // Número fixo: os algarismos do termo também procuram no número do processo, e um número sorteado poderia coincidir.
        $this->pastaOculta->setNup('CADRSV999');
        $this->pastaVisivel = $this->criarPasta($this->tenant, 'CLIENTE ABERTO LTDA');

        $processo = new Processo();
        $processo->setTenant($this->tenant);
        $processo->setNumeroProcesso(self::NUMERO);
        $processo->setClasseProcessual('Procedimento Comum');
        $this->em()->persist($processo);
        foreach ([[$this->pastaOculta, true], [$this->pastaVisivel, false]] as [$pasta, $principal]) {
            $vinculo = new PastaProcesso($pasta, $processo);
            $vinculo->setPrincipal($principal);
            $this->em()->persist($vinculo);
            $pasta->getPastaProcessos()->add($vinculo);
        }
        $this->em()->flush();

        $this->trancar($this->pastaOculta, $this->primario, []);
        $this->trancar($this->pastaVisivel, $this->primario, [[$this->ana, NivelDeAcesso::Visualizar]]);
    }

    /** @return list<array{numero: string, tribunal: string, pasta: ?string}> */
    private function buscar(string $termo): array
    {
        $this->entrar($this->ana, $this->tenant);
        $this->client->request('GET', '/push-processual/processos/cadastrados', ['q' => $termo]);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    #[Test]
    public function buscaMostraSoAPastaQueAPessoaVe(): void
    {
        $this->cenario();

        $achados = $this->buscar('0705555');

        self::assertCount(1, $achados);
        self::assertSame($this->pastaVisivel->getNup(), $achados[0]['pasta']);
    }

    #[Test]
    public function buscaPeloClienteDaPastaEscondidaNaoEncontra(): void
    {
        $this->cenario();

        self::assertSame([], $this->buscar('RESERVADO'));
        self::assertSame([], $this->buscar($this->pastaOculta->getNup()));
    }

    #[Test]
    public function buscaPeloClienteDaPastaQueAPessoaVeSegueEncontrando(): void
    {
        $this->cenario();

        $achados = $this->buscar('ABERTO');

        self::assertCount(1, $achados);
        self::assertSame($this->pastaVisivel->getNup(), $achados[0]['pasta']);
    }

    #[Test]
    public function primarioContinuaVendoAPastaPrincipal(): void
    {
        $this->cenario();
        $this->entrar($this->primario, $this->tenant);

        $this->client->request('GET', '/push-processual/processos/cadastrados', ['q' => 'RESERVADO']);

        $achados = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertCount(1, $achados);
        self::assertSame($this->pastaOculta->getNup(), $achados[0]['pasta']);
    }
}
