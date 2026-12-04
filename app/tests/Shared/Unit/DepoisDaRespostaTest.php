<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit;

use App\Shared\Service\DepoisDaResposta;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Translation\LocaleSwitcher;

#[CoversClass(DepoisDaResposta::class)]
final class DepoisDaRespostaTest extends TestCase
{
    #[TestDox('O trabalho só roda depois da resposta, uma vez, no idioma da requisição')]
    public function testRodaUmaVezNoIdiomaDaRequisicao(): void
    {
        $idioma = new LocaleSwitcher('pt_BR', []);
        $depois = new DepoisDaResposta($idioma, $this->createStub(LoggerInterface::class));
        $idiomas = [];
        $depois->executar(static function () use (&$idiomas, $idioma): void {
            $idiomas[] = $idioma->getLocale();
        });
        self::assertSame([], $idiomas);

        $this->terminar($depois, 'en');
        $this->terminar($depois, 'en');

        self::assertSame(['en'], $idiomas);
        self::assertSame('pt_BR', $idioma->getLocale());
    }

    #[TestDox('Erro num trabalho vai para o log e não impede o próximo')]
    public function testErroSoVaiParaOLog(): void
    {
        $falha = new \RuntimeException('SMTP fora');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::anything(), ['exception' => $falha]);
        $depois = new DepoisDaResposta(new LocaleSwitcher('pt_BR', []), $logger);
        $depois->executar(static fn () => throw $falha);
        $rodou = false;
        $depois->executar(static function () use (&$rodou): void {
            $rodou = true;
        });

        $this->terminar($depois);

        self::assertTrue($rodou);
    }

    private function terminar(DepoisDaResposta $depois, string $idioma = 'pt_BR'): void
    {
        $request = Request::create('/');
        $request->setLocale($idioma);
        $depois->aoTerminar(new TerminateEvent($this->createStub(HttpKernelInterface::class), $request, new Response()));
    }
}
