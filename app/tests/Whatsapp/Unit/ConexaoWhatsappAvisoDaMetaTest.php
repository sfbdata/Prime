<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Enum\OrigemDaConexao;
use App\Whatsapp\Enum\SituacaoDaConexao;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(ConexaoWhatsapp::class)]
final class ConexaoWhatsappAvisoDaMetaTest extends TestCase
{
    #[TestDox('DISABLE suspende e REINSTATE reativa, guardando o momento do aviso')]
    public function testSuspendeEReativa(): void
    {
        $conexao = self::conectada();

        self::assertTrue($conexao->aplicarAvisoDaMeta(true, new \DateTimeImmutable('2026-12-18 10:00:00')));
        self::assertSame(SituacaoDaConexao::Suspensa, $conexao->getSituacao());
        self::assertTrue($conexao->aplicarAvisoDaMeta(false, new \DateTimeImmutable('2026-12-18 11:00:00')));
        self::assertSame(SituacaoDaConexao::Conectada, $conexao->getSituacao());
        self::assertEquals(new \DateTimeImmutable('2026-12-18 11:00:00'), $conexao->getSituacaoDaMetaEm());
    }

    #[TestDox('DISABLE atrasado, mais velho que o REINSTATE já aplicado, é descartado')]
    public function testDescartaAvisoAtrasado(): void
    {
        $conexao = self::conectada();
        $conexao->aplicarAvisoDaMeta(false, new \DateTimeImmutable('2026-12-18 11:00:00'));

        self::assertFalse($conexao->aplicarAvisoDaMeta(true, new \DateTimeImmutable('2026-12-18 10:00:00')));
        self::assertFalse($conexao->aplicarAvisoDaMeta(true, new \DateTimeImmutable('2026-12-18 11:00:00')), 'o mesmo momento também não vale de novo');
        self::assertSame(SituacaoDaConexao::Conectada, $conexao->getSituacao());
        self::assertEquals(new \DateTimeImmutable('2026-12-18 11:00:00'), $conexao->getSituacaoDaMetaEm());
    }

    #[TestDox('conexão desconectada ou ainda conectando não muda por aviso da Meta')]
    public function testSoMexeEmConectadaOuSuspensa(): void
    {
        $conectando = new ConexaoWhatsapp(new Tenant(), OrigemDaConexao::CadastroMeta, null, null);
        $desconectada = self::conectada();
        $desconectada->desconectar(null);

        self::assertFalse($conectando->aplicarAvisoDaMeta(false, new \DateTimeImmutable()));
        self::assertFalse($desconectada->aplicarAvisoDaMeta(false, new \DateTimeImmutable()));
        self::assertSame(SituacaoDaConexao::Conectando, $conectando->getSituacao());
        self::assertSame(SituacaoDaConexao::Desconectada, $desconectada->getSituacao());
        self::assertNull($desconectada->getSituacaoDaMetaEm());
    }

    private static function conectada(): ConexaoWhatsapp
    {
        $conexao = new ConexaoWhatsapp(new Tenant(), OrigemDaConexao::CadastroMeta, null, null);
        $conexao->concluir('5561982569322', '1001', '2001', 'cifrado-de-teste', 1, null);

        return $conexao;
    }
}
