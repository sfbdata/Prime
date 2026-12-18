<?php

declare(strict_types=1);

namespace App\Tests\Profile\Functional;

use App\Auth\DoisFatores\CodigoPorEmail;
use App\Auth\DoisFatores\ForaDeOrdem;
use App\Auth\Enum\FormaDaSegundaEtapa;
use App\Auth\UseCase\AtivarDoisFatoresPorEmailUseCase;
use App\Auth\UseCase\DesativarDoisFatoresUseCase;
use App\Auth\UseCase\EnviarCodigoPorEmailUseCase;
use App\Auth\UseCase\GerarCodigosDeRecuperacaoUseCase;
use App\Entity\Auth\User;
use App\Profile\Controller\DuasEtapasDoPerfilController;
use App\Tests\Auth\Cenario\ContaComDuasEtapas;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * A forma e-mail nas Configurações (spec entrada-google-apple-codigo-por-email, "O que a pessoa vê"): ativar exige
 * provar que o e-mail chega; desativar e gerar códigos pedem o código do e-mail ou um de recuperação; o Master só usa
 * o aplicativo; a conta no aplicativo não troca o código dela por um de e-mail.
 */
#[CoversClass(DuasEtapasDoPerfilController::class)]
#[CoversClass(EnviarCodigoPorEmailUseCase::class)]
#[CoversClass(AtivarDoisFatoresPorEmailUseCase::class)]
#[CoversClass(DesativarDoisFatoresUseCase::class)]
#[CoversClass(GerarCodigosDeRecuperacaoUseCase::class)]
final class DuasEtapasPorEmailNoPerfilTest extends JusPrimeWebTestCase
{
    use ContaComDuasEtapas;

    private const ROTA = '/perfil/seguranca/duas-etapas';

