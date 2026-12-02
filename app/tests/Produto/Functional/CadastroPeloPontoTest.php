<?php

declare(strict_types=1);

namespace App\Tests\Produto\Functional;

use App\Auth\Controller\CadastroController;
use App\Auth\Controller\CadastroPeloFacebookController;
use App\Auth\Controller\CadastroPeloGoogleController;
use App\Auth\Infra\FacebookLoginApi;
use App\Auth\Infra\GoogleLoginApi;
use App\Auth\Service\CadastroPeloFacebook;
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
 * Cadastro pelo Ponto (site ponto.bluejus.com.br, decisão do Samuel de 02/12): o mesmo caminho do Voto
 * (CadastroPeloVotoTest). O `?produto=ponto` fica na sessão; o escritório nasce com a contratação do Ponto, sem os
 * marcadores do Expediente e sem a liberação do Voto, e o login abre na tela do Ponto (ponto_index).
 */
#[CoversClass(CadastroController::class)]
#[CoversClass(CadastroPeloGoogleController::class)]
#[CoversClass(CadastroPeloFacebookController::class)]
#[CoversClass(ProdutoDoCadastro::class)]
#[CoversClass(CriarContaEEscritorioUseCase::class)]
#[CoversClass(ContratacaoDoCadastro::class)]
final class CadastroPeloPontoTest extends JusPrimeWebTestCase
{
    private GoogleLoginFalso $google;

    #[TestDox('GET /cadastro?produto=ponto guarda o Ponto na sessão e segue para o "Criar conta" como hoje')]
    public function testGuardaNaSessao(): void
    {
        $client = $this->cliente();

        $client->request('GET', '/cadastro?produto=ponto');

        self::assertResponseRedirects('/login?abrir=cadastro');
        self::assertSame('ponto', $this->naSessao($client));
    }

    #[TestDox('O "Criar conta" avisa que a conta nasce só com o Ponto e oferece a conta completa')]
    public function testAvisoNoCriarConta(): void
    {
        $client = $this->cliente();
        $client->request('GET', '/cadastro?produto=ponto');

        $crawler = $client->request('GET', '/login?abrir=cadastro');

        self::assertCount(1, $crawler->filter('.lg-md__passo[data-passo="cad"] > #lgCdProduto'));
        self::assertStringContainsString('BlueJus Ponto', $crawler->filter('#lgCdProduto')->text());
        self::assertSame('/cadastro?produto=completo', $crawler->filter('#lgCdProdutoCompleto')->attr('href'));
    }

    #[TestDox('?produto=completo tira o Ponto da sessão; voto depois de ponto troca o produto guardado')]
    public function testCompletoEVotoTrocamOPonto(): void
    {
        $client = $this->cliente();
        $client->request('GET', '/cadastro?produto=ponto');
        $client->request('GET', '/cadastro?produto=completo');
        self::assertNull($this->naSessao($client));

        $client->request('GET', '/cadastro?produto=ponto');
        $client->request('GET', '/cadastro?produto=voto');
        self::assertSame('voto', $this->naSessao($client));
    }

    #[TestDox('POST /cadastro/criar com o Ponto na sessão: contratação do Ponto (cadastro), sem marcadores, sem liberação do Voto; a chave sai da sessão')]
    public function testCriaPeloPonto(): void
    {
        $client = $this->cliente();
        $client->request('GET', '/cadastro?produto=ponto');
        $email = 'ponto_' . uniqid() . '@adv.com';

        $client->jsonRequest('POST', '/cadastro/criar', $this->campos($client) + ['email' => $email]);

        self::assertResponseIsSuccessful();
        [$user, $tenant] = $this->contaCriada($email);
        self::assertSame([['produto' => 'ponto', 'situacao' => 'ativa', 'origem' => 'cadastro', 'alterada_por_id' => $user->getId()]], $this->contratacoes($tenant));
        self::assertFalse($this->votoLiberado($tenant));
        self::assertSame(0, $this->marcadores($tenant));
        self::assertNull($this->naSessao($client), 'o produto vale para um cadastro só');
    }

    #[TestDox('Pelo Google com o Ponto na sessão: contratação do Ponto e o login leva à tela do Ponto (ponto_index)')]
    public function testGoogleComPonto(): void
    {
        $client = $this->cliente();
        $client->request('GET', '/cadastro?produto=ponto');
        $this->conectarGoogle($client);

        $client->jsonRequest('POST', '/cadastro/google/criar', $this->campos($client));

        self::assertResponseIsSuccessful();
        self::assertSame('/login/entrando?para=/ponto/', $this->destino($client));
        [$user, $tenant] = $this->contaCriada($this->google->email);
        self::assertSame([['produto' => 'ponto', 'situacao' => 'ativa', 'origem' => 'cadastro', 'alterada_por_id' => $user->getId()]], $this->contratacoes($tenant));
        self::assertFalse($this->votoLiberado($tenant));
        self::assertSame(0, $this->marcadores($tenant));

        // O véu aceita o Ponto como destino (DestinoPosLogin::PAGINAS).
        $crawler = $client->request('GET', $this->destino($client));
        self::assertSame('"\/ponto\/"', $crawler->filter('[data-destino]')->attr('data-destino'));
    }

    #[TestDox('Pelo Facebook com o Ponto na sessão: contratação do Ponto, sem marcadores e sem liberação do Voto; a chave sai da sessão')]
    public function testFacebookComPonto(): void
    {
        $client = $this->cliente();
        $client->request('GET', '/cadastro?produto=ponto');
        $sessao = $client->getRequest()->getSession();
        $sessao->set(CadastroPeloFacebook::CHAVE_SESSAO, ['id' => 'fb-ponto-' . uniqid(), 'nome' => 'Ana Ponto', 'email' => null, 'em' => time()]);
        $sessao->save();
        $email = 'fb_ponto_' . uniqid() . '@adv.com';

        $client->jsonRequest('POST', '/cadastro/facebook/criar', $this->campos($client) + ['email' => $email]);

        self::assertResponseIsSuccessful();
        [$user, $tenant] = $this->contaCriada($email);
        self::assertSame([['produto' => 'ponto', 'situacao' => 'ativa', 'origem' => 'cadastro', 'alterada_por_id' => $user->getId()]], $this->contratacoes($tenant));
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
        return ['nome' => 'Ana Ponto Souza', 'escritorio' => 'Clínica ' . uniqid(), 'genero' => 'feminino', 'aceite' => true, '_token' => $this->token($client)];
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
        $this->google->email = 'ponto_' . uniqid() . '@gmail.com';
        $this->google->sub = 'sub-ponto-' . uniqid();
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
