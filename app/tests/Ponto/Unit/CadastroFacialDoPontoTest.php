<?php

declare(strict_types=1);

namespace App\Tests\Ponto\Unit;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\Entity\CadastroFacialDoPonto;
use App\Ponto\Enum\SituacaoDoCadastroFacial;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * O cadastro facial de uma pessoa num escritório (M19.1): a decisão, o template só com a autorização, a recusa que
 * apaga o template, os contadores de tentativa e a limpeza do IP e do navegador.
 */
#[CoversClass(CadastroFacialDoPonto::class)]
#[Group('ponto')]
final class CadastroFacialDoPontoTest extends TestCase
{
    #[TestDox('A autorização nasce sem template, com a versão do texto, quando, IP e navegador')]
    public function testAutorizadoSemTemplate(): void
    {
        $em = new \DateTimeImmutable('2026-12-01 09:00:00');
        $cadastro = CadastroFacialDoPonto::autorizado($tenant = new Tenant(), $pessoa = new User(), 1, '10.0.0.1', 'Firefox', $em);

        self::assertSame([$tenant, $pessoa, SituacaoDoCadastroFacial::Autorizado, 1, $em], [$cadastro->getTenant(), $cadastro->getUser(), $cadastro->getSituacao(), $cadastro->getVersaoTextoAceite(), $cadastro->getDecididoEm()]);
        self::assertSame(['10.0.0.1', 'Firefox'], [$cadastro->getIp(), $cadastro->getNavegador()]);
        self::assertTrue($cadastro->estaAutorizado());
        self::assertFalse($cadastro->temTemplate());
        self::assertNull($cadastro->templateCifrado());
        self::assertSame([0, 0, 0], [$cadastro->getTentativas(), $cadastro->getFalhas(), $cadastro->getFalhasSeguidas()]);
    }

    #[TestDox('O template entra só com a autorização: na recusa, DomainException e nada muda')]
    public function testTemplateSoComAutorizacao(): void
    {
        $recusado = CadastroFacialDoPonto::recusado(new Tenant(), new User(), 1, null, null, new \DateTimeImmutable());

        try {
            $recusado->gravarTemplate('cifrado', 1, CadastroFacialDoPonto::MODELO_SFACE);
            self::fail('esperava a recusa do template sem autorização');
        } catch (\DomainException) {
            self::assertFalse($recusado->temTemplate());
        }
    }

    #[TestDox('Gravar o template guarda as versões da chave e do modelo; dado inválido é recusado')]
    public function testGravarTemplate(): void
    {
        $cadastro = $this->autorizado();
        $cadastro->gravarTemplate('cifrado', 1, CadastroFacialDoPonto::MODELO_SFACE);

        self::assertSame(['cifrado', 1, 'sface_2021dec'], [$cadastro->templateCifrado(), $cadastro->getVersaoChave(), $cadastro->getVersaoModelo()]);
        self::assertTrue($cadastro->temTemplate());

        foreach ([['', 1, 'm'], ['x', 0, 'm'], ['x', 256, 'm'], ['x', 1, ''], ['x', 1, str_repeat('m', 41)]] as [$cifrado, $versao, $modelo]) {
            try {
                $cadastro->gravarTemplate($cifrado, $versao, $modelo);
                self::fail('esperava a recusa do template inválido');
            } catch (\InvalidArgumentException) {
                self::assertSame('cifrado', $cadastro->templateCifrado(), 'o template anterior fica');
            }
        }
    }

    #[TestDox('O template lido do banco chega como stream e sai como texto')]
    public function testTemplateDoBancoComoStream(): void
    {
        $cadastro = $this->autorizado();
        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, "\x00\x01binario");
        (new \ReflectionProperty(CadastroFacialDoPonto::class, 'templateCifrado'))->setValue($cadastro, $stream);

        self::assertSame("\x00\x01binario", $cadastro->templateCifrado());
        self::assertSame("\x00\x01binario", $cadastro->templateCifrado(), 'lido de novo, desde o começo');
        self::assertTrue($cadastro->temTemplate());
    }

    #[TestDox('Recusar depois de autorizar apaga o template e as versões dele; os contadores ficam')]
    public function testRecusarApagaOTemplate(): void
    {
        $cadastro = $this->autorizado();
        $cadastro->gravarTemplate('cifrado', 1, CadastroFacialDoPonto::MODELO_SFACE);
        $cadastro->registrarTentativa(false);
        $em = new \DateTimeImmutable('2026-12-02 10:00:00');

        $cadastro->recusar(1, '10.0.0.2', 'Chrome', $em);

        self::assertSame(SituacaoDoCadastroFacial::Recusado, $cadastro->getSituacao());
        self::assertSame([null, null, null], [$cadastro->templateCifrado(), $cadastro->getVersaoChave(), $cadastro->getVersaoModelo()]);
        self::assertSame([$em, '10.0.0.2', 'Chrome'], [$cadastro->getDecididoEm(), $cadastro->getIp(), $cadastro->getNavegador()]);
        self::assertSame([1, 1], [$cadastro->getTentativas(), $cadastro->getFalhas()]);
    }

    #[TestDox('Autorizar de novo, depois da recusa, troca a situação e renova a decisão')]
    public function testAutorizarDepoisDaRecusa(): void
    {
        $cadastro = CadastroFacialDoPonto::recusado(new Tenant(), new User(), 1, null, null, new \DateTimeImmutable('2026-12-01'));
        $cadastro->autorizar(2, '10.0.0.3', 'Safari', $em = new \DateTimeImmutable('2026-12-03'));

        self::assertTrue($cadastro->estaAutorizado());
        self::assertSame([2, $em, '10.0.0.3', 'Safari'], [$cadastro->getVersaoTextoAceite(), $cadastro->getDecididoEm(), $cadastro->getIp(), $cadastro->getNavegador()]);
    }

    #[TestDox('As tentativas: a falha soma nas falhas e nas seguidas; o acerto zera só as seguidas')]
    public function testTentativas(): void
    {
        $cadastro = $this->autorizado();
        $cadastro->registrarTentativa(false);
        $cadastro->registrarTentativa(false);
        self::assertSame([2, 2, 2], [$cadastro->getTentativas(), $cadastro->getFalhas(), $cadastro->getFalhasSeguidas()]);

        $cadastro->registrarTentativa(true);
        self::assertSame([3, 2, 0], [$cadastro->getTentativas(), $cadastro->getFalhas(), $cadastro->getFalhasSeguidas()]);
    }

    #[TestDox('IP e navegador sem NUL nem UTF-8 inválido, aparados e cortados no tamanho da coluna; vazio vira nulo')]
    public function testLimpezaDoIpEDoNavegador(): void
    {
        $cadastro = CadastroFacialDoPonto::autorizado(new Tenant(), new User(), 1, "  10.0.\0" . "0.1 ", str_repeat('á', 300) . "\xC3", new \DateTimeImmutable());

        self::assertSame('10.0.0.1', $cadastro->getIp());
        self::assertSame(255, mb_strlen((string) $cadastro->getNavegador()));
        self::assertTrue(mb_check_encoding((string) $cadastro->getNavegador(), 'UTF-8'));

        $cadastro->autorizar(1, '   ', '', new \DateTimeImmutable());
        self::assertSame([null, null], [$cadastro->getIp(), $cadastro->getNavegador()]);
    }

    private function autorizado(): CadastroFacialDoPonto
    {
        return CadastroFacialDoPonto::autorizado(new Tenant(), new User(), 1, null, null, new \DateTimeImmutable('2026-12-01'));
    }
}
