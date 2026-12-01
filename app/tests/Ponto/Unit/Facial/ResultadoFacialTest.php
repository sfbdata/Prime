<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit\Facial;

use App\Ponto\Facial\ResultadoFacial;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** O resultado do motor facial (M19.1): aprovado só com 128 números, recusado só com motivo do protocolo. */
#[CoversClass(ResultadoFacial::class)]
#[Group('ponto')]
final class ResultadoFacialTest extends TestCase
{
    #[TestDox('aprovado guarda os 128 números, sem motivo')]
    public function testAprovado(): void
    {
        $vetor = array_fill(0, ResultadoFacial::TAMANHO_DO_VETOR, 0.5);

        $resultado = ResultadoFacial::aprovado($vetor);

        self::assertTrue($resultado->ok);
        self::assertNull($resultado->motivo);
        self::assertSame($vetor, $resultado->vetor);
        self::assertFalse($resultado->estaIndisponivel());
    }

    #[TestDox('aprovado com vetor de outro tamanho é erro de programação')]
    public function testAprovadoComVetorErrado(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ResultadoFacial::aprovado([0.1, 0.2]);
    }

    #[TestDox('recusado só com um motivo do protocolo do serviço')]
    public function testRecusado(): void
    {
        $resultado = ResultadoFacial::recusado(ResultadoFacial::MOTIVO_ROSTOS_DIFERENTES);

        self::assertFalse($resultado->ok);
        self::assertSame('rostos_diferentes', $resultado->motivo);
        self::assertSame([], $resultado->vetor);

        $this->expectException(\InvalidArgumentException::class);
        ResultadoFacial::recusado(ResultadoFacial::MOTIVO_INDISPONIVEL);
    }

    #[TestDox('indisponível não é aprovado e não traz vetor')]
    public function testIndisponivel(): void
    {
        $resultado = ResultadoFacial::indisponivel();

        self::assertFalse($resultado->ok);
        self::assertTrue($resultado->estaIndisponivel());
        self::assertSame([], $resultado->vetor);
    }
}
