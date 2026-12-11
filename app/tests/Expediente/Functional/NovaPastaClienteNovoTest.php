<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Functional;

use App\Cliente\Entity\ClientePF;
use App\Cliente\Entity\ClientePJ;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Expediente\Controller\ExpedienteController;
use App\Pasta\Entity\Pasta;
use App\Tests\Factory\Cliente\ClientePFFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Pasta\Functional\CriaCenarioDoCadeadoFuncionalTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Nova Pasta com cliente novo pelo documento (M1, PR 4): a consulta do documento e o pasta_new com `cliente_documento`.
 */
#[CoversClass(ExpedienteController::class)]
final class NovaPastaClienteNovoTest extends JusPrimeWebTestCase
{
    use CriaCenarioDoCadeadoFuncionalTrait;

    private const CPF = '529.982.247-25';
    private const CPF_LIVRE = '111.444.777-35';
    private const CNPJ_LIVRE = '11.222.333/0001-81';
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

    #[TestDox('consulta: documento válido e livre, inválido e de tamanho errado')]
    public function testConsultaLivreEInvalido(): void
    {
        $this->entrar($this->primario, $this->tenant);

        self::assertSame(['tipo' => 'CPF', 'valido' => true, 'existe' => null], $this->consultar(self::CPF_LIVRE));
        self::assertSame(['tipo' => 'CNPJ', 'valido' => true, 'existe' => null], $this->consultar(self::CNPJ_LIVRE));
        self::assertSame(['tipo' => 'CPF', 'valido' => false, 'existe' => null], $this->consultar('111.444.777-36'));
        self::assertSame(['tipo' => '', 'valido' => false, 'existe' => null], $this->consultar('1234'));
    }

