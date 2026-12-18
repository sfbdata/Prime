<?php

declare(strict_types=1);

namespace App\Tests\Auth\Functional;

use App\Auth\Controller\SegundaEtapaController;
use App\Auth\DoisFatores\CodigoPorEmail;
use App\Auth\DoisFatores\PendenciaDaSegundaEtapa;
use App\Auth\EventListener\SegundaEtapaNaEntradaListener;
use App\Auth\Infra\GoogleLoginApi;
use App\Auth\UseCase\EnviarCodigoPorEmailUseCase;
use App\Entity\Auth\User;
use App\Tests\Auth\Cenario\ContaComDuasEtapas;
use App\Tests\Auth\GoogleLoginFalso;
use App\Tests\Functional\JusPrimeWebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;

/**
 * A entrada na forma e-mail (spec entrada-google-apple-codigo-por-email, Parte 2 e "Testes obrigatórios"): o código
 * sai só depois da senha ou do Google conferidos, vale uma vez e até o fim da pendência, o reenvio anula o anterior,
 * e os limites de envio valem por usuário, de qualquer entrada.
 */
#[CoversClass(SegundaEtapaNaEntradaListener::class)]
#[CoversClass(SegundaEtapaController::class)]
#[CoversClass(EnviarCodigoPorEmailUseCase::class)]
#[CoversClass(CodigoPorEmail::class)]
#[CoversClass(PendenciaDaSegundaEtapa::class)]
final class CodigoPorEmailNaEntradaTest extends JusPrimeWebTestCase
{
    use ContaComDuasEtapas;

    #[TestDox('A senha certa manda o código ao e-mail da conta; a janela mostra o endereço mascarado e o código entra')]
    public function testSenhaMandaOCodigoEOCodigoEntra(): void
    {
        $client = $this->cliente();
        $user = $this->contaPorEmail('ana.souza@adv.com.br');

        $this->entrarComSenha($client, $user);

        self::assertResponseRedirects('/login');
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertEmailAddressContains($email, 'To', 'ana.souza@adv.com.br');
        self::assertEmailSubjectContains($email, 'Código de verificação do BlueJus');
        $codigo = $this->codigoDoEmail();
        self::assertSame('email', $this->pendencia($client)['forma'] ?? null);
        self::assertStringNotContainsString($codigo, (string) json_encode($client->getSession()?->all()), 'a sessão guarda só o resumo');

        $pagina = $client->request('GET', '/login');
        self::assertSame('Senha conferida. Falta o código que enviamos ao seu e-mail.', $pagina->filter('#lg2f .bj2f__titulos > .bj2f__sub')->text());
        self::assertSame('a•••@adv.com.br', $pagina->filter('#lg2f [data-2f-forma="email"] [data-2f-destino]')->text());
        self::assertSame('email', $pagina->filter('#lg2f')->attr('data-forma'));
        self::assertCount(1, $pagina->filter('#lg2f [data-2f-forma="aplicativo"][hidden]'), 'o texto do aplicativo fica escondido');
        self::assertCount(1, $pagina->filter('#lg2fReenviar:not([hidden])'));
        self::assertCount(1, $pagina->filter('#lg2fReenviarForm'), 'sem JavaScript, reenviar é um formulário');

        $this->enviarCodigo($client, ['codigo' => $codigo]);
        self::assertSame('/login/entrando', $this->destino($client));
        self::assertNull($this->pendencia($client));
        self::assertNull($client->getSession()?->get(CodigoPorEmail::SESSAO), 'o código sai da sessão ao entrar');
        self::assertTrue($this->logado($client));
    }

    #[TestDox('Código errado: recusa que fala do e-mail e gasta tentativa; o certo depois ainda entra')]
    public function testCodigoErrado(): void
    {
        $client = $this->cliente();
        $user = $this->contaPorEmail();
        $this->entrarComSenha($client, $user);
        $codigo = $this->codigoDoEmail();

        $this->postarJson($client, '/login/segunda-etapa', ['codigo' => $this->outroCodigo($codigo)]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Código incorreto ou já expirado. Use o último código enviado ao seu e-mail.', $this->json($client)['mensagem'] ?? null);

        $this->enviarCodigo($client, ['codigo' => $codigo]);
        self::assertSame('/login/entrando', $this->destino($client));
    }

    #[TestDox('Reenviar só depois de 60 s; o código novo anula o anterior e o anterior não entra')]
    public function testReenvioAnulaOAnterior(): void
    {
        $client = $this->cliente();
        $user = $this->contaPorEmail();
        $this->entrarComSenha($client, $user);
        $primeiro = $this->codigoDoEmail();

        $this->postarJson($client, '/login/segunda-etapa/reenviar');
        self::assertResponseStatusCodeSame(429);
        self::assertSame('espere', $this->json($client)['erro'] ?? null);
        self::assertGreaterThan(0, $this->json($client)['reenvioFalta'] ?? 0);
        self::assertEmailCount(0);

        $this->envelhecerEnvio($client, 61);
        $this->postarJson($client, '/login/segunda-etapa/reenviar');
        self::assertResponseIsSuccessful();
        self::assertTrue($this->json($client)['ok'] ?? false);
        // O controller lê a hora antes do envio e o envio lê de novo: se o segundo virar entre as duas, 61 também é certo.
        self::assertContains($this->json($client)['reenvioFalta'] ?? null, [60, 61]);
        self::assertEmailCount(1);
        $segundo = $this->codigoDoEmail();
        self::assertNotNull($this->pendencia($client), 'reenviar não mexe na pendência');

        if ($primeiro !== $segundo) {
            $this->postarJson($client, '/login/segunda-etapa', ['codigo' => $primeiro]);
            self::assertResponseStatusCodeSame(422, 'o código anterior ao reenvio não vale');
        }
        $this->postarJson($client, '/login/segunda-etapa', ['codigo' => $segundo]);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->json($client)['ok'] ?? false);
    }

