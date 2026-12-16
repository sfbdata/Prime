<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Functional;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Expediente\Controller\ImportarLoteController;
use App\Expediente\Service\PastaDaTentativaAnterior;
use App\Pasta\Entity\Pasta;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Pasta\Functional\CriaCenarioDoCadeadoFuncionalTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * "Importar em lote" depois de um pedido sem resposta (M2.1 do Farlei, 16/12/2026): a pasta que a primeira tentativa criou
 * é recuperada, nunca criada em dobro; o que não é dela continua virando pasta nova.
 */
#[CoversClass(ImportarLoteController::class)]
#[CoversClass(PastaDaTentativaAnterior::class)]
final class ImportarLoteTentarDeNovoTest extends JusPrimeWebTestCase
{
    use CriaCenarioDoCadeadoFuncionalTrait;

    private const LINHA = ['nome_cliente' => 'Maria', 'complemento' => 'divórcio', 'codigo_origem' => '123', 'processo' => '0001234-08.2023.8.26.0100'];
    private const DE_NOVO = ['tentou_ha' => '5', 'nome_tentado' => 'Maria', 'confirmadas' => ''];

    private Tenant $tenant;
    private User $primario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararCliente();
        [$this->primario, $this->tenant] = $this->criarEscritorio();
        $this->entrar($this->primario, $this->tenant);
    }

    #[TestDox('a nova tentativa devolve a pasta que já tinha nascido, com o upload, e nenhuma pasta a mais')]
    public function testRecuperaAPastaDaTentativaAnterior(): void
    {
        $primeira = $this->importar(self::LINHA);
        self::assertFalse($primeira['recuperada']);

        $segunda = $this->importar(self::LINHA + self::DE_NOVO);

        self::assertTrue($segunda['recuperada']);
        self::assertSame([$primeira['id'], $primeira['nup']], [$segunda['id'], $segunda['nup']]);
        self::assertNotEmpty($segunda['uploadUrl']);
        self::assertSame(1, $this->totalDePastas());
    }

    #[TestDox('a tentativa anterior não criou nada: a nova cria')]
    public function testCriaQuandoNadaNasceu(): void
    {
        $criada = $this->importar(self::LINHA + self::DE_NOVO);

        self::assertFalse($criada['recuperada']);
        self::assertSame(1, $this->totalDePastas());
    }

    #[TestDox('o documento da linha: o cadastro nasceu com a pasta, e a nova tentativa acha os dois sem contar como ligada')]
    public function testComDocumento(): void
    {
        $linha = ['nome_cliente' => 'Joana', 'documento' => '52998224725'];
        $primeira = $this->importar($linha);
        $segunda = $this->importar($linha + ['nome_tentado' => 'Joana'] + self::DE_NOVO);

        self::assertSame($primeira['id'], $segunda['id']);
        self::assertFalse($segunda['ligada']);
    }

    #[TestDox('nome corrigido na linha entre as tentativas: vale a pasta que já existe, com o nome da primeira')]
    public function testNomeCorrigidoDepois(): void
    {
        $primeira = $this->importar(self::LINHA);
        $segunda = $this->importar(['nome_cliente' => 'Maria Souza'] + self::LINHA + self::DE_NOVO);

        self::assertSame($primeira['id'], $segunda['id']);
        self::assertSame('MARIA', $segunda['cliente']);
    }

    #[TestDox('duas linhas iguais no mesmo lote continuam duas pastas: a já confirmada não é devolvida de novo')]
    public function testPastaJaConfirmadaNaoSeRepete(): void
    {
        $irma = $this->importar(self::LINHA);
        $criada = $this->importar(self::LINHA + ['confirmadas' => '7,' . $irma['id']] + self::DE_NOVO);

        self::assertFalse($criada['recuperada']);
        self::assertNotSame($irma['id'], $criada['id']);
        self::assertSame(2, $this->totalDePastas());
    }

    #[TestDox('valores absurdos da tela não derrubam o pedido nem alargam a procura')]
    public function testValoresAbsurdos(): void
    {
        $primeira = $this->importar(self::LINHA);
        $absurdo = ['confirmadas' => 'x,-1,,99999999999999999999,' . implode(',', range($primeira['id'], $primeira['id'] + 70000)), 'tentou_ha' => str_repeat('9', 40), 'nome_tentado' => str_repeat('A', 5000)];
        $segunda = $this->importar($absurdo + self::LINHA);
        self::assertFalse($segunda['recuperada'], 'a pasta está na lista das confirmadas, mesmo com o lixo em volta');

        $semLista = $this->importar(['confirmadas' => 'lixo'] + $absurdo + self::LINHA);
        self::assertTrue($semLista['recuperada']);
        self::assertSame($primeira['id'], $semLista['id']);
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function linhasDiferentes(): iterable
    {
        yield 'outro cliente' => [['nome_cliente' => 'Mariana', 'nome_tentado' => 'Mariana']];
        yield 'outra ação' => [['complemento' => 'inventário']];
        yield 'outro código de origem' => [['codigo_origem' => '124']];
        yield 'sem processo' => [['processo' => '']];
        yield 'primeira tentativa, sem dúvida nenhuma' => [['tentou_ha' => '']];
    }

    /** @param array<string, string> $diferenca */
    #[DataProvider('linhasDiferentes')]
    #[TestDox('linha diferente vira pasta nova: $_dataName')]
    public function testLinhaDiferenteCria(array $diferenca): void
    {
        $this->importar(self::LINHA);
        $criada = $this->importar($diferenca + self::LINHA + self::DE_NOVO);

        self::assertFalse($criada['recuperada']);
        self::assertSame(2, $this->totalDePastas());
    }

    /** @return iterable<string, array{string}> */
    public static function pastasQueNaoSaoDaTentativa(): iterable
    {
        yield 'anterior à tentativa' => ['criado_em'];
        yield 'de outra pessoa' => ['criado_por'];
        yield 'na lixeira' => ['lixeira'];
        yield 'de outro escritório' => ['escritorio'];
    }

    #[DataProvider('pastasQueNaoSaoDaTentativa')]
    #[TestDox('pasta $caso não é recuperada')]
    public function testPastaQueNaoEDaTentativa(string $caso): void
    {
        $id = $this->importar(self::LINHA)['id'];
        $pasta = $this->em()->find(Pasta::class, $id) ?? throw new \LogicException('Pasta não criada.');
        match ($caso) {
            'criado_em' => (new \ReflectionProperty($pasta, 'criadoEm'))->setValue($pasta, new \DateTimeImmutable('-10 minutes')),
            'criado_por' => $pasta->setCriadoPor($this->criarColaborador($this->em()->find(Tenant::class, $this->tenant->getId()) ?? $this->tenant)),
            'lixeira' => (new \ReflectionProperty($pasta, 'excluidaEm'))->setValue($pasta, new \DateTimeImmutable()),
            default => $pasta->setTenant($this->criarEscritorio()[1]),
        };
        $this->em()->flush();

        $criada = $this->importar(self::LINHA + self::DE_NOVO);

        self::assertFalse($criada['recuperada']);
        self::assertNotSame($id, $criada['id']);
    }

    /**
     * @param array<string, string> $dados
     *
     * @return array<string, mixed>
     */
    private function importar(array $dados): array
    {
        $this->client->xmlHttpRequest('POST', '/expediente/importar-lote/pasta', $dados + ['_token' => 'TOKEN_expediente_importar_lote']);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    private function totalDePastas(): int
    {
        return $this->em()->getRepository(Pasta::class)->count(['tenant' => $this->tenant]);
    }
}
