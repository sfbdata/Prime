<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Functional;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Expediente\Controller\ImportarLoteController;
use App\Pasta\Entity\Pasta;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Pasta\Functional\CriaCenarioDoCadeadoFuncionalTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * "Importar em lote" grava o código de origem e o processo (CNJ) lidos do nome da pasta (M1, PR 5b). O servidor revalida
 * o processo: inválido não grava e a pasta nasce igual (só o nome, como antes).
 */
#[CoversClass(ImportarLoteController::class)]
final class ImportarLoteComOrigemEProcessoTest extends JusPrimeWebTestCase
{
    use CriaCenarioDoCadeadoFuncionalTrait;

    private const URL = '/expediente/importar-lote/pasta';
    private const TOKEN = 'TOKEN_expediente_importar_lote';
    private const CNJ = '0001234-08.2023.8.26.0100';

    private Tenant $tenant;
    private User $primario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararCliente();
        [$this->primario, $this->tenant] = $this->criarEscritorio();
        $this->entrar($this->primario, $this->tenant);
    }

    #[TestDox('código de origem e processo CNJ válido: gravados na pasta do escritório de quem importou')]
    public function testGravaOrigemEProcesso(): void
    {
        $pasta = $this->importar(['nome_cliente' => 'Maria', 'codigo_origem' => '123', 'processo' => '00012340820238260100']);

        self::assertSame('123', $pasta->getCodigoOrigem());
        self::assertSame(self::CNJ, $pasta->getProcessoOrigem());
        self::assertSame($this->tenant->getId(), $pasta->getTenant()?->getId());
    }

    #[TestDox('processo inválido não grava; o código de origem grava e a pasta nasce normalmente')]
    public function testProcessoInvalidoNaoGrava(): void
    {
        $pasta = $this->importar(['nome_cliente' => 'Joao', 'codigo_origem' => '9', 'processo' => '0001234-99.2023.8.26.0100']);

        self::assertNull($pasta->getProcessoOrigem());
        self::assertSame('9', $pasta->getCodigoOrigem());
        self::assertSame('JOAO', $pasta->getNomeCliente());
    }

    #[TestDox('sem os campos novos (como hoje): as duas colunas ficam nulas')]
    public function testSemOrigemComoHoje(): void
    {
        $pasta = $this->importar(['nome_cliente' => 'Ana']);

        self::assertNull($pasta->getCodigoOrigem());
        self::assertNull($pasta->getProcessoOrigem());
    }

    #[TestDox('código de origem maior que a coluna: cortado em 30 caracteres, sem erro')]
    public function testCodigoDeOrigemLongoECortado(): void
    {
        $pasta = $this->importar(['nome_cliente' => 'Bia', 'codigo_origem' => str_repeat('7', 45)]);

        self::assertSame(str_repeat('7', 30), $pasta->getCodigoOrigem());
    }

    /** @param array<string, string> $dados */
    private function importar(array $dados): Pasta
    {
        $this->client->xmlHttpRequest('POST', self::URL, $dados + ['_token' => self::TOKEN]);
        self::assertResponseIsSuccessful();
        $json = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $this->em()->clear();

        return $this->em()->getRepository(Pasta::class)->findOneBy(['id' => $json['id']]) ?? throw new \LogicException('Pasta não criada.');
    }
}
