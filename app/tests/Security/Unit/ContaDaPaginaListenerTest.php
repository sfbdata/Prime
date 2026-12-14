<?php

declare(strict_types=1);

namespace App\Tests\Security\Unit;

use App\Entity\Auth\User;
use App\Security\ContaDaPaginaListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Http\AccessMapInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

#[CoversClass(ContaDaPaginaListener::class)]
final class ContaDaPaginaListenerTest extends TestCase
{
    #[TestDox('O campo sai do corpo antes do controller, seja a conta igual ou não')]
    public function testOCampoSaiDoCorpo(): void
    {
        $request = $this->envio(['_conta_da_pagina' => '7', 'titulo' => 'x']);

        $evento = $this->passar($request, $this->logado(7));

        self::assertFalse($evento->hasResponse());
        self::assertSame(['titulo' => 'x'], $request->request->all());
    }

    #[TestDox('Quem entrou pelo "manter conectado" também é conferido')]
    public function testLembrarMe(): void
    {
        $evento = $this->passar($this->envio(['_conta_da_pagina' => '7']), new RememberMeToken($this->usuario(8), 'main'));

        self::assertSame(409, $evento->getResponse()?->getStatusCode());
    }

    /** @param array<string, string> $cabecalhos */
    #[TestDox('A recusa é página para quem navega, inclusive num quadro, e JSON para o pedido de dados')]
    #[DataProvider('tiposDePedido')]
    public function testFormatoDaRecusa(array $cabecalhos, string $tipo): void
    {
        $request = $this->envio(['_conta_da_pagina' => '7']);
        $request->headers->add($cabecalhos);

        $resposta = $this->passar($request, $this->logado(8))->getResponse();

        self::assertSame(409, $resposta?->getStatusCode());
        self::assertSame('1', $resposta->headers->get(ContaDaPaginaListener::CABECALHO_DA_RECUSA));
        self::assertSame($tipo === 'json', $resposta instanceof JsonResponse);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function tiposDePedido(): iterable
    {
        yield 'formulário na página' => [['Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'document'], 'pagina'];
        yield 'formulário num quadro' => [['Sec-Fetch-Mode' => 'navigate', 'Sec-Fetch-Dest' => 'iframe'], 'pagina'];
        yield 'fetch' => [['Sec-Fetch-Mode' => 'cors', 'Sec-Fetch-Dest' => 'empty'], 'json'];
    }

    #[TestDox('Rota sem estado (o /mcp do conector) não lê o token nem a sessão')]
    public function testRotaSemEstado(): void
    {
        $request = $this->envio();
        $request->headers->set(ContaDaPaginaListener::CABECALHO, '7');
        $request->attributes->set('_stateless', true);
        $tokens = $this->createMock(TokenStorageInterface::class);
        $tokens->expects(self::never())->method('getToken');

        self::assertFalse($this->passarCom($request, $tokens)->hasResponse());
    }

    /** @param array<string, mixed> $corpo */
    #[TestDox('Sem a conta da página, ou com o campo ilegível, o envio passa')]
    #[DataProvider('corposSemConta')]
    public function testSemContaPassa(array $corpo): void
    {
        self::assertFalse($this->passar($this->envio($corpo), $this->logado(8))->hasResponse());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function corposSemConta(): iterable
    {
        yield 'sem o campo' => [['titulo' => 'x']];
        yield 'campo vazio' => [['_conta_da_pagina' => '']];
        yield 'campo em lista' => [['_conta_da_pagina' => ['7']]];
    }

    #[TestDox('Leitura nunca é recusada, mesmo com a conta de outra pessoa')]
    public function testLeituraPassa(): void
    {
        $request = Request::create('/pasta/1');
        $request->headers->set(ContaDaPaginaListener::CABECALHO, '7');

        self::assertFalse($this->passar($request, $this->logado(8))->hasResponse());
    }

    /** @param array<string, mixed> $corpo */
    private function envio(array $corpo = []): Request
    {
        return Request::create('/pasta/1', 'POST', $corpo);
    }

    private function logado(int $id): TokenInterface
    {
        return new UsernamePasswordToken($this->usuario($id), 'main');
    }

    private function usuario(int $id): User
    {
        $user = (new User())->setEmail('conta' . $id . '@test.com')->setRoles(['ROLE_USER']);
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }

    private function passar(Request $request, TokenInterface $token): RequestEvent
    {
        $tokens = $this->createStub(TokenStorageInterface::class);
        $tokens->method('getToken')->willReturn($token);

        return $this->passarCom($request, $tokens);
    }

    private function passarCom(Request $request, TokenStorageInterface $tokens): RequestEvent
    {
        $mapa = $this->createStub(AccessMapInterface::class);
        $mapa->method('getPatterns')->willReturn([['ROLE_USER'], null]);
        $twig = new Environment(new ArrayLoader(['security/conta_trocada.html.twig' => '{{ email }}']));
        $evento = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
        (new ContaDaPaginaListener($tokens, $this->createStub(TranslatorInterface::class), $twig, $mapa))($evento);

        return $evento;
    }
}
