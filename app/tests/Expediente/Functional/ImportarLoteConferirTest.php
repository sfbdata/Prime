<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Functional;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Expediente\Controller\ImportarLoteController;
use App\Expediente\Service\ConferenciaDoLote;
use App\Pasta\Entity\Pasta;
use App\Pasta\Repository\PastaRepository;
use App\Tests\Factory\Cliente\ClientePFFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Pasta\Functional\CriaCenarioDoCadeadoFuncionalTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Avisos de cada linha do "Importar em lote" antes de importar (docs/specs/importar-lote-avisos-cliente-e-origem.md):
 * cliente que já tem pastas (CPF/CNPJ de cadastro visível, senão nome sem acento) e pasta de origem já importada (código
 * de origem). Só conta pasta do escritório que a pessoa vê pelo cadeado.
 */
#[CoversClass(ImportarLoteController::class)]
#[CoversClass(ConferenciaDoLote::class)]
#[CoversClass(PastaRepository::class)]
#[Group('expediente')]
final class ImportarLoteConferirTest extends JusPrimeWebTestCase
{
    use CriaCenarioDoCadeadoFuncionalTrait;

    private const URL = '/expediente/importar-lote/conferir';
    private const TOKEN = 'TOKEN_' . ImportarLoteController::CSRF;
    private const CPF = '529.982.247-25';
    private const PERMISSOES = ['modules.expediente.view', 'modules.pastas.view', 'resources.pasta.view', 'resources.pasta.edit'];

