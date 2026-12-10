<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Functional;

use App\Cliente\Entity\ClientePF;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Expediente\Controller\ImportarLoteController;
use App\Pasta\Entity\Pasta;
use App\Tests\Factory\Cliente\ClientePFFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Pasta\Functional\CriaCenarioDoCadeadoFuncionalTrait;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * "Importar em lote" com CPF/CNPJ lido do nome da pasta (M1, PR 5): o servidor revalida o documento e decide se liga o
 * cadastro que a pessoa vê, cria o que não existe, ignora o inválido ou avisa quando o cliente não é visível.
 */
#[CoversClass(ImportarLoteController::class)]
final class ImportarLoteComDocumentoTest extends JusPrimeWebTestCase
{
    use CriaCenarioDoCadeadoFuncionalTrait;

    private const URL = '/expediente/importar-lote/pasta';
    private const TOKEN = 'TOKEN_expediente_importar_lote';
    private const CPF = '529.982.247-25';
    private const CPF_LIVRE = '111.444.777-35';
    private const AVISO = 'Criada sem cliente: o documento é de um cliente que você não vê.';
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
        $this->entrar($this->primario, $this->tenant);
    }

    #[TestDox('documento de cliente visível: liga o cadastro sem confirmação e usa o nome do cadastro')]
    public function testLigaAoClienteVisivel(): void
    {
        $json = $this->importar(['nome_cliente' => 'nome da pasta', 'documento' => '529.982.247-25']);

        self::assertResponseIsSuccessful();
        self::assertSame(['ok', 'MARIA CADASTRO', true, false, null], [$json['status'], $json['cliente'], $json['ligada'], $json['clienteNovo'], $json['aviso']]);
        $pasta = $this->pasta($json);
        self::assertSame($this->cliente->getId(), $pasta->getClientePrincipal()?->getId());
        self::assertStringNotContainsString('52998224725', (string) json_encode($json));
    }

    #[TestDox('documento válido que não existe: cria o cadastro com nome e documento')]
    public function testCriaOCadastroNovo(): void
    {
        $json = $this->importar(['nome_cliente' => 'joao novo', 'documento' => self::CPF_LIVRE, 'complemento' => 'trabalhista']);

        self::assertResponseIsSuccessful();
        self::assertSame([false, true, null], [$json['ligada'], $json['clienteNovo'], $json['aviso']]);
        $pasta = $this->pasta($json);
        self::assertSame('JOAO NOVO', mb_strtoupper((string) $pasta->getClientePrincipal()?->getNomeExibicao()));
        self::assertSame('TRABALHISTA', $pasta->getNomeAcao());
        self::assertSame('JOAO NOVO', $pasta->getNomeCliente());
    }

    #[TestDox('documento inválido: ignorado, igual a sem documento')]
    public function testDocumentoInvalidoFicaNoNome(): void
    {
        $json = $this->importar(['nome_cliente' => 'Fulano', 'documento' => '111.111.111-11']);

        self::assertResponseIsSuccessful();
        self::assertSame([false, false, null], [$json['ligada'], $json['clienteNovo'], $json['aviso']]);
        self::assertNull($this->pasta($json)->getClientePrincipal());
        self::assertSame(1, $this->em()->getRepository(ClientePF::class)->count(['tenant' => $this->tenant]));
    }

    #[TestDox('sem documento: como hoje, e liga pelo nome quando as pastas apontam para um cadastro só')]
    public function testSemDocumentoComoHoje(): void
    {
        $antiga = $this->criarPasta($this->tenant, 'MARIA CADASTRO');
        $antiga->addCliente($this->cliente);
        $this->em()->flush();

        $json = $this->importar(['nome_cliente' => 'Maria Cadastro']);

        self::assertResponseIsSuccessful();
        self::assertSame([false, false, null], [$json['ligada'], $json['clienteNovo'], $json['aviso']]);
        self::assertSame($this->cliente->getId(), $this->pasta($json)->getClientePrincipal()?->getId());

        $json = $this->importar(['nome_cliente' => 'Sem Cadastro']);
        self::assertNull($this->pasta($json)->getClientePrincipal());
    }

    #[TestDox('quem não vê clientes (sem a permissão de ver cliente): pasta sem cliente (nem por nome) e aviso; o corpo não traz dado do cliente')]
    public function testSemPermissaoDeVerClientes(): void
    {
        $rita = $this->criarColaborador($this->tenant, 'Rita Sem Clientes', self::PERMISSOES);
        $pasta = $this->criarPasta($this->tenant, 'MARIA CADASTRO');
        $pasta->setResponsavel($this->primario);
        $pasta->addCliente($this->cliente);
        $this->em()->flush();
        $this->entrar($rita, $this->tenant);

        $json = $this->importar(['nome_cliente' => 'Maria Cadastro', 'documento' => self::CPF]);

        self::assertResponseIsSuccessful();
        self::assertSame([false, false, self::AVISO], [$json['ligada'], $json['clienteNovo'], $json['aviso']]);
        self::assertSame('MARIA CADASTRO', $json['cliente']);
        self::assertNull($this->pasta($json)->getClientePrincipal());
        self::assertStringNotContainsString((string) $this->cliente->getId() . '"', (string) json_encode(array_diff_key($json, ['id' => 1])));
    }

    #[TestDox('documento de outro escritório não liga nem avisa: cria o cadastro neste escritório')]
    public function testOutroEscritorio(): void
    {
        ClientePFFactory::createOne(['nomeCompleto' => 'Cliente Alheio', 'cpf' => self::CPF_LIVRE]);
        $this->em()->flush();

        $json = $this->importar(['nome_cliente' => 'Alguem', 'documento' => self::CPF_LIVRE]);

        self::assertResponseIsSuccessful();
        self::assertSame([false, true, null], [$json['ligada'], $json['clienteNovo'], $json['aviso']]);
        $cliente = $this->pasta($json)->getClientePrincipal();
        self::assertSame($this->tenant->getId(), $cliente?->getTenant()?->getId());
    }

    #[TestDox('corrida no índice único: 409 com o texto do desenho e nenhuma pasta criada')]
    public function testCorridaDoDocumento(): void
    {
        $this->em()->getEventManager()->addEventListener(Events::onFlush, new class () {
            public function onFlush(OnFlushEventArgs $args): void
            {
                $driver = new class ('duplicate key value violates unique constraint "uniq_cliente_tenant_documento"') extends \Exception implements DriverException {
                    public function getSQLState(): ?string
                    {
                        return '23505';
                    }
                };
                throw new UniqueConstraintViolationException($driver, null);
            }
        });

        $json = $this->importar(['nome_cliente' => 'Joana', 'documento' => self::CPF_LIVRE]);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('Este documento acabou de ser cadastrado por outra pessoa. Busque o cliente pelo nome.', $json['erro']);
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM pasta WHERE nome_cliente = ?', ['JOANA']));
    }

    /**
     * @param array<string, string> $dados
     *
     * @return array<string, mixed>
     */
    private function importar(array $dados): array
    {
        $this->client->xmlHttpRequest('POST', self::URL, $dados + ['_token' => self::TOKEN]);

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $json */
    private function pasta(array $json): Pasta
    {
        $this->em()->clear();

        return $this->em()->getRepository(Pasta::class)->findOneBy(['id' => $json['id']]) ?? throw new \LogicException('Pasta não criada.');
    }
}
