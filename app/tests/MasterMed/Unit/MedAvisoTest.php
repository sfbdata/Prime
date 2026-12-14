<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use App\MasterMed\Entity\MedAviso;
use App\MasterMed\Entity\MedOrdem;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/** P9b: o aviso só vira "publicado" pela confirmação da ordem que ele guarda. */
#[CoversClass(MedAviso::class)]
final class MedAvisoTest extends TestCase
{
    private function aviso(): MedAviso
    {
        return new MedAviso('Manutenção', 'Hoje à noite.', null, new \DateTimeImmutable('2026-12-14 10:00:00'), null, 'Master');
    }

    private function ordem(int $id): MedOrdem
    {
        $ordem = (new \ReflectionClass(MedOrdem::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(MedOrdem::class, 'id'))->setValue($ordem, $id);

        return $ordem;
    }

    #[TestDox('recém-criado não está publicado e não guarda ordem')]
    public function testNasceNaoPublicado(): void
    {
        $aviso = $this->aviso();

        self::assertFalse($aviso->foiPublicado());
        self::assertNull($aviso->getPublicadoEm());
        self::assertNull($aviso->getUltimaOrdem());
    }

    #[TestDox('confirmar a ordem do aviso o publica no instante da confirmação; repetir mantém o primeiro instante')]
    public function testConfirmarAOrdemDele(): void
    {
        $aviso = $this->aviso();
        $aviso->ligarAOrdem($this->ordem(7));

        self::assertTrue($aviso->confirmarPublicado($this->ordem(7), new \DateTimeImmutable('2026-12-14 10:05:00')));
        self::assertTrue($aviso->confirmarPublicado($this->ordem(7), new \DateTimeImmutable('2026-12-14 11:00:00')));

        self::assertSame('2026-12-14 10:05:00', $aviso->getPublicadoEm()?->format('Y-m-d H:i:s'));
    }

    #[TestDox('a confirmação de outra ordem não publica o aviso, nem a de um aviso sem ordem')]
    public function testOutraOrdemNaoMuda(): void
    {
        $aviso = $this->aviso();
        self::assertFalse($aviso->confirmarPublicado($this->ordem(7), new \DateTimeImmutable('2026-12-14 10:05:00')));

        $aviso->ligarAOrdem($this->ordem(7));
        self::assertFalse($aviso->confirmarPublicado($this->ordem(8), new \DateTimeImmutable('2026-12-14 10:05:00')));
        self::assertFalse($aviso->foiPublicado());
    }
}
