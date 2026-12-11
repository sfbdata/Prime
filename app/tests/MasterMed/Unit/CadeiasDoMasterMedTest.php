<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use App\MasterMed\Message\ProcessarOrdensDoMed;
use App\MasterMed\Scheduler\CadeiasDoMasterMed;
use App\Tests\Shared\CadeiaRecorrenteConferida;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(CadeiasDoMasterMed::class)]
final class CadeiasDoMasterMedTest extends TestCase
{
    #[TestDox('Reenvio e expiração das ordens ao Med a cada 60 s, redespachados para a fila async')]
    public function testIntervaloETransport(): void
    {
        self::assertSame([
            [ProcessarOrdensDoMed::class, 60, 'async'],
        ], CadeiaRecorrenteConferida::voltas(new CadeiasDoMasterMed()));
    }
}
