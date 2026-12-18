<?php

declare(strict_types=1);

namespace App\Tests\Auth\Cenario;

use App\Auth\Controller\SegundaEtapaController;
use App\Auth\DoisFatores\CodigosDeRecuperacao;
use App\Auth\DoisFatores\PendenciaDaSegundaEtapa;
use App\Auth\DoisFatores\SegredoDoUsuario;
use App\Auth\DoisFatores\Totp;
use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Montagem dos testes da verificação em duas etapas (spec duas-etapas): conta com senha e escritório, com ou sem a
 * verificação ligada, o código do aplicativo do instante, a entrada pelo formulário e o token CSRF da sessão.
 *
 * O cliente não reinicia o kernel entre os pedidos e o limitador ganha um armazenamento que sobrevive a eles: o pool
 * de teste (ArrayAdapter) é zerado a cada requisição.
 */
trait ContaComDuasEtapas
{
    private const SENHA = 'senha-forte-123';

    private string $segredo = '';
    /** @var list<string> */
    private array $recuperacao = [];

    private function cliente(): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();
        static::getContainer()->set('limiter.storage.dois_fatores_por_usuario', new InMemoryStorage());
        static::getContainer()->set('limiter.storage.dois_fatores_envio_por_hora', new InMemoryStorage());
        static::getContainer()->set('limiter.storage.dois_fatores_envio_por_dia', new InMemoryStorage());

        return $client;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function conta(bool $comDuasEtapas, ?string $email = null): User
    {
        $user = (new User())->setEmail($email ?? uniqid('duas_') . '@adv.com')->setFullName('Ana Souza')
            ->setRoles(['ROLE_USER'])->setIsActive(true);
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::SENHA));
        $tenant = (new Tenant())->setName('Escritório ' . uniqid());
        $this->em()->persist($user);
        $this->em()->persist($tenant);
        $this->em()->persist(new UserTenant($user, $tenant));
        $this->em()->flush();
        if ($comDuasEtapas) {
            $this->ligarDuasEtapas($user);
        }

        return $user;
    }

    /** Liga direto pela entidade, com um último passo antigo: o código do instante ainda vale. */
    private function ligarDuasEtapas(User $user): void
    {
        $container = static::getContainer();
        $this->segredo = $container->get(Totp::class)->novoSegredo();
        $codigos = $container->get(CodigosDeRecuperacao::class)->gerar($user);
        $this->recuperacao = $codigos['visiveis'];
        $user->iniciarDoisFatores($container->get(SegredoDoUsuario::class)->cifrar($user, $this->segredo));
        $user->ativarDoisFatores(intdiv(time(), 30) - 10, $codigos['resumos'], new \DateTimeImmutable('2026-12-01 10:00:00'));
        $this->em()->flush();
    }

    /** Liga na forma e-mail direto pela entidade (spec entrada-google-apple-codigo-por-email). */
    private function ligarDuasEtapasPorEmail(User $user): void
    {
        $codigos = static::getContainer()->get(CodigosDeRecuperacao::class)->gerar($user);
        $this->recuperacao = $codigos['visiveis'];
        $user->ativarDoisFatoresPorEmail($codigos['resumos'], new \DateTimeImmutable('2026-12-01 10:00:00'));
        $this->em()->flush();
    }

    /** O código de seis dígitos do último e-mail do pedido anterior; falha se não houve. */
    private function codigoDoEmail(): string
    {
        $mensagem = self::getMailerMessage();
        \assert($mensagem instanceof \Symfony\Component\Mime\Email);
        if (1 !== preg_match('/^(\d{6})$/m', (string) $mensagem->getTextBody(), $achado)) {
            throw new \LogicException('O e-mail não trouxe o código.');
        }

        return $achado[1];
    }

    /** Código do aplicativo; `$passos` desloca de 30 em 30 s (a janela aceita -1, 0 e +1). */
    private function codigo(int $passos = 0, ?string $segredo = null): string
    {
        return static::getContainer()->get(Totp::class)->codigoEm($segredo ?? $this->segredo, time() + $passos * 30);
    }

    /** Um código de seis dígitos que não bate com nenhum dos três passos aceitos. */
    private function codigoErrado(): string
    {
        $validos = [$this->codigo(-1), $this->codigo(), $this->codigo(1)];
        for ($n = 0; ; ++$n) {
            $tentativa = str_pad((string) $n, 6, '0', \STR_PAD_LEFT);
            if (!\in_array($tentativa, $validos, true)) {
                return $tentativa;
            }
        }
    }

    private function entrarComSenha(KernelBrowser $client, User $user, bool $manter = false): void
    {
        $form = $client->request('GET', '/login')->selectButton('Entrar')->form();
        $form['email'] = (string) $user->getEmail();
        $form['password'] = self::SENHA;
        if ($manter) {
            $form['_remember_me']->tick();
        }
        $client->submit($form);
    }

    /** Token CSRF da sessão do cliente (o da janela do código ou o 'ajax' das Configurações). */
    private function token(KernelBrowser $client, string $intencao = SegundaEtapaController::TOKEN): string
    {
        $sessao = $client->getSession();
        \assert(null !== $sessao);
        $requisicao = new Request();
        $requisicao->setSession($sessao);
        $pilha = static::getContainer()->get(RequestStack::class);
        $pilha->push($requisicao);
        try {
            $token = (string) static::getContainer()->get(CsrfTokenManagerInterface::class)->getToken($intencao);
            $sessao->save();

            return $token;
        } finally {
            $pilha->pop();
        }
    }

    /** @param array<string, string> $campos */
    private function enviarCodigo(KernelBrowser $client, array $campos, string $rota = '/login/segunda-etapa'): void
    {
        $client->request('POST', $rota, $campos + ['_token' => $this->token($client)]);
    }

    /** @return array<string, mixed>|null */
    private function pendencia(KernelBrowser $client): ?array
    {
        $valor = $client->getSession()?->get(PendenciaDaSegundaEtapa::SESSAO);

        return \is_array($valor) ? $valor : null;
    }

    private function destino(KernelBrowser $client): string
    {
        return (string) parse_url((string) $client->getResponse()->headers->get('Location'), \PHP_URL_PATH);
    }

    /** Logado: o /login manda a pessoa comum para dentro do sistema. */
    private function logado(KernelBrowser $client): bool
    {
        $client->request('GET', '/login');

        return $client->getResponse()->isRedirect();
    }

    private function series(User $user): int
    {
        return (int) static::getContainer()->get(Connection::class)
            ->fetchOne('SELECT COUNT(*) FROM rememberme_token WHERE username = ?', [$user->getEmail()]);
    }
}
