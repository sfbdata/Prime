<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Functional;

use App\Cliente\Entity\ClientePF;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Expediente\Controller\ExpedienteController;
use App\Pasta\Entity\Pasta;
use App\Tests\Factory\Cliente\ClientePFFactory;
use App\Tests\Factory\Cliente\ClientePJFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Pasta\Functional\CriaCenarioDoCadeadoFuncionalTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Nova Pasta com cliente já cadastrado (M1, PR 3): painel do cliente, conferência dos 3 últimos dígitos e o pasta_new
 * com `cliente_id`. O documento inteiro nunca aparece na resposta; fora do alcance é sempre 404.
 */
#[CoversClass(ExpedienteController::class)]
final class NovaPastaClienteExistenteTest extends JusPrimeWebTestCase
{
    use CriaCenarioDoCadeadoFuncionalTrait;

    private const CPF = '529.982.247-25';
    private const PERMISSOES = ['modules.expediente.view', 'modules.pastas.view', 'resources.pasta.view', 'resources.pasta.edit'];

    private Tenant $tenant;
    private User $primario;
    private ClientePF $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararCliente();
        [$this->primario, $this->tenant] = $this->criarEscritorio();
        $this->cliente = ClientePFFactory::createOne(['tenant' => $this->tenant, 'nomeCompleto' => 'Maria Cadastro', 'cpf' => self::CPF])->_real();
        $this->em()->flush();
    }

    #[TestDox('painel: documento sem o final, pastas, NUPs mais recentes primeiro (até 8), faltam e nenhuma forma do CPF inteiro')]
    public function testPainelDoCliente(): void
    {
        $nups = [];
        foreach (range(1, 9) as $i) {
            $pasta = $this->criarPasta($this->tenant, 'MARIA CADASTRO');
            $pasta->setDataAbertura(new \DateTimeImmutable('2026-01-' . sprintf('%02d', $i)));
            $pasta->addCliente($this->cliente);
            $nups[$i] = $pasta->getNup();
        }
        $this->em()->flush();
        $this->entrar($this->primario, $this->tenant);

        $this->client->request('GET', '/expediente/nova-pasta/clientes/' . $this->cliente->getId());

        self::assertResponseIsSuccessful();
        $corpo = (string) $this->client->getResponse()->getContent();
        $dados = json_decode($corpo, true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(['id', 'nome', 'tipo', 'documento', 'pastas', 'nups', 'outras', 'qualificacao', 'faltam'], array_keys($dados));
        self::assertSame(['CPF', '529.982.2**-**', 9, true], [$dados['tipo'], $dados['documento'], $dados['pastas'], $dados['outras']]);
        self::assertSame(array_values(array_reverse(\array_slice($nups, 1, 8, true))), $dados['nups']);
        self::assertStringContainsString('529.982.2**-**', $dados['qualificacao']);
        self::assertIsArray($dados['faltam']);
        foreach (['52998224725', self::CPF, '529.982.247'] as $proibido) {
            self::assertStringNotContainsString($proibido, $corpo);
        }
    }

    #[TestDox('painel de empresa: o CNPJ e o CPF do representante vão sem o final, em nenhuma forma inteira')]
    public function testPainelDeEmpresaEscondeORepresentante(): void
    {
        $empresa = ClientePJFactory::createOne([
            'tenant' => $this->tenant, 'razaoSocial' => 'Condomínio Teste', 'cnpj' => '11222333000181',
            'representanteLegal' => 'José Síndico', 'representanteCpf' => '111.444.777-35',
        ])->_real();
        $this->em()->flush();
        $this->entrar($this->primario, $this->tenant);

        $this->client->request('GET', '/expediente/nova-pasta/clientes/' . $empresa->getId());

        self::assertResponseIsSuccessful();
        $corpo = (string) $this->client->getResponse()->getContent();
        $dados = json_decode($corpo, true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(['CNPJ', '11.222.333/00**-**'], [$dados['tipo'], $dados['documento']]);
        self::assertStringContainsString('111.444.7**-**', $dados['qualificacao']);
        foreach (['11222333000181', '11.222.333/0001-81', '11144477735', '111.444.777-35', '111.444.777'] as $proibido) {
            self::assertStringNotContainsString($proibido, $corpo);
        }
    }

    #[TestDox('painel: CPF gravado com tamanho estranho também vai sem os 4 últimos dígitos')]
    public function testPainelComDocumentoDeTamanhoEstranho(): void
    {
        $estranho = ClientePFFactory::createOne(['tenant' => $this->tenant, 'nomeCompleto' => 'Cadastro Antigo', 'cpf' => '123.456.789'])->_real();
        $this->em()->flush();
        $this->entrar($this->primario, $this->tenant);

        $this->client->request('GET', '/expediente/nova-pasta/clientes/' . $estranho->getId());

        self::assertResponseIsSuccessful();
        $corpo = (string) $this->client->getResponse()->getContent();
        foreach (['123.456.789', '123456789'] as $proibido) {
            self::assertStringNotContainsString($proibido, $corpo);
        }
    }

    #[TestDox('painel: cliente de outro escritório e inexistente dão 404 com a mensagem')]
    public function testPainelForaDoEscritorio(): void
    {
        $outro = ClientePFFactory::createOne(['nomeCompleto' => 'Cliente Alheio'])->_real();
        $this->em()->flush();
        $this->entrar($this->primario, $this->tenant);

        foreach ([$outro->getId(), 99999999] as $id) {
            $this->client->request('GET', '/expediente/nova-pasta/clientes/' . $id);
            self::assertResponseStatusCodeSame(404);
            self::assertSame(['erro' => 'Cliente não encontrado.'], $this->resposta());
        }
    }

    #[TestDox('restrito (regra do dono 11/12/2026): cliente fora do escopo abre no painel, confere e liga a pasta nova; a pasta antiga segue fora')]
    public function testRestritoForaDoEscopo(): void
    {
        $rita = $this->criarColaborador($this->tenant, 'Rita Restrita', [...self::PERMISSOES, 'modules.clientes.view', 'resources.cliente.view']);
        $this->em()->getRepository(\App\Entity\Auth\UserTenant::class)->findOneBy(['user' => $rita, 'tenant' => $this->tenant])
            ?->getTenantRole()?->restringirAsPastasSobResponsabilidade('Prospectador');
        $pasta = $this->criarPasta($this->tenant, 'MARIA CADASTRO');
        $pasta->setResponsavel($this->primario);
        $pasta->addCliente($this->cliente);
        $this->em()->flush();
        $this->entrar($rita, $this->tenant);

        $this->client->request('GET', '/expediente/nova-pasta/clientes/' . $this->cliente->getId());
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString((string) $pasta->getNup(), (string) $this->client->getResponse()->getContent(), 'a pasta antiga segue protegida');
        self::assertArrayHasKey('qualificacao', $this->resposta(), 'os dados do cliente o funcionário pode ver');
        $this->conferir($this->cliente->getId(), '725');
        self::assertSame(['confere' => true], $this->resposta());

        $this->criar(['nome_cliente' => 'maria', 'nome_acao' => 'Novo contrato', 'cliente_id' => $this->cliente->getId(), 'cliente_digitos' => '725']);
        self::assertResponseIsSuccessful();
        $json = $this->resposta();
        $nova = $this->em()->getRepository(Pasta::class)->findOneBy(['nup' => $json['nup'], 'tenant' => $this->tenant]);
        self::assertSame($this->cliente->getId(), $nova?->getClientePrincipal()?->getId());
    }

    #[TestDox('só com o módulo pastas (Minhas Demandas) acessa busca, painel e conferência')]
    public function testSoComModuloPastas(): void
    {
        $so = $this->criarColaborador($this->tenant, 'So Pastas', ['modules.pastas.view', 'modules.clientes.view', 'resources.cliente.view']);
        $this->entrar($so, $this->tenant);

        $this->client->request('GET', '/expediente/nova-pasta/clientes?q=maria');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/expediente/nova-pasta/clientes/' . $this->cliente->getId());
        self::assertResponseIsSuccessful();
        $this->conferir($this->cliente->getId(), '725');
        self::assertSame(['confere' => true], $this->resposta());
    }

    #[TestDox('sem o módulo Expediente nem pastas: 403 na busca, no painel e na conferência')]
    public function testSemModulo(): void
    {
        $sem = $this->criarColaborador($this->tenant, 'Sem Modulo', ['modules.clientes.view']);
        $this->entrar($sem, $this->tenant);

        $this->client->request('GET', '/expediente/nova-pasta/clientes?q=maria');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/expediente/nova-pasta/clientes/' . $this->cliente->getId());
        self::assertResponseStatusCodeSame(403);
        $this->conferir($this->cliente->getId(), '725');
        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('conferir: confere com os 3 últimos dígitos (aceita pontuação), não confere com outros; sem token é 403')]
    public function testConferir(): void
    {
        $this->entrar($this->primario, $this->tenant);

        $this->conferir($this->cliente->getId(), '725');
        self::assertSame(['confere' => true], $this->resposta());
        $this->conferir($this->cliente->getId(), '-725');
        self::assertSame(['confere' => true], $this->resposta());
        foreach (['724', '25', '', '7255'] as $errado) {
            $this->conferir($this->cliente->getId(), $errado);
            self::assertSame(['confere' => false], $this->resposta(), $errado);
        }
        $this->conferir($this->cliente->getId(), '725', 'errado');
        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('conferir: sem limite de tentativas (decisão do dono, 11/12/2026); depois de 11 erros o dígito certo confere')]
    public function testConferirSemLimite(): void
    {
        $this->entrar($this->primario, $this->tenant);
        foreach (range(1, 11) as $i) {
            $this->conferir($this->cliente->getId(), '000');
            self::assertSame(['confere' => false], $this->resposta());
        }

        $this->conferir($this->cliente->getId(), '725');

        self::assertSame(['confere' => true], $this->resposta());
    }

    #[TestDox('pasta_new com cliente conferido: liga o cadastro escolhido e usa o nome do cadastro em maiúsculas')]
    public function testCriarComCliente(): void
    {
        $this->entrar($this->primario, $this->tenant);

        $this->criar(['nome_cliente' => 'outro nome digitado', 'nome_acao' => 'Ação X', 'cliente_id' => $this->cliente->getId(), 'cliente_digitos' => '725']);

        self::assertResponseIsSuccessful();
        $json = $this->resposta();
        self::assertSame(['ok', 'MARIA CADASTRO'], [$json['status'], $json['cliente']]);
        $pasta = $this->em()->getRepository(Pasta::class)->findOneBy(['nup' => $json['nup'], 'tenant' => $this->tenant]);
        self::assertSame('MARIA CADASTRO', $pasta->getNomeCliente());
        self::assertSame($this->cliente->getId(), $pasta->getClientePrincipal()?->getId());
    }

    #[TestDox('pasta_new: dígitos errados dão 422 e não criam pasta; cliente de outro escritório dá 404')]
    public function testCriarRecusas(): void
    {
        $outro = ClientePFFactory::createOne(['nomeCompleto' => 'Cliente Alheio'])->_real();
        $this->em()->flush();
        $this->entrar($this->primario, $this->tenant);

        $this->criar(['nome_cliente' => 'x', 'cliente_id' => $this->cliente->getId(), 'cliente_digitos' => '000']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Os 3 últimos dígitos do documento não conferem.', $this->resposta()['erro']);
        $this->criar(['nome_cliente' => 'x', 'cliente_id' => $outro->getId(), 'cliente_digitos' => '725']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('Cliente não encontrado.', $this->resposta()['erro']);
        self::assertSame(0, $this->em()->getRepository(Pasta::class)->count(['tenant' => $this->tenant]));
    }

    #[TestDox('pasta_new: sem cliente_id segue como hoje (nome digitado, sem cadastro ligado)')]
    public function testCriarSemClienteIdComoHoje(): void
    {
        $this->entrar($this->primario, $this->tenant);

        $this->criar(['nome_cliente' => 'Fulano Digitado', 'nome_acao' => 'Ação']);

        self::assertResponseIsSuccessful();
        $pasta = $this->em()->getRepository(Pasta::class)->findOneBy(['nup' => $this->resposta()['nup'], 'tenant' => $this->tenant]);
        self::assertSame('FULANO DIGITADO', $pasta->getNomeCliente()); // a entidade grava em maiúsculas
        self::assertCount(0, $pasta->getClientes());
    }

    /** @param array<string, mixed> $dados */
    private function criar(array $dados): void
    {
        $this->client->xmlHttpRequest('POST', '/pasta/nova', $dados, [], ['HTTP_X_CSRF_TOKEN' => 'TOKEN_ajax']);
    }

    private function conferir(int $id, string $digitos, string $token = 'TOKEN_ajax'): void
    {
        $this->client->xmlHttpRequest('POST', '/expediente/nova-pasta/clientes/' . $id . '/conferir', ['digitos' => $digitos], [], ['HTTP_X_CSRF_TOKEN' => $token]);
    }

    /** @return array<string, mixed> */
    private function resposta(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }
}
