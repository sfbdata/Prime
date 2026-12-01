<?php

declare(strict_types=1);

namespace App\Tests\Auth\Functional;

use App\Auth\Controller\CadastroController;
use App\Auth\Service\ConversaoDoCadastro;
use App\Master\Entity\ConfiguracaoGlobal;
use App\Master\Service\CatalogoDeConfiguracoes;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Conversão do Google Ads no cadastro por e-mail vindo das vagas (spec cookies-google-ads-m6-2, §4). */
#[CoversClass(CadastroController::class)]
#[CoversClass(ConversaoDoCadastro::class)]
final class ConversaoDoCadastroTest extends JusPrimeWebTestCase
{
    private const CSRF = 'token-de-teste-da-conversao';

    private function configurar(string $id, string $rotulo): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $linha = $em->find(ConfiguracaoGlobal::class, ConfiguracaoGlobal::ID_UNICO) ?? new ConfiguracaoGlobal();
        $linha->definirValores([
            CatalogoDeConfiguracoes::CAMPO_GOOGLE_ADS_ID => $id,
            CatalogoDeConfiguracoes::CAMPO_GOOGLE_ADS_ROTULO => $rotulo,
        ] + $linha->getValores(), null, new \DateTimeImmutable());
        $em->persist($linha);
        $em->flush();
    }

    /** @return array<string, mixed> */
    private function cadastrar(KernelBrowser $client, ?string $email = null): array
    {
        $client->jsonRequest('POST', '/cadastro/criar', [
            'nome' => 'Ana Souza', 'escritorio' => 'Souza Advogados ' . uniqid(), 'email' => $email ?? 'ana_' . uniqid() . '@adv.com',
            'genero' => 'feminino', 'aceite' => true, '_token' => self::CSRF,
        ]);
        self::assertResponseIsSuccessful();

        return json_decode((string) $client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** O token do CSRF entra na sessão antes da primeira requisição (como o `csrf_token()` da tela faria). */
    private function abrir(KernelBrowser $client, string $url): void
    {
        $sessao = $client->getSession();
        $sessao->set('_csrf/cadastro_criar', self::CSRF);
        $sessao->save();
        $client->request('GET', $url);
    }

    #[TestDox('GET /cadastro?origem=link&vagas=geral grava a marca; sem os dois parâmetros não grava')]
    public function testMarcaDaOrigem(): void
    {
        $client = static::createClient();
        $client->request('GET', '/cadastro?origem=link');
        self::assertNull($client->getRequest()->getSession()->get(ConversaoDoCadastro::CHAVE_SESSAO));

        $client->request('GET', '/cadastro?origem=link&vagas=geral');
        self::assertResponseRedirects();
        self::assertSame('vagas', $client->getRequest()->getSession()->get(ConversaoDoCadastro::CHAVE_SESSAO));
    }

    #[TestDox('sem origem das vagas: nenhuma chave conversao, mesmo com ID e rótulo')]
    public function testSemOrigem(): void
    {
        $client = static::createClient();
        $this->configurar('AW-123456789', 'AbC-d_1');
        $this->abrir($client, '/cadastro');

        self::assertArrayNotHasKey('conversao', $this->cadastrar($client));
    }

    #[DataProvider('semConfiguracao')]
    #[TestDox('com origem mas sem ID ou sem rótulo: nenhuma chave conversao')]
    public function testSemConfiguracao(string $id, string $rotulo): void
    {
        $client = static::createClient();
        $this->configurar($id, $rotulo);
        $this->abrir($client, '/cadastro?origem=link&vagas=geral');

        self::assertArrayNotHasKey('conversao', $this->cadastrar($client));
    }

    /** @return iterable<string, array{string, string}> */
    public static function semConfiguracao(): iterable
    {
        yield 'nada configurado' => ['', ''];
        yield 'ID sem rótulo' => ['AW-123456789', ''];
        yield 'rótulo sem ID' => ['', 'AbC-d_1'];
    }

    #[TestDox('com origem, ID e rótulo: devolve o send_to na primeira criação e nunca mais')]
    public function testConverteUmaVez(): void
    {
        $client = static::createClient();
        $this->configurar('AW-123456789', 'AbC-d_1');
        $this->abrir($client, '/cadastro?origem=link&vagas=geral');

        self::assertSame('AW-123456789/AbC-d_1', $this->cadastrar($client)['conversao'] ?? null);
        self::assertNull($client->getRequest()->getSession()->get(ConversaoDoCadastro::CHAVE_SESSAO));
        $this->abrir($client, '/cadastro');
        self::assertArrayNotHasKey('conversao', $this->cadastrar($client));
    }

    #[TestDox('e-mail que já tem conta: resposta neutra, sem conversao, e a marca da origem continua na sessão')]
    public function testEmailExistenteNaoConverte(): void
    {
        $client = static::createClient();
        $this->configurar('AW-123456789', 'AbC-d_1');
        $email = 'ana_' . uniqid() . '@adv.com';
        $this->abrir($client, '/cadastro?origem=link&vagas=geral');
        self::assertArrayHasKey('conversao', $this->cadastrar($client, $email));

        $this->abrir($client, '/cadastro?origem=link&vagas=geral');
        $resposta = $this->cadastrar($client, $email);
        self::assertSame(['ok' => true, 'confirmar' => true], array_intersect_key($resposta, ['ok' => 1, 'confirmar' => 1]));
        self::assertArrayNotHasKey('conversao', $resposta);
        self::assertSame('vagas', $client->getRequest()->getSession()->get(ConversaoDoCadastro::CHAVE_SESSAO));
    }
}
