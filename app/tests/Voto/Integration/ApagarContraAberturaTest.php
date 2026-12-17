<?php

declare(strict_types=1);

namespace App\Tests\Voto\Integration;

use App\Entity\Tenant\Tenant;
use App\Tests\Voto\Support\ComOutraMesa;
use App\Voto\UseCase\ApagarAssembleiaUseCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Uma mesa apaga a assembleia no mesmo instante em que a outra abre a votação. Quem apaga leu a pauta ainda aguardando,
 * espera a trava dela e tem de decidir com a votação já aberta, senão os votos sairiam junto com a assembleia.
 */
#[CoversNothing]
#[Group('voto')]
final class ApagarContraAberturaTest extends KernelTestCase
{
    use ComOutraMesa;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    #[DataProvider('aberturas')]
    #[TestDox('Apagar durante a abertura ($_dataName): recusa e a votação aberta continua')]
    public function testApagarDuranteAAbertura(bool $primeira): void
    {
        $cenario = $this->cenarioConfirmadoPorFora();

        self::assertSame(['estado' => 'aberta', 'retirada' => false], $this->duranteAOutraMesa(
            $cenario,
            ['acao' => 'abrir', 'primeira' => $primeira],
            fn (Tenant $tenant) => $this->recusa(
                'Só votação sem pauta aberta ou programada pode ser apagada.',
                static fn () => static::getContainer()->get(ApagarAssembleiaUseCase::class)->executar($tenant, $cenario['assembleiaId'], 'APAGAR'),
            ),
        ));
    }

    /** @return iterable<string, array{bool}> */
    public static function aberturas(): iterable
    {
        yield 'primeira da assembleia' => [true];
        yield 'com a lista já fechada' => [false];
    }
}
