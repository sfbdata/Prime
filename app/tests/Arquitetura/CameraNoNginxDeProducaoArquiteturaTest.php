<?php

declare(strict_types=1);

namespace App\Tests\Arquitetura;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * A câmera pelo navegador (getUserMedia) precisa de `camera=(self)` no Permissions-Policy do nginx de produção. Com
 * `camera=()` o navegador recusa a câmera sem perguntar à pessoa, e quebram: a selfie da assinatura da folha do Ponto
 * (public/js/ponto-folha.js), a leitura de QR Code da aba Validar da assinatura eletrônica
 * (public/js/assinatura-validar.js). O reconhecimento facial do Ponto (M19.1, em construção) também precisa. Microfone
 * segue bloqueado.
 */
#[CoversNothing]
final class CameraNoNginxDeProducaoArquiteturaTest extends TestCase
{
    #[TestDox('o nginx de produção libera a câmera só para o próprio site, nos dois blocos, e mantém o microfone fechado')]
    public function testCameraLiberadaSoParaOProprioSite(): void
    {
        $conf = (string) file_get_contents(\dirname(__DIR__, 3).'/nginx/conf.d/nginx.prod.conf');

        self::assertSame(2, substr_count($conf, 'add_header Permissions-Policy "geolocation=(self), microphone=(), camera=(self)" always;'));
        self::assertStringNotContainsString('camera=()', $conf);
        self::assertStringNotContainsString('camera=*', $conf);
    }
}
