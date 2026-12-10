<?php

declare(strict_types=1);

namespace App\Tests\Pasta\Functional;

use App\Cliente\Entity\ClientePF;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Pasta\DTO\CriarPastaDTO;
use App\Pasta\Entity\Pasta;
use App\Pasta\UseCase\CriarPastaUseCase;
use App\Tests\Factory\Cliente\ClientePFFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * Nova pasta com o nome de um cliente que já tem cadastro: a pasta só é ligada ao cadastro quando quem cria pode ver
 * esse cliente. Sem a permissão, nasce só com o nome digitado.
 */
#[CoversClass(CriarPastaUseCase::class)]
#[Group('pasta')]
final class CriarPastaLigaClienteSoQuemVeTest extends JusPrimeWebTestCase
{
    use CriaCenarioDoCadeadoFuncionalTrait;

    private Tenant $tenant;
    private ClientePF $cliente;

    private function cenario(): void
    {
        $this->prepararCliente();
        [, $this->tenant] = $this->criarEscritorio();
        $this->cliente = ClientePFFactory::createOne(['tenant' => $this->tenant, 'nomeCompleto' => 'CLIENTE JA CADASTRADO'])->_real();
        $existente = $this->criarPasta($this->tenant, 'CLIENTE JA CADASTRADO');
        $existente->addCliente($this->cliente);
        $this->em()->flush();
    }

    private function criarComo(User $quem): Pasta
    {
        $pasta = static::getContainer()->get(CriarPastaUseCase::class)->executar(
            new CriarPastaDTO(nomeCliente: 'Cliente Ja Cadastrado', vincularAoCadastroDoMesmoNome: true),
            $quem,
            $this->tenant,
        );
        $id = $pasta->getId();
        $this->em()->clear();

        return $this->em()->find(Pasta::class, $id);
    }

    #[Test]
    public function quemNaoVeOClienteCriaAPastaSoComONomeDigitado(): void
    {
        $this->cenario();
        $ana = $this->criarColaborador($this->tenant, 'Ana Sem Clientes', ['modules.pastas.view', 'resources.pasta.view', 'resources.pasta.edit']);

        $pasta = $this->criarComo($ana);

        self::assertSame('CLIENTE JA CADASTRADO', $pasta->getNomeCliente());
        self::assertCount(0, $pasta->getClientes());
        self::assertNull($pasta->getClientePrincipal());
    }

    #[Test]
    public function quemVeOClienteContinuaComAPastaLigadaAoCadastro(): void
    {
        $this->cenario();
        $bia = $this->criarColaborador($this->tenant, 'Bia Com Clientes', ['modules.pastas.view', 'modules.clientes.view', 'resources.pasta.view', 'resources.pasta.edit', 'resources.cliente.view']);

        $pasta = $this->criarComo($bia);

        self::assertCount(1, $pasta->getClientes());
        self::assertSame($this->cliente->getId(), $pasta->getClientePrincipal()?->getId());
    }

    #[Test]
    public function outraPessoaComPermissaoDeVerClientesTambemFicaLigada(): void
    {
        $this->cenario();
        $outra = $this->criarColaborador($this->tenant, 'Outra Pessoa', ['modules.pastas.view', 'resources.pasta.view', 'resources.pasta.edit', 'resources.cliente.view']);

        $pasta = $this->criarComo($outra);

        self::assertSame($this->cliente->getId(), $pasta->getClientePrincipal()?->getId());
    }

    #[Test]
    public function clienteEscolhidoNaNovaPastaLigaEsseCadastroEMesmoComOutroNomeDigitado(): void
    {
        $this->cenario();
        $outroMesmoNome = ClientePFFactory::createOne(['tenant' => $this->tenant, 'nomeCompleto' => 'CLIENTE JA CADASTRADO'])->_real();
        $this->em()->flush();
        $bia = $this->criarColaborador($this->tenant, 'Bia Escolhe', ['modules.pastas.view', 'resources.pasta.view', 'resources.pasta.edit', 'resources.cliente.view']);

        $pasta = static::getContainer()->get(CriarPastaUseCase::class)->executar(
            new CriarPastaDTO(nomeCliente: 'CLIENTE JA CADASTRADO', vincularAoCadastroDoMesmoNome: true, clienteId: $outroMesmoNome->getId()),
            $bia,
            $this->tenant,
        );

        self::assertSame([$outroMesmoNome->getId()], array_map(static fn ($c) => $c->getId(), $pasta->getClientes()->toArray()));
    }

    #[Test]
    public function clienteEscolhidoDeOutroEscritorioOuSemPermissaoNaoCriaPasta(): void
    {
        $this->cenario();
        $alheio = ClientePFFactory::createOne()->_real();
        $semPermissao = $this->criarColaborador($this->tenant, 'Ana Sem Ver', ['modules.pastas.view', 'resources.pasta.view', 'resources.pasta.edit']);
        $this->em()->flush();
        $usecase = static::getContainer()->get(CriarPastaUseCase::class);

        foreach ([[$alheio->getId(), $semPermissao], [$this->cliente->getId(), $semPermissao]] as [$id, $quem]) {
            try {
                $usecase->executar(new CriarPastaDTO(nomeCliente: 'X', clienteId: $id), $quem, $this->tenant);
                self::fail('devia recusar');
            } catch (\InvalidArgumentException $e) {
                self::assertSame('Cliente não encontrado.', $e->getMessage());
            }
        }
    }
}