    #[TestDox('consulta: existe e a pessoa vê: nome em maiúsculas e as pastas dela; o documento nunca volta')]
    public function testConsultaExisteVisivel(): void
    {
        $this->criarPasta($this->tenant, 'MARIA CADASTRO')->addCliente($this->cliente);
        $this->em()->flush();
        $this->entrar($this->primario, $this->tenant);

        $this->postarDocumento(self::CPF);

        $corpo = (string) $this->client->getResponse()->getContent();
        $dados = json_decode($corpo, true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame(['id' => $this->cliente->getId(), 'nome' => 'MARIA CADASTRO', 'pastas' => 1], $dados['existe']);
        foreach (['52998224725', self::CPF, '529.982.247'] as $proibido) {
            self::assertStringNotContainsString($proibido, $corpo);
        }
    }

    #[TestDox('consulta: restrito fora do escopo acha o cliente (regra do dono 11/12/2026) sem contar a pasta que não vê; sem permissão de ver cliente, só oculto; outro escritório não aparece; sem módulo é 403')]
    public function testConsultaOcultoOutroEscritorioESemModulo(): void
    {
        $rita = $this->criarColaborador($this->tenant, 'Rita Restrita', [...self::PERMISSOES, 'modules.clientes.view', 'resources.cliente.view']);
        $this->em()->getRepository(\App\Entity\Auth\UserTenant::class)->findOneBy(['user' => $rita, 'tenant' => $this->tenant])
            ?->getTenantRole()?->restringirAsPastasSobResponsabilidade('Prospectador');
        $pasta = $this->criarPasta($this->tenant, 'MARIA CADASTRO');
        $pasta->setResponsavel($this->primario);
        $pasta->addCliente($this->cliente);
        ClientePFFactory::createOne(['nomeCompleto' => 'Alheio', 'cpf' => self::CPF_LIVRE]);
        $sem = $this->criarColaborador($this->tenant, 'Sem Modulo', ['modules.clientes.view']);
        $semCliente = $this->criarColaborador($this->tenant, 'Sem Cliente', self::PERMISSOES);
        $this->em()->flush();

        $this->entrar($rita, $this->tenant);
        self::assertSame(['id' => $this->cliente->getId(), 'nome' => 'MARIA CADASTRO', 'pastas' => 0], $this->consultar(self::CPF)['existe']);
        self::assertNull($this->consultar(self::CPF_LIVRE)['existe']);

        $this->entrar($semCliente, $this->tenant);
        self::assertSame(['oculto' => true], $this->consultar(self::CPF)['existe']);

        $this->entrar($sem, $this->tenant);
        $this->postarDocumento(self::CPF);
        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('consulta: só por POST com o token (o documento fica fora da URL e do log); GET é 405 e sem token é 403')]
    public function testConsultaSoPorPostComToken(): void
    {
        $this->entrar($this->primario, $this->tenant);

        $this->client->request('GET', '/expediente/nova-pasta/documento?d=' . urlencode(self::CPF));
        self::assertResponseStatusCodeSame(405);
        $this->postarDocumento(self::CPF, 'errado');
        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('pasta_new: documento livre cria o cliente PF e liga; nome em maiúsculas e clienteNovo no JSON')]
    public function testCriaPessoaFisica(): void
    {
        $this->entrar($this->primario, $this->tenant);

        $this->criar(['nome_cliente' => 'joão novo', 'nome_acao' => 'Ação', 'cliente_documento' => '11144477735']);

        self::assertResponseIsSuccessful();
        $json = $this->resposta();
        self::assertSame(['ok', 'JOÃO NOVO', 'CPF 111.444.777-35', false], [$json['status'], $json['cliente'], $json['clienteNovo'], $json['vinculado']]);
        $pasta = $this->em()->getRepository(Pasta::class)->findOneBy(['nup' => $json['nup'], 'tenant' => $this->tenant]);
        $novo = $pasta->getClientePrincipal();
        self::assertInstanceOf(ClientePF::class, $novo);
        self::assertSame('JOÃO NOVO', $novo->getNomeCompleto());
        self::assertSame('11144477735', preg_replace('/\D/', '', (string) $novo->getCpf()));
        self::assertSame($this->tenant->getId(), $novo->getTenant()?->getId());
    }

    #[TestDox('pasta_new: CNPJ livre cria a empresa com a razão social e liga')]
    public function testCriaPessoaJuridica(): void
    {
        $this->entrar($this->primario, $this->tenant);

        $this->criar(['nome_cliente' => 'Empresa Nova', 'cliente_documento' => self::CNPJ_LIVRE]);

        self::assertResponseIsSuccessful();
        $json = $this->resposta();
        self::assertSame('CNPJ 11.222.333/0001-81', $json['clienteNovo']);
        $pasta = $this->em()->getRepository(Pasta::class)->findOneBy(['nup' => $json['nup'], 'tenant' => $this->tenant]);
        $novo = $pasta->getClientePrincipal();
        self::assertInstanceOf(ClientePJ::class, $novo);
        self::assertSame('EMPRESA NOVA', $novo->getRazaoSocial());
    }

    #[TestDox('pasta_new: documento inválido dá 422 e não cria pasta nem cliente')]
    public function testInvalido(): void
    {
        $this->entrar($this->primario, $this->tenant);

        $this->criar(['nome_cliente' => 'x', 'cliente_documento' => '11144477736']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Informe um CPF ou CNPJ válido.', $this->resposta()['erro']);
        self::assertSame(0, $this->em()->getRepository(Pasta::class)->count(['tenant' => $this->tenant]));
    }

    #[TestDox('pasta_new: documento que existe sem "mesma pessoa" dá 422; com ela liga o cadastro e marca vinculado')]
    public function testExisteComESemMesmaPessoa(): void
    {
        $this->entrar($this->primario, $this->tenant);

        $this->criar(['nome_cliente' => 'outro nome', 'cliente_documento' => self::CPF]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Marque a confirmação de que é a mesma pessoa.', $this->resposta()['erro']);

        $this->criar(['nome_cliente' => 'outro nome', 'cliente_documento' => self::CPF, 'cliente_mesma' => '1']);
        self::assertResponseIsSuccessful();
        $json = $this->resposta();
        self::assertSame(['MARIA CADASTRO', null, true], [$json['cliente'], $json['clienteNovo'], $json['vinculado']]);
        $pasta = $this->em()->getRepository(Pasta::class)->findOneBy(['nup' => $json['nup'], 'tenant' => $this->tenant]);
        self::assertSame($this->cliente->getId(), $pasta->getClientePrincipal()?->getId());
        self::assertSame(1, $this->em()->getRepository(ClientePF::class)->count(['tenant' => $this->tenant]));
    }

    #[TestDox('pasta_new: sem a permissão de ver cliente o documento dá 422 mesmo com "mesma pessoa"; o restrito fora do escopo liga ao cliente')]
    public function testOculto(): void
    {
        $rita = $this->criarColaborador($this->tenant, 'Rita Restrita', [...self::PERMISSOES, 'modules.clientes.view', 'resources.cliente.view']);
        $this->em()->getRepository(\App\Entity\Auth\UserTenant::class)->findOneBy(['user' => $rita, 'tenant' => $this->tenant])
            ?->getTenantRole()?->restringirAsPastasSobResponsabilidade('Prospectador');
        $pasta = $this->criarPasta($this->tenant, 'MARIA CADASTRO');
        $pasta->setResponsavel($this->primario);
        $pasta->addCliente($this->cliente);
        $this->em()->flush();
        $semCliente = $this->criarColaborador($this->tenant, 'Sem Cliente', self::PERMISSOES);
        $this->em()->flush();

        $this->entrar($semCliente, $this->tenant);
        $this->criar(['nome_cliente' => 'x', 'cliente_documento' => self::CPF, 'cliente_mesma' => '1']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Este documento já está cadastrado num cliente que você não vê.', $this->resposta()['erro']);

        // Regra do dono (11/12/2026): o restrito liga a pasta nova ao cliente cujas pastas estão fora do escopo dele.
        $this->entrar($rita, $this->tenant);
        $this->criar(['nome_cliente' => 'x', 'cliente_documento' => self::CPF, 'cliente_mesma' => '1']);
        self::assertResponseIsSuccessful();
        $nova = $this->em()->getRepository(\App\Pasta\Entity\Pasta::class)->findOneBy(['nup' => $this->resposta()['nup'], 'tenant' => $this->tenant]);
        self::assertSame($this->cliente->getId(), $nova?->getClientePrincipal()?->getId());
    }

    #[TestDox('pasta_new: sem documento segue como hoje; com cliente_id vale o PR 3 e o documento é ignorado')]
    public function testPrecedenciaEComoHoje(): void
    {
        $this->entrar($this->primario, $this->tenant);

        $this->criar(['nome_cliente' => 'Fulano Digitado']);
        self::assertResponseIsSuccessful();
        $json = $this->resposta();
        self::assertSame([null, false], [$json['clienteNovo'], $json['vinculado']]);

        $this->criar(['nome_cliente' => 'x', 'cliente_id' => $this->cliente->getId(), 'cliente_digitos' => '725', 'cliente_documento' => self::CPF_LIVRE]);
        self::assertResponseIsSuccessful();
        self::assertSame('MARIA CADASTRO', $this->resposta()['cliente']);
        self::assertSame(1, $this->em()->getRepository(ClientePF::class)->count(['tenant' => $this->tenant]));
    }

    /** @param array<string, mixed> $dados */
    private function criar(array $dados): void
    {
        $this->client->xmlHttpRequest('POST', '/pasta/nova', $dados, [], ['HTTP_X_CSRF_TOKEN' => 'TOKEN_ajax']);
    }

    /** @return array<string, mixed> */
    private function consultar(string $documento): array
    {
        $this->postarDocumento($documento);
        self::assertResponseIsSuccessful();

        return $this->resposta();
    }

    private function postarDocumento(string $documento, string $token = 'TOKEN_ajax'): void
    {
        $this->client->xmlHttpRequest('POST', '/expediente/nova-pasta/documento', ['d' => $documento], [], ['HTTP_X_CSRF_TOKEN' => $token]);
    }

    /** @return array<string, mixed> */
    private function resposta(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }
}
