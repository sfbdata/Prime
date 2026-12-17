<?php

declare(strict_types=1);

namespace App\Tests\Auth\Functional;

use App\Auth\Controller\SegundaEtapaController;
use App\Auth\DoisFatores\ConclusaoDaEntrada;
use App\Auth\DoisFatores\PendenciaDaSegundaEtapa;
use App\Auth\EventListener\SegundaEtapaNaEntradaListener;
use App\Auth\Infra\FacebookLoginApi;
use App\Auth\Infra\GoogleLoginApi;
use App\Auth\UseCase\ConferirSegundaEtapaUseCase;
use App\Entity\Auth\User;
use App\Security\SessaoEncerradaEmTodosOsAparelhosListener;
use App\Tests\Auth\Cenario\ContaComDuasEtapas;
use App\Tests\Auth\FacebookLoginFalso;
use App\Tests\Auth\GoogleLoginFalso;
use App\Tests\Functional\JusPrimeWebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * A entrada com a verificação em duas etapas (spec duas-etapas, "Entrada" e "Testes"): a senha certa de quem tem a
 * verificação ativa não abre sessão; só o código (do aplicativo ou de recuperação) completa a entrada.
 */
#[CoversClass(SegundaEtapaNaEntradaListener::class)]
#[CoversClass(SegundaEtapaController::class)]
#[CoversClass(ConferirSegundaEtapaUseCase::class)]
#[CoversClass(ConclusaoDaEntrada::class)]
#[CoversClass(PendenciaDaSegundaEtapa::class)]
final class DuasEtapasNaEntradaTest extends JusPrimeWebTestCase
{
    use ContaComDuasEtapas;

    #[TestDox('Sem a verificação, a senha entra como hoje (véu /login/entrando) e não há pendência')]
    public function testSemVerificacaoEntraComoHoje(): void
    {
        $client = $this->cliente();
        $this->entrarComSenha($client, $this->conta(false));

        self::assertSame('/login/entrando', $this->destino($client));
        self::assertNull($this->pendencia($client));
    }