    private Tenant $tenant;
    private User $primario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararCliente();
        [$this->primario, $this->tenant] = $this->criarEscritorio();
        $this->em()->flush();
    }

    #[TestDox('sem o módulo Pastas: 403; token inválido: 403; acima de 500 linhas: 422')]
    public function testPortas(): void
    {
        $semPastas = $this->criarColaborador($this->tenant, 'Sem Pastas', ['modules.expediente.view']);
        $this->entrar($semPastas, $this->tenant);
        $this->postar([['nome' => 'MARIA']]);
        self::assertResponseStatusCodeSame(403);

        $this->entrar($this->primario, $this->tenant);
        $this->postar([['nome' => 'MARIA']], 'falso');
        self::assertResponseStatusCodeSame(403);

        $this->postar(array_fill(0, ConferenciaDoLote::LIMITE_DE_LINHAS + 1, ['nome' => 'MARIA']));
        self::assertResponseStatusCodeSame(422);
    }

    #[TestDox('nome sem acento, sem caixa e sem espaço nas pontas: conta as pastas e traz até 3 números; sem pasta, nulo')]
    public function testClientePeloNome(): void
    {
        $nups = [];
        foreach (['JOSÉ DA SILVA', 'Jose da Silva', 'JOSE DA SILVA', 'JOSÉ DA SILVA '] as $nome) {
            $nups[] = $this->pasta($nome)->getNup();
        }
        $this->pasta('MARIA');
        $this->entrar($this->primario, $this->tenant);

        $linhas = $this->conferir([['nome' => ' jose da silva '], ['nome' => 'NINGUÉM AQUI'], ['nome' => '']]);

        self::assertSame(4, $linhas[0]['cliente']['pastas']);
        self::assertCount(3, $linhas[0]['cliente']['nups']);
        self::assertSame([], array_diff($linhas[0]['cliente']['nups'], $nups));
        self::assertNull($linhas[1]['cliente']);
        self::assertNull($linhas[2]['cliente']);
        self::assertNull($linhas[0]['origem']);
    }

    #[TestDox('CPF de cadastro visível conta as pastas do cadastro, mesmo com outro nome na linha')]
    public function testClientePeloDocumento(): void
    {
        $cliente = ClientePFFactory::createOne(['tenant' => $this->tenant, 'nomeCompleto' => 'Maria Cadastro', 'cpf' => self::CPF])->_real();
        $ligada = $this->pasta('MARIA CADASTRO');
        $ligada->addCliente($cliente);
        $this->pasta('OUTRO NOME');
        $this->em()->flush();
        $this->entrar($this->primario, $this->tenant);

        $linhas = $this->conferir([['nome' => 'OUTRO NOME', 'documento' => self::CPF], ['nome' => 'OUTRO NOME', 'documento' => '111.444.777-35']]);

        self::assertSame(['pastas' => 1, 'nups' => [$ligada->getNup()]], $linhas[0]['cliente']);
        self::assertSame(1, $linhas[1]['cliente']['pastas'], 'documento sem cadastro: cai no nome');
    }

    #[TestDox('cadeado no caminho do documento: a pasta trancada do cadastro não conta; sem pasta visível, cai no nome')]
    public function testCadeadoNoDocumento(): void
    {
        $ana = $this->criarColaborador($this->tenant, 'Ana Equipe', self::PERMISSOES);
        $cliente = ClientePFFactory::createOne(['tenant' => $this->tenant, 'nomeCompleto' => 'Maria Cadastro', 'cpf' => self::CPF])->_real();
        $trancada = $this->pasta('MARIA CADASTRO');
        $trancada->addCliente($cliente);
        $this->em()->flush();
        $this->trancar($trancada, $this->primario);

        $this->entrar($ana, $this->tenant);
        self::assertNull($this->conferir([['nome' => 'MARIA CADASTRO', 'documento' => self::CPF]])[0]['cliente']);

        $this->entrar($this->primario, $this->tenant);
        self::assertSame(['pastas' => 1, 'nups' => [$trancada->getNup()]], $this->conferir([['nome' => 'X', 'documento' => self::CPF]])[0]['cliente']);
    }

    #[TestDox('nome com letra que o UNACCENT troca sem ser acento (ø, ß) casa dos dois lados; campo que não é texto vira vazio')]
    public function testLetrasEspeciaisETiposErrados(): void
    {
        $this->pasta('SØREN STRAßE');
        $this->entrar($this->primario, $this->tenant);

        $linhas = $this->conferir([['nome' => 'soren strasse'], ['nome' => ['x'], 'documento' => 12, 'codigo_origem' => null]]);

        self::assertSame(1, $linhas[0]['cliente']['pastas']);
        self::assertNull($linhas[1]['cliente']);
        self::assertNull($linhas[1]['origem']);
    }

    #[TestDox('código de origem já importado (sem caixa): devolve o número da pasta; outro código, nulo')]
    public function testOrigemJaImportada(): void
    {
        $antiga = $this->pasta('ANA', 'abc-123');
        $this->entrar($this->primario, $this->tenant);

        $linhas = $this->conferir([['nome' => 'ANA', 'codigo_origem' => 'ABC-123'], ['nome' => 'ANA', 'codigo_origem' => 'XYZ'], ['nome' => 'ANA']]);

        self::assertSame($antiga->getNup(), $linhas[0]['origem']);
        self::assertNull($linhas[1]['origem']);
        self::assertNull($linhas[2]['origem']);
    }

    #[TestDox('cadeado: pasta trancada não conta no cliente nem aparece como origem; o primário vê as duas')]
    public function testCadeadoEscondeContagemEOrigem(): void
    {
        $ana = $this->criarColaborador($this->tenant, 'Ana Equipe', self::PERMISSOES);
        $trancada = $this->pasta('JOSÉ DA SILVA', 'ORIG-1');
        $livre = $this->pasta('JOSÉ DA SILVA');
        $this->trancar($trancada, $this->primario);
        $linha = [['nome' => 'JOSE DA SILVA', 'codigo_origem' => 'ORIG-1']];

        $this->entrar($ana, $this->tenant);
        $daAna = $this->conferir($linha);
        self::assertSame(['pastas' => 1, 'nups' => [$livre->getNup()]], $daAna[0]['cliente']);
        self::assertNull($daAna[0]['origem']);

        $this->entrar($this->primario, $this->tenant);
        $doPrimario = $this->conferir($linha);
        self::assertSame(2, $doPrimario[0]['cliente']['pastas']);
        self::assertSame($trancada->getNup(), $doPrimario[0]['origem']);
    }

    #[TestDox('outro escritório: a pasta de mesmo nome e mesmo código não entra; a excluída também não')]
    public function testOutroEscritorioEExcluida(): void
    {
        [, $outro] = $this->criarEscritorio();
        $this->pastaDe($outro, 'CARLOS', 'C-9');
        $excluida = $this->pasta('CARLOS', 'C-9');
        $excluida->marcarExcluida($this->primario, new \DateTimeImmutable());
        $this->em()->flush();
        $this->entrar($this->primario, $this->tenant);

        $linhas = $this->conferir([['nome' => 'CARLOS', 'codigo_origem' => 'C-9']]);

        self::assertNull($linhas[0]['cliente']);
        self::assertNull($linhas[0]['origem']);
    }

    #[TestDox('busca da lista: o código de origem também acha a pasta')]
    public function testBuscaPeloCodigoDeOrigem(): void
    {
        $this->pasta('BEATRIZ', 'Cod-Unico-77');
        $repo = static::getContainer()->get(PastaRepository::class);

        self::assertSame(1, $repo->countByFilters(['busca' => 'cod-unico'], $this->tenant));
        self::assertSame(0, $repo->countByFilters(['busca' => 'cod-outro'], $this->tenant));
    }

    private function pasta(string $cliente, ?string $codigo = null): Pasta
    {
        return $this->pastaDe($this->tenant, $cliente, $codigo);
    }

    private function pastaDe(Tenant $tenant, string $cliente, ?string $codigo = null): Pasta
    {
        $pasta = $this->criarPasta($tenant, $cliente);
        $pasta->setCodigoOrigem($codigo);
        $this->em()->flush();

        return $pasta;
    }

    /** @param list<array<string, mixed>> $linhas */
    private function postar(array $linhas, string $token = self::TOKEN): void
    {
        $this->client->request('POST', self::URL, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['_token' => $token, 'linhas' => $linhas], \JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<array<string, mixed>> $linhas
     *
     * @return list<array{cliente: ?array{pastas: int, nups: list<string>}, origem: ?string}>
     */
    private function conferir(array $linhas): array
    {
        $this->postar($linhas);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['linhas'];
    }
}
