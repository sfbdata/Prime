<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Integration;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * O limitador de verdade, como o container o monta a partir de `config/packages/ponto_recusas.yaml` (spec
 * `ponto-recusas-de-gps.md` §10.3, F2): 30 gravações a cada 10 minutos, por chave (o id da pessoa).
 */
#[Group('ponto')]
#[CoversNothing]
final class LimiteDasBatidasRecusadasTest extends KernelTestCase
{
    #[TestDox('F2: a mesma chave aceita 30 fichas e recusa a 31ª; outra chave segue aceita')]
    public function testTrintaPorChave(): void
    {
        self::bootKernel();
        $limitador = static::getContainer()->get('limiter.ponto_batida_recusada');
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $limitador);

        $aceitas = 0;
        for ($i = 1; $i <= 30; ++$i) {
            $aceitas += $limitador->create('101')->consume()->isAccepted() ? 1 : 0;
        }

        self::assertSame(30, $aceitas);
        self::assertFalse($limitador->create('101')->consume()->isAccepted(), 'a 31ª da mesma pessoa não cabe');
        self::assertTrue($limitador->create('102')->consume()->isAccepted(), 'outra pessoa tem o próprio limite');
    }
}
