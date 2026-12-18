<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Whatsapp\Enum\SituacaoDaMensagem;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SituacaoDaMensagem::class)]
final class SituacaoDaMensagemTest extends TestCase
{
    public function testSoAndaParaAFrente(): void
    {
        self::assertTrue(SituacaoDaMensagem::Enviada->podeIrPara(SituacaoDaMensagem::Entregue));
        self::assertTrue(SituacaoDaMensagem::Enviada->podeIrPara(SituacaoDaMensagem::Lida));
        self::assertFalse(SituacaoDaMensagem::Lida->podeIrPara(SituacaoDaMensagem::Entregue), 'carimbo atrasado não desfaz o lida');
        self::assertFalse(SituacaoDaMensagem::Entregue->podeIrPara(SituacaoDaMensagem::Entregue));
    }

    public function testFalhaSoAntesDeEntregarENadaSaiDela(): void
    {
        self::assertTrue(SituacaoDaMensagem::Pendente->podeIrPara(SituacaoDaMensagem::Falha));
        self::assertTrue(SituacaoDaMensagem::Enviada->podeIrPara(SituacaoDaMensagem::Falha));
        self::assertFalse(SituacaoDaMensagem::Entregue->podeIrPara(SituacaoDaMensagem::Falha));
        self::assertFalse(SituacaoDaMensagem::Falha->podeIrPara(SituacaoDaMensagem::Lida));
    }

    public function testNomesDaMeta(): void
    {
        self::assertSame(SituacaoDaMensagem::Enviada, SituacaoDaMensagem::daMeta('sent'));
        self::assertSame(SituacaoDaMensagem::Entregue, SituacaoDaMensagem::daMeta('delivered'));
        self::assertSame(SituacaoDaMensagem::Lida, SituacaoDaMensagem::daMeta('read'));
        self::assertSame(SituacaoDaMensagem::Falha, SituacaoDaMensagem::daMeta('failed'));
        self::assertNull(SituacaoDaMensagem::daMeta('deleted'));
    }
}
