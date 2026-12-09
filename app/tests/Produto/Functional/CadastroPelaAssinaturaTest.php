<?php

declare(strict_types=1);

namespace App\Tests\Produto\Functional;

use App\Auth\Controller\CadastroController;
use App\Auth\Controller\CadastroPeloFacebookController;
use App\Auth\Controller\CadastroPeloGoogleController;
use App\Auth\Infra\FacebookLoginApi;
use App\Auth\Infra\GoogleLoginApi;
use App\Auth\Service\CadastroPeloFacebook;
use App\Auth\Service\DestinoPosLogin;
use App\Auth\Service\ProdutoDoCadastro;
use App\Auth\UseCase\CriarContaEEscritorioUseCase;
use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Produto\Service\ContratacaoDoCadastro;
use App\Tests\Auth\FacebookLoginFalso;
use App\Tests\Auth\GoogleLoginFalso;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Cadastro pela Assinatura (site assinatura.bluejus.com.br, pedido de 09/12): o mesmo caminho do Ponto
 * (CadastroPeloPontoTest). O `?produto=assinatura` fica na sessão; o escritório nasce com a contratação da Assinatura,
 * sem os marcadores do Expediente e sem a liberação do Voto, e o login abre na tela da Assinatura
 * (assinatura_eletronica_index).
 */
#[CoversClass(CadastroController::class)]
#[CoversClass(CadastroPeloGoogleController::class)]
#[CoversClass(CadastroPeloFacebookController::class)]
#[CoversClass(ProdutoDoCadastro::class)]
#[CoversClass(CriarContaEEscritorioUseCase::class)]
#[CoversClass(ContratacaoDoCadastro::class)]
#[CoversClass(DestinoPosLogin::class)]
final class CadastroPelaAssinaturaTest extends JusPrimeWebTestCase
{
    private GoogleLoginFalso $google;

    #[TestDox('GET /cadastro?produto=assinatura guarda a Assinatura na sessão e segue para o "Criar conta" como hoje')]
    public function testGuardaNaSessao(): void
    {
        $client = $this->cliente();

        $client->request('GET', '/cadastro?produto=assinatura');

        self::assertResponseRedirects('/login?abrir=cadastro');
        self::assertSame('assinatura', $this->naSessao($client));
    }

    #[TestDox('O "Criar conta" avisa que a conta nasce só com a Assinatura e oferece a conta completa')]
    public function testAvisoNoCriarConta(): void
    {
        $client = $this->cliente();
        $client->request('GET', '/cadastro?produto=assinatura');

        $crawler = $client->request('GET', '/login?abrir=cadastro');

        self::assertCount(1, $crawler->filter('.lg-md__passo[data-passo="cad"] > #lgCdProduto'));
        self::assertStringContainsString('BlueJus Assinatura', $crawler->filter('#lgCdProduto')->text());
        self::assertSame('/cadastro?produto=completo', $crawler->filter('#lgCdProdutoCompleto')->attr('href'));
    }

    #[TestDox('?produto=completo tira a Assinatura da sessão; ponto depois de assinatura troca o produto guardado')]
    public function testCompletoEPontoTrocamAAssinatura(): void
    {
        $client = $this->cliente();
        $client->request('GET', '/cadastro?produto=assinatura');
        $client->request('GET', '/cadastro?produto=completo');
        self::assertNull($this->naSessao($client));

        $client->request('GET', '/cadastro?produto=assinatura');
        $client->request('GET', '/cadastro?produto=ponto');
        self::assertSame('ponto', $this->naSessao($client));
    }

    #[TestDox('POST /cadastro/criar com a Assinatura na sessão: contratação da Assinatura (cadastro), sem marcadores, sem liberação do Voto; a chave sai da sessão')]
    public function testCriaPelaAssinatura(): void
    {
        $client = $this->cliente();
        $client->request('GET', '/cadastro?produto=assinatura');
        $email = 'assinatura_' . uniqid() . '@adv.com';

        $client->jsonRequest('POST', '/cadastro/criar', $this->campos($client) + ['email' => $email]);

        self::assertResponseIsSuccessful();
        [$user, $tenant] = $this->contaCriada($email);
        self::assertSame([['produto' => 'assinatura', 'situacao' => 'ativa', 'origem' => 'cadastro', 'alterada_por_id' => $user->getId()]], $this->contratacoes($tenant));
        self::assertFalse($this->votoLiberado($tenant));
        self::assertSame(0, $this->marcadores($tenant));
        self::assertNull($this->naSessao($client), 'o produto vale para um cadastro só');
    }