    #[TestDox('Ativar pelo e-mail: o código vai ao e-mail da conta, o certo liga na forma e-mail e devolve 8 códigos')]
    public function testAtivarPeloEmail(): void
    {
        $client = $this->cliente();
        $user = $this->entrarSemVerificacao($client, manter: true);

        $envio = $this->postar($client, '/email/enviar', ['finalidade' => 'ativacao']);
        self::assertResponseIsSuccessful();
        self::assertSame(CodigoPorEmail::mascarar((string) $user->getEmail()), $envio['destino']);
        // O segundo do relógio pode virar entre o envio e o cálculo da espera: 59 também é certo.
        self::assertContains($envio['reenvioFalta'], [59, 60]);
        self::assertEmailCount(1);
        $codigo = $this->codigoDoEmail();
        self::assertFalse($this->recarregar($user)->temDoisFatores(), 'mandar o código não liga');

        $this->postar($client, '/email/confirmar', ['codigo' => str_pad((string) (((int) $codigo + 1) % 1000000), 6, '0', \STR_PAD_LEFT)]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Código incorreto ou já expirado. Use o último código enviado ao seu e-mail.', $this->json($client)['erro'] ?? null);

        $fim = $this->postar($client, '/email/confirmar', ['codigo' => $codigo]);
        self::assertResponseIsSuccessful();
        self::assertCount(8, $fim['codigosDeRecuperacao']);
        $ligado = $this->recarregar($user);
        self::assertTrue($ligado->temDoisFatores());
        self::assertSame(FormaDaSegundaEtapa::Email, $ligado->getFormaDaSegundaEtapa());
        self::assertNull($ligado->getDoisFatoresSegredo(), 'a forma e-mail não tem segredo de aplicativo');
        self::assertEmailCount(1);
        self::assertStringContainsString('um código enviado a este e-mail', (string) self::getMailerMessage()?->getHtmlBody());
        self::assertSame(0, $this->series($user), 'ativar corta o "Manter conectado"');
        self::assertTrue($this->logado($client), 'quem ativou segue conectado');

        $trilha = static::getContainer()->get(Connection::class)->fetchOne(
            "SELECT changes FROM audit_log WHERE action = 'df_ativou' AND entity_id = ?",
            [(string) $user->getId()],
        );
        self::assertStringContainsString('email', (string) $trilha);
        self::assertStringNotContainsString($codigo, (string) $trilha);
    }

    #[TestDox('O código de outra finalidade (o da confirmação) não ativa')]
    public function testCodigoDeOutraFinalidadeNaoAtiva(): void
    {
        $client = $this->cliente();
        $user = $this->entrarSemVerificacao($client);
        $this->postar($client, '/email/enviar', ['finalidade' => 'confirmacao']);
        self::assertResponseStatusCodeSame(409, 'sem a verificação ativa não há o que confirmar');
        self::assertEmailCount(0);

        $this->postar($client, '/email/enviar', ['finalidade' => 'ativacao']);
        $codigo = $this->codigoDoEmail();
        $sessao = $client->getSession();
        $guardado = $sessao->get(CodigoPorEmail::SESSAO);
        $guardado['finalidade'] = CodigoPorEmail::CONFIRMACAO;
        $sessao->set(CodigoPorEmail::SESSAO, $guardado);
        $sessao->save();

        $this->postar($client, '/email/confirmar', ['codigo' => $codigo]);
        self::assertResponseStatusCodeSame(422);
        self::assertFalse($this->recarregar($user)->temDoisFatores());
    }

    #[TestDox('Reenviar nas Configurações espera 60 segundos')]
    public function testReenvioEspera(): void
    {
        $client = $this->cliente();
        $this->entrarSemVerificacao($client);
        $this->postar($client, '/email/enviar', ['finalidade' => 'ativacao']);

        $resposta = $this->postar($client, '/email/enviar', ['finalidade' => 'ativacao']);
        self::assertResponseStatusCodeSame(429);
        self::assertGreaterThan(0, $resposta['reenvioFalta'] ?? 0);
        self::assertEmailCount(0);
    }

    #[TestDox('Desativar na forma e-mail pede o código do e-mail; a forma volta ao aplicativo')]
    public function testDesativarComOCodigoDoEmail(): void
    {
        $client = $this->cliente();
        $user = $this->entrarSemVerificacao($client);
        $this->ligarDuasEtapasPorEmail($this->recarregar($user));

        $this->postar($client, '/desativar', ['codigo' => '123456']);
        self::assertResponseStatusCodeSame(422, 'sem código enviado, nada confere');

        $this->postar($client, '/email/enviar', ['finalidade' => 'confirmacao']);
        self::assertResponseIsSuccessful();
        $codigo = $this->codigoDoEmail();
        self::assertStringContainsString('confirmar a mudança', (string) self::getMailerMessage()?->getHtmlBody());

        $this->postar($client, '/desativar', ['codigo' => $codigo]);
        self::assertResponseIsSuccessful();
        $desligado = $this->recarregar($user);
        self::assertFalse($desligado->temDoisFatores());
        self::assertSame(FormaDaSegundaEtapa::Aplicativo, $desligado->getFormaDaSegundaEtapa());
    }

    #[TestDox('Gerar códigos na forma e-mail: com o código do e-mail ou um de recuperação')]
    public function testGerarCodigosComOCodigoDoEmail(): void
    {
        $client = $this->cliente();
        $user = $this->entrarSemVerificacao($client);
        $this->ligarDuasEtapasPorEmail($this->recarregar($user));

        $this->postar($client, '/email/enviar', ['finalidade' => 'confirmacao']);
        $novos = $this->postar($client, '/codigos', ['codigo' => $this->codigoDoEmail()]);
        self::assertResponseIsSuccessful();
        self::assertCount(8, $novos['codigosDeRecuperacao']);

        $outra = $this->postar($client, '/codigos', ['recuperacao' => $novos['codigosDeRecuperacao'][0]]);
        self::assertResponseIsSuccessful();
        self::assertCount(8, $outra['codigosDeRecuperacao']);
    }

    #[TestDox('Conta no aplicativo não recebe código de confirmação por e-mail')]
    public function testContaNoAplicativoNaoPedeCodigoPorEmail(): void
    {
        $client = $this->cliente();
        $user = $this->entrarSemVerificacao($client);
        $this->ligarDuasEtapas($this->recarregar($user));

        $resposta = $this->postar($client, '/email/enviar', ['finalidade' => 'confirmacao']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('aplicativo', $resposta['estado']['forma'] ?? null);
        self::assertEmailCount(0);
        $this->postar($client, '/email/enviar', ['finalidade' => 'ativacao']);
        self::assertResponseStatusCodeSame(409, 'já ativa');
    }

    #[TestDox('O Master só usa o aplicativo: nem o código de ativação nem a ativação pelo e-mail')]
    public function testMasterSoNoAplicativo(): void
    {
        $this->cliente();
        $master = $this->conta(false);
        $master->setRoles(['ROLE_SUPER_ADMIN']);
        $this->em()->flush();
        $container = static::getContainer();

        foreach ([
            fn () => $container->get(EnviarCodigoPorEmailUseCase::class)->executar($master, CodigoPorEmail::ATIVACAO),
            fn () => $container->get(AtivarDoisFatoresPorEmailUseCase::class)->executar($master, '123456'),
        ] as $tentativa) {
            try {
                $tentativa();
                self::fail('o Master não pode usar a forma e-mail');
            } catch (ForaDeOrdem $e) {
                self::assertSame(ForaDeOrdem::SO_APLICATIVO, $e->motivo);
            }
        }
        self::assertFalse($this->recarregar($master)->temDoisFatores());
    }

    #[TestDox('O cartão mostra a forma e a escolha; o Master não vê a escolha')]
    public function testCartaoMostraAForma(): void
    {
        $client = $this->cliente();
        $user = $this->entrarSemVerificacao($client);
        $this->ligarDuasEtapasPorEmail($this->recarregar($user));

        $pagina = $client->request('GET', '/perfil');
        self::assertResponseIsSuccessful();
        $cartao = $pagina->filter('[data-df-cartao]');
        self::assertSame('email', $cartao->attr('data-forma'));
        self::assertSame('0', $cartao->attr('data-master'));
        self::assertSame('(código por e-mail)', $cartao->filter('[data-df-forma-nome]')->text());
        self::assertCount(2, $pagina->filter('#dfAtivar [data-df-passo="0"] [name="dfForma"]'));
        self::assertCount(1, $pagina->filter('#dfConfirmar p[data-2f-forma="email"]:not([hidden])'));
        self::assertSame('Códigos de recuperação disponíveis: 8. Cada um serve uma vez, para entrar sem o código do e-mail.', $cartao->filter('.bjcf-df-restam')->text());
        self::assertStringContainsString('sem o código do e-mail', $pagina->filter('#dfNovos .bj2f__guarde[data-df-forma="email"]:not([hidden])')->text());
        self::assertCount(1, $pagina->filter('#dfNovos .bj2f__guarde[data-df-forma="aplicativo"][hidden]'));
    }

    private function entrarSemVerificacao(KernelBrowser $client, bool $manter = false): User
    {
        $user = $this->conta(false);
        $this->entrarComSenha($client, $user, $manter);
        self::assertSame('/login/entrando', $this->destino($client));
        $this->marcarTermosAceitos($client);

        return $user;
    }

    /**
     * @param array<string, string> $corpo
     *
     * @return array<string, mixed>
     */
    private function postar(KernelBrowser $client, string $caminho, array $corpo = []): array
    {
        $client->request('POST', self::ROTA . $caminho, [], [], [
            'HTTP_X_CSRF_TOKEN' => $this->token($client, 'ajax'),
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'CONTENT_TYPE' => 'application/json',
        ], (string) json_encode($corpo));

        return $this->json($client);
    }

    /** @return array<string, mixed> */
    private function json(KernelBrowser $client): array
    {
        $dados = json_decode((string) $client->getResponse()->getContent(), true);

        return \is_array($dados) ? $dados : [];
    }

    private function recarregar(User $user): User
    {
        $this->em()->clear();
        $recarregado = $this->em()->find(User::class, $user->getId());
        \assert($recarregado instanceof User);

        return $recarregado;
    }
}