    #[TestDox('Com a verificação, a senha não autentica: volta ao /login com a pendência, sem erro, sem cookie e sem aviso de acesso')]
    public function testSenhaSoDeixaAPendencia(): void
    {
        $client = $this->cliente();
        $user = $this->conta(true);

        $this->entrarComSenha($client, $user, manter: true);

        self::assertResponseRedirects('/login');
        self::assertEmailCount(0);
        self::assertNull($client->getCookieJar()->get('REMEMBERME'));
        $pendencia = $this->pendencia($client);
        self::assertSame($user->getId(), $pendencia['usuario'] ?? null);
        self::assertTrue($pendencia['manter'] ?? null);

        $client->request('GET', '/login');
        self::assertResponseIsSuccessful('a tela de login abre: ninguém está logado');
        self::assertSelectorNotExists('.lg-flash--error');
        $client->request('GET', '/termos/aceitar');
        self::assertResponseRedirects('http://localhost/login', null, 'rota protegida segue barrada');
        $client->request('GET', '/notificacoes/count', [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseStatusCodeSame(401, 'pedido de dados segue barrado');
    }

    #[TestDox('O código certo completa a entrada pelo véu; o mesmo código não entra duas vezes')]
    public function testCodigoCompletaESemReuso(): void
    {
        $client = $this->cliente();
        $user = $this->conta(true);
        $this->entrarComSenha($client, $user);
        $codigo = $this->codigo();

        $this->enviarCodigo($client, ['codigo' => $codigo]);

        self::assertSame('/login/entrando', $this->destino($client));
        self::assertNull($this->pendencia($client));
        self::assertTrue($this->logado($client));

        $client->getCookieJar()->clear();
        $this->entrarComSenha($client, $user);
        $this->enviarCodigo($client, ['codigo' => $codigo]);
        self::assertResponseRedirects('/login');
        self::assertNotNull($this->pendencia($client), 'código recusado: a pendência segue');
        self::assertFalse($this->logado($client));
    }

    #[TestDox('Pedido de dados (fetch) recebe JSON: erro com mensagem e, no certo, o destino')]
    public function testRespostaEmJson(): void
    {
        $client = $this->cliente();
        $this->entrarComSenha($client, $this->conta(true));
        $json = ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];

        $client->request('POST', '/login/segunda-etapa', ['codigo' => $this->codigoErrado(), '_token' => $this->token($client)], [], $json);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('codigo', json_decode((string) $client->getResponse()->getContent(), true)['erro']);

        // Só o campo de recuperação, vazio: a recusa é dele. O formulário sem JavaScript manda os dois, e aí é do código.
        $client->request('POST', '/login/segunda-etapa', ['recuperacao' => '', '_token' => $this->token($client)], [], $json);
        self::assertSame('recuperacao', json_decode((string) $client->getResponse()->getContent(), true)['erro']);
        $client->request('POST', '/login/segunda-etapa', ['codigo' => '', 'recuperacao' => '', '_token' => $this->token($client)], [], $json);
        self::assertSame('codigo', json_decode((string) $client->getResponse()->getContent(), true)['erro']);

        $client->request('POST', '/login/segunda-etapa', ['codigo' => $this->codigo(), '_token' => $this->token($client)], [], $json);
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('/login/entrando', (string) json_decode((string) $client->getResponse()->getContent(), true)['destino']);
    }

    #[TestDox('Sem o token CSRF da janela, o código nem é conferido')]
    public function testSemToken(): void
    {
        $client = $this->cliente();
        $this->entrarComSenha($client, $this->conta(true));

        $client->request('POST', '/login/segunda-etapa', ['codigo' => $this->codigo(), '_token' => 'falso']);

        self::assertResponseRedirects('/login');
        self::assertFalse($this->logado($client));
        self::assertNotNull($this->pendencia($client));
    }

    #[TestDox('O código de recuperação vale uma vez e avisa por e-mail quantos restam')]
    public function testRecuperacaoValeUmaVez(): void
    {
        $client = $this->cliente();
        $user = $this->conta(true);
        $recuperacao = strtolower($this->recuperacao[0]);

        $this->entrarComSenha($client, $user);
        $this->enviarCodigo($client, ['recuperacao' => $recuperacao]);
        self::assertSame('/login/entrando', $this->destino($client));
        self::assertEmailCount(1);
        self::assertStringContainsString('Restam 7 códigos', (string) self::getMailerMessage()?->getHtmlBody());

        $client->getCookieJar()->clear();
        $this->entrarComSenha($client, $user);
        $this->enviarCodigo($client, ['recuperacao' => $recuperacao]);
        self::assertResponseRedirects('/login');
        self::assertFalse($this->logado($client));
    }

    #[TestDox('Cinco códigos errados apagam a pendência; o login avisa os minutos')]
    public function testCincoErrosApagamAPendencia(): void
    {
        $client = $this->cliente();
        $this->entrarComSenha($client, $this->conta(true));

        for ($i = 1; $i <= 4; ++$i) {
            $this->enviarCodigo($client, ['codigo' => $this->codigoErrado()]);
            self::assertNotNull($this->pendencia($client), 'erro ' . $i . ': a pendência segue');
        }
        $this->enviarCodigo($client, ['codigo' => $this->codigoErrado()]);

        self::assertNull($this->pendencia($client));
        $client->request('GET', '/login');
        self::assertAnySelectorTextContains('.lg-flash--error', 'Muitas tentativas. Entre com a senha de novo em 15 minutos.');
    }

    #[TestDox('O código certo não gasta tentativa: quatro erros e o certo deixam uma tentativa')]
    public function testCodigoCertoNaoGastaTentativa(): void
    {
        $client = $this->cliente();
        $user = $this->conta(true);
        $this->entrarComSenha($client, $user);
        for ($i = 0; $i < 4; ++$i) {
            $this->enviarCodigo($client, ['codigo' => $this->codigoErrado()]);
        }

        $this->enviarCodigo($client, ['codigo' => $this->codigo()]);

        self::assertSame('/login/entrando', $this->destino($client));
        /** @var RateLimiterFactoryInterface $limites */
        $limites = static::getContainer()->get('limiter.dois_fatores_por_usuario');
        self::assertSame(1, $limites->create('usuario:' . $user->getId())->consume(0)->getRemainingTokens());
    }

    #[TestDox('Pendência vencida (mais de 10 minutos) volta a pedir a senha')]
    public function testPendenciaVencida(): void
    {
        $client = $this->cliente();
        $this->entrarComSenha($client, $this->conta(true));
        $sessao = $client->getSession();
        $velha = $sessao->get(PendenciaDaSegundaEtapa::SESSAO);
        $velha['desde'] = time() - 601;
        $sessao->set(PendenciaDaSegundaEtapa::SESSAO, $velha);
        $sessao->save();

        $this->enviarCodigo($client, ['codigo' => $this->codigo()]);

        self::assertResponseRedirects('/login');
        self::assertNull($this->pendencia($client));
        self::assertFalse($this->logado($client));
    }

    #[TestDox('Cancelar apaga a pendência e o login mostra o aviso do desenho')]
    public function testCancelar(): void
    {
        $client = $this->cliente();
        $this->entrarComSenha($client, $this->conta(true));

        $this->enviarCodigo($client, [], '/login/segunda-etapa/cancelar');

        self::assertResponseRedirects('/login');
        self::assertNull($this->pendencia($client));
        $client->request('GET', '/login');
        self::assertSelectorTextContains('.lg-flash--warning', 'Entrada cancelada: a verificação em duas etapas está ativa nesta conta.');
        $this->enviarCodigo($client, ['codigo' => $this->codigo()]);
        self::assertFalse($this->logado($client), 'sem pendência o código não entra');
    }

    #[TestDox('"Manter conectado": o cookie só nasce depois do código, e só se a pessoa marcou a caixa')]
    public function testManterConectadoSoDepoisDoCodigo(): void
    {
        $client = $this->cliente();
        $com = $this->conta(true);
        $this->entrarComSenha($client, $com, manter: true);
        self::assertSame(0, $this->series($com));

        $this->enviarCodigo($client, ['codigo' => $this->codigo()]);
        self::assertNotNull($client->getCookieJar()->get('REMEMBERME'));
        self::assertSame(1, $this->series($com));

        $client->getCookieJar()->clear();
        $sem = $this->conta(true);
        $this->entrarComSenha($client, $sem);
        $this->enviarCodigo($client, ['codigo' => $this->codigo()]);
        self::assertSame('/login/entrando', $this->destino($client));
        self::assertNull($client->getCookieJar()->get('REMEMBERME'));
        self::assertSame(0, $this->series($sem));
    }

    #[TestDox('A volta só com o cookie de "Manter conectado" entra sem pedir o código de novo, sem pendência')]
    public function testVoltaPeloCookieNaoPedeOCodigo(): void
    {
        $client = $this->cliente();
        $conta = $this->conta(true);
        $this->entrarComSenha($client, $conta, manter: true);
        $this->enviarCodigo($client, ['codigo' => $this->codigo()]);
        $cookie = $client->getCookieJar()->get('REMEMBERME');
        self::assertNotNull($cookie);

        // Outro dia, sessão vencida: só o cookie volta.
        $client->getCookieJar()->clear();
        $client->getCookieJar()->set($cookie);

        $client->request('GET', '/perfil');
        $resposta = $client->getResponse();
        self::assertFalse(
            $resposta->isRedirect() && str_contains((string) $resposta->headers->get('Location'), '/login'),
            'o cookie entra sem o código, sem voltar ao /login',
        );
        self::assertTrue($this->logado($client), 'a pessoa está logada');
        self::assertNotSame('/login', $this->destino($client));
        self::assertNull($this->pendencia($client), 'a volta pelo cookie não cria pendência');
        self::assertNotNull($client->getCookieJar()->get('REMEMBERME'), 'o cookie continua');
    }

    #[TestDox('A tela de login recebe a pendência para abrir a janela do código (PR2)')]
    public function testTelaRecebeAPendencia(): void
    {
        $client = $this->cliente();
        $this->entrarComSenha($client, $this->conta(true));
        $request = new \Symfony\Component\HttpFoundation\Request();
        $request->setSession($client->getSession());

        $tela = PendenciaDaSegundaEtapa::paraATela($request, time());

        self::assertNotNull($tela);
        self::assertEqualsWithDelta(time() + 600, $tela['expiraEm'], 5);
        self::assertSame(['expiraEm', 'provedor'], array_keys($tela), 'nem e-mail nem identificador chegam à tela');
        self::assertSame('senha', $tela['provedor']);
    }

    #[TestDox('Entrar com o Google também pede o código; a conta só é ligada ao Google na conclusão')]
    public function testGooglePedeOCodigo(): void
    {
        $client = $this->cliente();
        $google = new GoogleLoginFalso();
        static::getContainer()->set(GoogleLoginApi::class, $google->api());
        $user = $this->conta(true, uniqid('duas_') . '@gmail.com');
        $google->email = (string) $user->getEmail();

        $client->request('GET', '/login/google');
        parse_str((string) parse_url((string) $client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $ida);
        $google->nonce = $ida['nonce'];
        $client->request('GET', '/login/google/callback?code=abc&state=' . $ida['state']);

        self::assertResponseRedirects('/login');
        self::assertNull($this->recarregar($user)->getGoogleSub());
        self::assertSame($google->sub, $this->pendencia($client)['google']['sub'] ?? null);
        self::assertSame(
            'Conta do Google conferida. Falta o código do seu aplicativo autenticador.',
            $client->request('GET', '/login')->filter('#lg2f .bj2f__titulos > .bj2f__sub')->text(),
        );

        $this->enviarCodigo($client, ['codigo' => $this->codigo()]);
        self::assertSame('/login/entrando', $this->destino($client));
        self::assertSame($google->sub, $this->recarregar($user)->getGoogleSub());
    }

    #[TestDox('Entrar com o Facebook também pede o código')]
    public function testFacebookPedeOCodigo(): void
    {
        $client = $this->cliente();
        $facebook = new FacebookLoginFalso();
        static::getContainer()->set(FacebookLoginApi::class, $facebook->api());
        $user = $this->conta(true);
        $facebook->id = uniqid('fb-');
        $user->ligarAoFacebook($facebook->id);
        $this->em()->flush();

        $client->request('GET', (string) $client->request('GET', '/login?abrir=cadastro')->filter('#lgCdFacebook')->attr('href'));
        parse_str((string) parse_url((string) $client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $ida);
        $client->request('GET', '/login/facebook/callback?code=abc&state=' . $ida['state']);

        self::assertResponseRedirects('/login');
        self::assertSame(
            'Mais um passo para confirmar que é você.',
            $client->request('GET', '/login')->filter('#lg2f .bj2f__titulos > .bj2f__sub')->text(),
        );
        self::assertSame((int) $user->getId(), $this->pendencia($client)['usuario'] ?? null);
        $client->request('GET', '/perfil');
        self::assertResponseRedirects('/login');

        $this->enviarCodigo($client, ['codigo' => $this->codigo()]);
        self::assertSame('/login/entrando', $this->destino($client));
    }

    #[TestDox('Depois do código a pessoa volta ao pedido que fez antes de entrar, inclusive o /oauth/authorize do conector')]
    public function testVoltaAoAutorizarDepoisDoCodigo(): void
    {
        $client = $this->cliente();
        $client->request('GET', '/oauth/authorize?client_id=abc');
        self::assertResponseRedirects('/login');

        $this->entrarComSenha($client, $this->conta(true));
        self::assertSame('/login', $this->destino($client));
        $this->enviarCodigo($client, ['codigo' => $this->codigo()]);

        self::assertSame('/oauth/authorize', $this->destino($client));
        self::assertSame('client_id=abc', parse_url((string) $client->getResponse()->headers->get('Location'), \PHP_URL_QUERY));
    }

    #[TestDox('O login grava na sessão a ativação que viu: 0 sem a verificação, o instante da ativação com ela')]
    public function testSessaoGuardaAAtivacaoVista(): void
    {
        $client = $this->cliente();
        $this->entrarComSenha($client, $this->conta(false));
        self::assertSame(0, $client->getSession()?->get(SessaoEncerradaEmTodosOsAparelhosListener::DUAS_ETAPAS_VISTAS));

        $client->getCookieJar()->clear();
        $com = $this->conta(true);
        $this->entrarComSenha($client, $com);
        $this->enviarCodigo($client, ['codigo' => $this->codigo()]);
        self::assertSame(
            $com->getDoisFatoresAtivadoEm()?->getTimestamp(),
            $client->getSession()?->get(SessaoEncerradaEmTodosOsAparelhosListener::DUAS_ETAPAS_VISTAS),
        );
    }

    #[TestDox('O segredo não abre (chave do servidor trocada ou ausente): 503, ninguém entra')]
    public function testSegredoQueNaoAbre(): void
    {
        $client = $this->cliente();
        $user = $this->conta(true);
        $this->entrarComSenha($client, $user);
        $this->em()->getConnection()->executeStatement('UPDATE "user" SET dois_fatores_segredo = ? WHERE id = ?', ['cifra-estragada', $user->getId()]);

        $client->request('POST', '/login/segunda-etapa', ['codigo' => $this->codigo(), '_token' => $this->token($client)], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

        self::assertResponseStatusCodeSame(503);
        self::assertSame('indisponivel', json_decode((string) $client->getResponse()->getContent(), true)['erro']);
        self::assertFalse($this->logado($client));
    }

    private function recarregar(User $user): User
    {
        $this->em()->clear();
        $recarregado = $this->em()->find(User::class, $user->getId());
        \assert($recarregado instanceof User);

        return $recarregado;
    }
}