    #[TestDox('Pelo Google com a Assinatura na sessão: contratação da Assinatura e o login leva à tela da Assinatura')]
    public function testGoogleComAssinatura(): void
    {
        $client = $this->cliente();
        $client->request('GET', '/cadastro?produto=assinatura');
        $this->conectarGoogle($client);

        $client->jsonRequest('POST', '/cadastro/google/criar', $this->campos($client));

        self::assertResponseIsSuccessful();
        self::assertSame('/login/entrando?para=/assinatura', $this->destino($client));
        [$user, $tenant] = $this->contaCriada($this->google->email);
        self::assertSame([['produto' => 'assinatura', 'situacao' => 'ativa', 'origem' => 'cadastro', 'alterada_por_id' => $user->getId()]], $this->contratacoes($tenant));
        self::assertFalse($this->votoLiberado($tenant));
        self::assertSame(0, $this->marcadores($tenant));

        // O véu aceita a Assinatura como destino (DestinoPosLogin::PAGINAS).
        $crawler = $client->request('GET', $this->destino($client));
        self::assertSame('"\/assinatura"', $crawler->filter('[data-destino]')->attr('data-destino'));
    }

    #[TestDox('Pelo Facebook com a Assinatura na sessão: contratação da Assinatura, sem marcadores e sem liberação do Voto; a chave sai da sessão')]
    public function testFacebookComAssinatura(): void
    {
        $client = $this->cliente();
        $client->request('GET', '/cadastro?produto=assinatura');
        $sessao = $client->getRequest()->getSession();
        $sessao->set(CadastroPeloFacebook::CHAVE_SESSAO, ['id' => 'fb-assinatura-' . uniqid(), 'nome' => 'Ana Assinatura', 'email' => null, 'em' => time()]);
        $sessao->save();
        $email = 'fb_assinatura_' . uniqid() . '@adv.com';

        $client->jsonRequest('POST', '/cadastro/facebook/criar', $this->campos($client) + ['email' => $email]);

        self::assertResponseIsSuccessful();
        [$user, $tenant] = $this->contaCriada($email);
        self::assertSame([['produto' => 'assinatura', 'situacao' => 'ativa', 'origem' => 'cadastro', 'alterada_por_id' => $user->getId()]], $this->contratacoes($tenant));
        self::assertFalse($this->votoLiberado($tenant));
        self::assertSame(0, $this->marcadores($tenant));
        self::assertNull($this->naSessao($client));
    }

    private function naSessao(KernelBrowser $client): mixed
    {
        return $client->getRequest()->getSession()->get(ProdutoDoCadastro::CHAVE_SESSAO);
    }

    /** @return array<string, mixed> */
    private function campos(KernelBrowser $client): array
    {
        return ['nome' => 'Ana Assinatura Souza', 'escritorio' => 'Escritório ' . uniqid(), 'genero' => 'feminino', 'aceite' => true, '_token' => $this->token($client)];
    }

    private function token(KernelBrowser $client): string
    {
        return (string) $client->request('GET', '/login')->filter('#lgRaiz')->attr('data-token-cadastro');
    }

    private function destino(KernelBrowser $client): string
    {
        $json = json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return (string) $json['destino'];
    }

    /** @return array{User, Tenant} */
    private function contaCriada(string $email): array
    {
        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user);
        $vinculo = $this->em()->getRepository(UserTenant::class)->findOneBy(['user' => $user]);
        self::assertInstanceOf(UserTenant::class, $vinculo);

        return [$user, $vinculo->getTenant()];
    }

    /** @return list<array<string, mixed>> */
    private function contratacoes(Tenant $tenant): array
    {
        return $this->conexao()->fetchAllAssociative('SELECT produto, situacao, origem, alterada_por_id FROM contratacao WHERE tenant_id = ? ORDER BY id', [$tenant->getId()]);
    }

    private function votoLiberado(Tenant $tenant): bool
    {
        return (bool) $this->conexao()->fetchOne('SELECT liberado FROM voto.liberacao WHERE tenant_id = ?', [$tenant->getId()]);
    }

    private function marcadores(Tenant $tenant): int
    {
        return (int) $this->conexao()->fetchOne('SELECT COUNT(*) FROM marcador WHERE tenant_id = ?', [$tenant->getId()]);
    }

    /** Volta do Google com um e-mail sem conta: a identidade fica na sessão (molde: CadastroPeloGoogleTest). */
    private function conectarGoogle(KernelBrowser $client): void
    {
        $client->request('GET', '/login/google');
        parse_str((string) parse_url((string) $client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $q);
        $this->google->nonce = $q['nonce'];
        $client->request('GET', '/login/google/callback?code=abc&state=' . $q['state']);
        $this->google->nonce = null;
        self::assertResponseRedirects('/login?abrir=cadastro');
    }

    private function cliente(): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();
        $this->google = new GoogleLoginFalso();
        $this->google->email = 'assinatura_' . uniqid() . '@gmail.com';
        $this->google->sub = 'sub-assinatura-' . uniqid();
        static::getContainer()->set(GoogleLoginApi::class, $this->google->api());
        static::getContainer()->set(FacebookLoginApi::class, (new FacebookLoginFalso())->api());

        return $client;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function conexao(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }
}