    #[TestDox('Até 3 envios por entrada: o terceiro avisa que acabou e o quarto é recusado sem e-mail')]
    public function testTresEnviosPorEntrada(): void
    {
        $client = $this->cliente();
        $this->entrarComSenha($client, $this->contaPorEmail());

        $this->envelhecerEnvio($client, 61);
        $this->postarJson($client, '/login/segunda-etapa/reenviar');
        self::assertTrue($this->json($client)['podeReenviar'] ?? null);
        $this->envelhecerEnvio($client, 61);
        $this->postarJson($client, '/login/segunda-etapa/reenviar');
        self::assertFalse($this->json($client)['podeReenviar'] ?? null);

        $this->envelhecerEnvio($client, 61);
        $this->postarJson($client, '/login/segunda-etapa/reenviar');
        self::assertResponseStatusCodeSame(429);
        self::assertSame('limite', $this->json($client)['erro'] ?? null);
        self::assertEmailCount(0);
        self::assertCount(1, $client->request('GET', '/login')->filter('#lg2fReenviar:not([form])'), 'sem reenvio, o botão não envia o formulário');
    }

    #[TestDox('Limite por usuário: nova entrada não zera; a sexta da hora fica sem e-mail, com aviso, e a recuperação entra')]
    public function testLimitePorUsuarioNaoZeraComNovaEntrada(): void
    {
        $client = $this->cliente();
        $user = $this->contaPorEmail();
        for ($i = 0; $i < 5; ++$i) {
            $client->getCookieJar()->clear();
            $this->entrarComSenha($client, $user);
            self::assertEmailCount(1);
        }

        $client->getCookieJar()->clear();
        $this->entrarComSenha($client, $user);
        self::assertEmailCount(0);
        self::assertNotNull($this->pendencia($client), 'a pendência abre mesmo sem o e-mail');
        $pagina = $client->request('GET', '/login');
        self::assertStringContainsString('Limite de códigos por e-mail alcançado', $pagina->filter('#lg2fErro')->text());

        $this->enviarCodigo($client, ['recuperacao' => $this->recuperacao[0]]);
        self::assertSame('/login/entrando', $this->destino($client));
    }

    #[TestDox('Cinco códigos errados apagam a pendência e o código do e-mail; o certo não entra depois')]
    public function testCincoErrosApagamACodigo(): void
    {
        $client = $this->cliente();
        $this->entrarComSenha($client, $this->contaPorEmail());
        $codigo = $this->codigoDoEmail();

        for ($i = 1; $i <= 5; ++$i) {
            $this->enviarCodigo($client, ['codigo' => $this->outroCodigo($codigo)]);
        }

        self::assertNull($this->pendencia($client));
        self::assertNull($client->getSession()?->get(CodigoPorEmail::SESSAO), 'sem pendência, o código da entrada sai junto');
        $client->request('GET', '/login');
        self::assertAnySelectorTextContains('.lg-flash--error', 'Muitas tentativas. Entre com a senha de novo em 15 minutos.');
        $this->postarJson($client, '/login/segunda-etapa', ['codigo' => $codigo]);
        self::assertFalse($this->logado($client));
    }

    #[TestDox('O código de uma entrada anterior não vale na nova, mesmo quando o envio novo é recusado pelo limite')]
    public function testCodigoDaEntradaAnteriorNaoVale(): void
    {
        $client = $this->cliente();
        $user = $this->contaPorEmail();
        for ($i = 0; $i < 5; ++$i) {
            $this->entrarComSenha($client, $user);
            self::assertEmailCount(1);
        }
        $anterior = $this->codigoDoEmail();

        $this->entrarComSenha($client, $user);
        self::assertEmailCount(0);
        self::assertNotNull($this->pendencia($client));
        self::assertNull($client->getSession()?->get(CodigoPorEmail::SESSAO));

        $this->postarJson($client, '/login/segunda-etapa', ['codigo' => $anterior]);
        self::assertResponseStatusCodeSame(422);
        self::assertFalse($this->logado($client));
    }

