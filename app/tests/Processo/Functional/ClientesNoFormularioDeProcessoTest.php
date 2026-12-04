<?php

declare(strict_types=1);

namespace App\Tests\Processo\Functional;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Processo\Controller\ProcessoController;
use App\Tests\Factory\Cliente\ClientePFFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Pasta\Functional\CriaCenarioDoCadeadoFuncionalTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * O campo "Cliente" do cadastro de processo lista só os clientes que a pessoa pode ver (nome e CPF/CNPJ saem no HTML).
 */
#[CoversClass(ProcessoController::class)]
#[Group('processo')]
final class ClientesNoFormularioDeProcessoTest extends JusPrimeWebTestCase
{
    use CriaCenarioDoCadeadoFuncionalTrait;

    private User $primario;
    private Tenant $tenant;

    private function cenario(): void
    {
        $this->prepararCliente();
        [$this->primario, $this->tenant] = $this->criarEscritorio();
        ClientePFFactory::createOne(['tenant' => $this->tenant, 'nomeCompleto' => 'CLIENTE DO ESCRITORIO', 'cpf' => '529.982.247-25']);
    }

    /** @return list<string> */
    private function opcoes(): array
    {
        $crawler = $this->client->request('GET', '/processos/novo');
        self::assertResponseIsSuccessful();

        return $crawler->filter('option[data-documento]')->each(static fn ($o): string => (string) $o->attr('data-nome'));
    }

    #[Test]
    public function semPermissaoDeVerClienteOCampoNaoTraNenhumCadastro(): void
    {
        $this->cenario();
        $ana = $this->criarColaborador($this->tenant, 'Ana Processos', ['modules.processos.view']);
        $this->entrar($ana, $this->tenant);

        self::assertSame([], $this->opcoes());
        self::assertStringNotContainsString('529.982.247-25', (string) $this->client->getResponse()->getContent());
    }

    #[Test]
    public function comPermissaoDeVerClienteOCampoListaOsCadastros(): void
    {
        $this->cenario();
        $bia = $this->criarColaborador($this->tenant, 'Bia Processos', ['modules.processos.view', 'resources.cliente.view']);
        $this->entrar($bia, $this->tenant);

        self::assertSame(['CLIENTE DO ESCRITORIO'], $this->opcoes());
    }

    #[Test]
    public function primarioContinuaVendoTodosOsClientes(): void
    {
        $this->cenario();
        $this->entrar($this->primario, $this->tenant);

        self::assertSame(['CLIENTE DO ESCRITORIO'], $this->opcoes());
    }
}
