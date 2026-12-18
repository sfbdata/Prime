<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Unit;

use App\Whatsapp\Webhook\AssinaturaDaMeta;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AssinaturaDaMeta::class)]
final class AssinaturaDaMetaTest extends TestCase
{
    private const SEGREDO = 'segredo-do-app';
    private const CORPO = '{"object":"whatsapp_business_account","entry":[]}';

    public function testAceitaAAssinaturaDoCorpoBruto(): void
    {
        $assinatura = new AssinaturaDaMeta(self::SEGREDO);

        self::assertTrue($assinatura->confere(self::CORPO, 'sha256=' . hash_hmac('sha256', self::CORPO, self::SEGREDO)));
        self::assertTrue($assinatura->confere(self::CORPO, 'sha256=' . strtoupper(hash_hmac('sha256', self::CORPO, self::SEGREDO))));
    }

    public function testRecusaCorpoReformatadoOutroSegredoOuCabecalhoErrado(): void
    {
        $assinatura = new AssinaturaDaMeta(self::SEGREDO);
        $certa = hash_hmac('sha256', self::CORPO, self::SEGREDO);

        self::assertFalse($assinatura->confere(self::CORPO . ' ', 'sha256=' . $certa), 'um byte a mais já recusa');
        self::assertFalse($assinatura->confere(self::CORPO, 'sha256=' . hash_hmac('sha256', self::CORPO, 'outro')));
        self::assertFalse($assinatura->confere(self::CORPO, $certa), 'sem o prefixo sha256=');
        self::assertFalse($assinatura->confere(self::CORPO, null));
        self::assertFalse($assinatura->confere(self::CORPO, 'sha256='));
    }

    public function testSemSegredoConfiguradoNadaEAceito(): void
    {
        foreach ([null, ''] as $segredo) {
            $assinatura = new AssinaturaDaMeta($segredo);
            self::assertFalse($assinatura->confere(self::CORPO, 'sha256=' . hash_hmac('sha256', self::CORPO, '')));
        }
    }

    public function testTokenDeVerificacao(): void
    {
        self::assertTrue((new AssinaturaDaMeta(self::SEGREDO, 'token-certo'))->tokenDeVerificacaoConfere('token-certo'));
        self::assertFalse((new AssinaturaDaMeta(self::SEGREDO, 'token-certo'))->tokenDeVerificacaoConfere('token-errado'));
        self::assertFalse((new AssinaturaDaMeta(self::SEGREDO, null))->tokenDeVerificacaoConfere(''));
        self::assertFalse((new AssinaturaDaMeta(self::SEGREDO, ''))->tokenDeVerificacaoConfere(''));
    }
}
