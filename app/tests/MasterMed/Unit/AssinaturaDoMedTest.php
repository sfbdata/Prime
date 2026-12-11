<?php

declare(strict_types=1);

namespace App\Tests\MasterMed\Unit;

use App\MasterMed\Service\AssinaturaDoMed;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * O vetor de teste da spec master-med 7.0: o Med tem um teste que confere exatamente estes valores, e este é o do
 * BlueJus. Mudou um byte aqui, os dois lados deixam de se entender.
 */
#[CoversClass(AssinaturaDoMed::class)]
final class AssinaturaDoMedTest extends TestCase
{
    private const SEGREDO = 'segredo-de-teste-nao-usar-em-producao'; // segredo:permitido (vetor de teste público da spec 7.0)
    private const INSTANTE = '2026-12-08T12:00:00Z';
    private const MENSAGEM = '0b7c2e9a-1f3d-4c5e-8a6b-9d0e1f2a3b4c';
    private const CORPO = '{"versao":1,"id":"0b7c2e9a-1f3d-4c5e-8a6b-9d0e1f2a3b4c","tipo":"usuario.criado","aconteceuEm":"2026-12-08T11:59:58Z","dados":{"id":34,"conta":12,"nome":"Ana Exemplo","papel":"secretaria","situacao":"ativo"}}';

    #[TestDox('o SHA-256 do corpo do vetor confere byte a byte')]
    public function testHashDoCorpoDoVetor(): void
    {
        self::assertSame('e82bd27d426c69950002964f1d5dd6eb460d21f5c26dcc6ab1d97860a3df5dde', hash('sha256', self::CORPO));
    }

    #[TestDox('o texto assinado são cinco linhas unidas por \n, sem \n no fim')]
    public function testTextoAssinado(): void
    {
        $texto = (new AssinaturaDoMed())->textoAssinado(self::INSTANTE, self::MENSAGEM, 'post', '/api/med/v1/fatos', self::CORPO);

        self::assertSame(
            self::INSTANTE . "\n" . self::MENSAGEM . "\nPOST\n/api/med/v1/fatos\ne82bd27d426c69950002964f1d5dd6eb460d21f5c26dcc6ab1d97860a3df5dde",
            $texto,
        );
    }

    #[TestDox('a assinatura do vetor confere exatamente')]
    public function testAssinaturaDoVetor(): void
    {
        $assinatura = (new AssinaturaDoMed())->assinar(self::INSTANTE, self::MENSAGEM, 'POST', '/api/med/v1/fatos', self::CORPO, self::SEGREDO);

        self::assertSame('72548a4420582526091eadfe6bea76f9460e5f433448df2776a26da970788216', $assinatura);
    }

    #[TestDox('confere aceita a assinatura certa e recusa um byte trocado no corpo, no caminho ou no segredo')]
    public function testConfere(): void
    {
        $assinatura = new AssinaturaDoMed();
        $certa = '72548a4420582526091eadfe6bea76f9460e5f433448df2776a26da970788216';

        self::assertTrue($assinatura->confere($certa, self::INSTANTE, self::MENSAGEM, 'POST', '/api/med/v1/fatos', self::CORPO, self::SEGREDO));
        self::assertFalse($assinatura->confere($certa, self::INSTANTE, self::MENSAGEM, 'POST', '/api/med/v1/fatos', self::CORPO . ' ', self::SEGREDO));
        self::assertFalse($assinatura->confere($certa, self::INSTANTE, self::MENSAGEM, 'POST', '/api/med/v1/fatos?a=1', self::CORPO, self::SEGREDO));
        self::assertFalse($assinatura->confere($certa, self::INSTANTE, self::MENSAGEM, 'POST', '/api/med/v1/fatos', self::CORPO, 'outro'));
    }

    #[TestDox('corpo vazio assina o SHA-256 da cadeia vazia')]
    public function testCorpoVazio(): void
    {
        $texto = (new AssinaturaDoMed())->textoAssinado(self::INSTANTE, self::MENSAGEM, 'GET', '/x', '');

        self::assertStringEndsWith("\ne3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855", $texto);
    }
}