    #[TestDox('Código vencido não entra, mesmo certo')]
    public function testCodigoVencido(): void
    {
        $client = $this->cliente();
        $this->entrarComSenha($client, $this->contaPorEmail());
        $codigo = $this->codigoDoEmail();
        $sessao = $client->getSession();
        $guardado = $sessao->get(CodigoPorEmail::SESSAO);
        $guardado['validoAte'] = time() - 1;
        $sessao->set(CodigoPorEmail::SESSAO, $guardado);
        $sessao->save();

        $this->postarJson($client, '/login/segunda-etapa', ['codigo' => $codigo]);
        self::assertResponseStatusCodeSame(422);
    }

    #[TestDox('Cancelar a entrada apaga também o código do e-mail')]
    public function testCancelarApagaOCodigo(): void
    {
        $client = $this->cliente();
        $this->entrarComSenha($client, $this->contaPorEmail());
        self::assertNotNull($client->getSession()?->get(CodigoPorEmail::SESSAO));

        $this->enviarCodigo($client, [], '/login/segunda-etapa/cancelar');

        self::assertNull($client->getSession()?->get(CodigoPorEmail::SESSAO));
    }

    #[TestDox('E-mail sem conta e senha errada: a resposta de hoje e nenhum e-mail enviado')]
    public function testSemContaOuSenhaErradaNaoMandaNada(): void
    {
        $client = $this->cliente();
        $user = $this->contaPorEmail();

        $form = $client->request('GET', '/login')->selectButton('Entrar')->form();
        $form['email'] = (string) $user->getEmail();
        $form['password'] = 'senha-errada-000';
        $client->submit($form);
        self::assertEmailCount(0);
        self::assertNull($this->pendencia($client));

        $form = $client->request('GET', '/login')->selectButton('Entrar')->form();
        $form['email'] = uniqid('ninguem_') . '@adv.com';
        $form['password'] = self::SENHA;
        $client->submit($form);
        self::assertEmailCount(0);
        self::assertNull($this->pendencia($client));
    }

    #[TestDox('Conta no aplicativo: nenhum e-mail na entrada, a tela não recebe dado do e-mail e reenviar encerra a pendência')]
    public function testContaNoAplicativoNaoUsaOEmail(): void
    {
        $client = $this->cliente();
        $this->entrarComSenha($client, $this->conta(true));
        self::assertEmailCount(0);
        $requisicao = new Request();
        $requisicao->setSession($client->getSession());
        self::assertSame(['expiraEm', 'provedor'], array_keys((array) PendenciaDaSegundaEtapa::paraATela($requisicao, time())));
        self::assertCount(0, $client->request('GET', '/login')->filter('#lg2fReenviarForm'));

        $this->postarJson($client, '/login/segunda-etapa/reenviar');
        self::assertResponseStatusCodeSame(409);
        self::assertNull($this->pendencia($client));
        self::assertEmailCount(0);
    }

    #[TestDox('Entrar com o Google na forma e-mail também manda o código, e o texto cita o Google')]
    public function testGoogleMandaOCodigo(): void
    {
        $client = $this->cliente();
        $google = new GoogleLoginFalso();
        static::getContainer()->set(GoogleLoginApi::class, $google->api());
        $user = $this->contaPorEmail(uniqid('duas_') . '@gmail.com');
        $google->email = (string) $user->getEmail();

        $client->request('GET', '/login/google');
        parse_str((string) parse_url((string) $client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $ida);
        $google->nonce = $ida['nonce'];
        $client->request('GET', '/login/google/callback?code=abc&state=' . $ida['state']);

        self::assertResponseRedirects('/login');
        self::assertEmailCount(1);
        $codigo = $this->codigoDoEmail();
        self::assertSame(
            'Conta do Google conferida. Falta o código que enviamos ao seu e-mail.',
            $client->request('GET', '/login')->filter('#lg2f .bj2f__titulos > .bj2f__sub')->text(),
        );
        $this->enviarCodigo($client, ['codigo' => $codigo]);
        self::assertSame('/login/entrando', $this->destino($client));
    }

    private function contaPorEmail(?string $email = null): User
    {
        $user = $this->conta(false, $email);
        $this->ligarDuasEtapasPorEmail($user);

        return $user;
    }

    /** Volta no tempo o último envio guardado na sessão, para liberar o reenvio sem esperar. */
    private function envelhecerEnvio(KernelBrowser $client, int $segundos): void
    {
        $sessao = $client->getSession();
        $guardado = $sessao->get(CodigoPorEmail::SESSAO);
        $guardado['enviadoEm'] -= $segundos;
        $sessao->set(CodigoPorEmail::SESSAO, $guardado);
        $sessao->save();
    }

    private function outroCodigo(string $codigo): string
    {
        return str_pad((string) (((int) $codigo + 1) % 1000000), 6, '0', \STR_PAD_LEFT);
    }

    /** @param array<string, string> $campos */
    private function postarJson(KernelBrowser $client, string $rota, array $campos = []): void
    {
        $client->request('POST', $rota, $campos, [], [
            'HTTP_X_CSRF_TOKEN' => $this->token($client),
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        ]);
    }

    /** @return array<string, mixed> */
    private function json(KernelBrowser $client): array
    {
        $dados = json_decode((string) $client->getResponse()->getContent(), true);

        return \is_array($dados) ? $dados : [];
    }
}
