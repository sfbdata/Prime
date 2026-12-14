<?php

declare(strict_types=1);

namespace App\Tests\Security\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\ServiceDesk\Chamado;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Security\ContaDaPaginaListener;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;

/**
 * A aba que ficou aberta na conta 1 não grava em nome da conta 2 (spec protecao-das-abas-na-troca-de-conta). O
 * formulário do Symfony usa o token `submit`, que vale pela origem: sem a conta da página ele passava.
 */
#[CoversClass(ContaDaPaginaListener::class)]
final class ContaDaPaginaTest extends JusPrimeWebTestCase
{
    private KernelBrowser $client;
    private Tenant $escritorio;
    private User $primeira;
    private User $segunda;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $this->escritorio = (new Tenant())->setName('Escritório das abas ' . uniqid());
        $em->persist($this->escritorio);
        $this->primeira = $this->criarUsuario('Primeira Conta');
        $this->segunda = $this->criarUsuario('Segunda Conta');
        $em->flush();
    }

    #[TestDox('O formulário aberto na conta 1 não grava depois que a conta 2 entrou: 409 com o aviso')]
    public function testFormularioDaContaAnteriorERecusado(): void
    {
        $pagina = $this->abrirFormulario($this->primeira);
        $this->logarComTenant($this->client, $this->segunda, $this->escritorio);

        $this->enviarComoONavegador($pagina);

        self::assertCount(0, $this->chamados(), 'nada pode ser gravado em nome da conta 2');
        self::assertResponseStatusCodeSame(409);
        self::assertSelectorTextContains('h1', 'Você trocou de conta');
        self::assertSelectorExists('main > a.bj-recurso-preparo-voltar');
    }

    #[TestDox('O formulário da própria conta grava como sempre')]
    public function testFormularioDaMesmaContaGrava(): void
    {
        $this->enviarComoONavegador($this->abrirFormulario($this->primeira));

        self::assertResponseRedirects();
        self::assertCount(1, $this->chamados());
        self::assertSame($this->primeira->getId(), $this->chamados()[0]->getSolicitante()?->getId());
    }

    #[TestDox('Aba aberta antes da publicação, sem a conta da página, continua passando')]
    public function testSemAContaDaPaginaPassa(): void
    {
        $pagina = $this->abrirFormulario($this->primeira);

        $this->client->submit($this->preencher($pagina));

        self::assertResponseRedirects();
        self::assertCount(1, $this->chamados());
    }

    #[TestDox('Pedido de dados da conta anterior: 409 em JSON, com o cabeçalho que o script da página lê')]
    public function testPedidoDeDadosDaContaAnterior(): void
    {
        $this->logarComTenant($this->client, $this->segunda, $this->escritorio);

        $this->pedirDados((string) $this->primeira->getId());

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('X-Conta-Trocada', '1');
        $corpo = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('conta_trocada', $corpo['codigo']);
        self::assertStringContainsString('trocou de conta', $corpo['erro']);
        foreach (['mensagem', 'message', 'error'] as $nome) {
            self::assertSame($corpo['erro'], $corpo[$nome], 'cada tela lê a mensagem por um nome');
        }
    }

    #[TestDox('Pedido de dados da própria conta não é recusado')]
    public function testPedidoDeDadosDaMesmaConta(): void
    {
        $this->logarComTenant($this->client, $this->segunda, $this->escritorio);

        $this->pedirDados((string) $this->segunda->getId());

        self::assertFalse($this->client->getResponse()->headers->has('X-Conta-Trocada'));
        self::assertNotSame(409, $this->client->getResponse()->getStatusCode());
    }

    #[TestDox('Rota pública (consentimento de cookies) não confere a conta da página')]
    public function testRotaPublicaFicaDeFora(): void
    {
        $this->logarComTenant($this->client, $this->segunda, $this->escritorio);

        $this->client->request('POST', '/cookies/consentimento', [], [], ['HTTP_X_CONTA_DA_PAGINA' => (string) $this->primeira->getId()]);

        self::assertFalse($this->client->getResponse()->headers->has('X-Conta-Trocada'));
    }

    #[TestDox('Sem ninguém na sessão, quem responde é a entrada de sempre, não o aviso')]
    public function testSemUsuarioNaSessao(): void
    {
        $this->pedirDados((string) $this->primeira->getId());

        self::assertResponseStatusCodeSame(401);
        self::assertFalse($this->client->getResponse()->headers->has('X-Conta-Trocada'));
    }

    #[TestDox('A tela de aceite dos Termos também diz de qual conta é: a conta 2 não aceita pela tela da conta 1')]
    public function testAceiteDosTermosDaContaAnterior(): void
    {
        $this->client->loginUser($this->primeira);
        $pagina = $this->client->request('GET', '/termos/aceitar');
        self::assertSame((string) $this->primeira->getId(), $this->contaDa($pagina));
        $this->client->loginUser($this->segunda);

        $this->client->request('POST', '/termos/aceitar', ['aceito' => '1', '_conta_da_pagina' => $this->contaDa($pagina)]);

        self::assertResponseStatusCodeSame(409);
    }

    /** Layout de dentro sem o parcial deixa as abas dele sem proteção, em silêncio. */
    #[TestDox('O layout põe a conta da página no <head>')]
    #[DataProvider('layoutsDeDentro')]
    public function testLayoutDizDeQualContaE(string $layout): void
    {
        $html = (string) file_get_contents(dirname(__DIR__, 3) . '/templates/' . $layout);
        $cabeca = substr($html, 0, (int) strpos($html, '</head>'));

        self::assertStringContainsString("{% include '_partials/_conta_da_pagina.html.twig' %}", $cabeca);
    }

    /** @return iterable<string, array{string}> */
    public static function layoutsDeDentro(): iterable
    {
        yield 'telas do sistema' => ['base.html.twig'];
        yield 'peticionar' => ['layout_peticionar.html.twig'];
        yield 'Chat I.A.' => ['chat_ia/pagina.html.twig'];
        yield 'aceite dos Termos' => ['termo/aceite.html.twig'];
        yield 'conector de I.A.' => ['recurso/_layout_simples.html.twig'];
        yield 'telão do Voto' => ['voto/assembleia/telao.html.twig'];
    }

    private function abrirFormulario(User $conta): Crawler
    {
        $this->logarComTenant($this->client, $conta, $this->escritorio);
        $pagina = $this->client->request('GET', '/servicedesk/novo');
        self::assertResponseIsSuccessful();

        return $pagina;
    }

    /** O que o `conta-da-pagina.js` faz no envio: põe no corpo a conta que a própria página trouxe. */
    private function enviarComoONavegador(Crawler $pagina): void
    {
        $form = $this->preencher($pagina);
        $this->client->request('POST', $form->getUri(), $form->getPhpValues() + ['_conta_da_pagina' => $this->contaDa($pagina)]);
    }

    private function preencher(Crawler $pagina): Form
    {
        return $pagina->selectButton('Abrir Chamado')->form([
            'chamado[titulo]'     => 'Escrito na conta 1',
            'chamado[descricao]'  => 'Texto da aba antiga',
            'chamado[categoria]'  => Chamado::CATEGORIA_SOFTWARE,
            'chamado[prioridade]' => Chamado::PRIORIDADE_MEDIA,
        ]);
    }

    private function contaDa(Crawler $pagina): string
    {
        $marca = $pagina->filter('head > meta[name="conta-da-pagina"]');

        return $marca->count() === 1 ? (string) $marca->attr('content') : '';
    }

    private function pedirDados(string $conta): void
    {
        $this->client->request('POST', '/perfil/idioma', [], [], [
            'HTTP_X_CONTA_DA_PAGINA' => $conta,
            'HTTP_X_REQUESTED_WITH'  => 'XMLHttpRequest',
            'CONTENT_TYPE'           => 'application/json',
        ], '{}');
    }

    /** @return list<Chamado> */
    private function chamados(): array
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em->getRepository(Chamado::class)->findBy(['titulo' => 'Escrito na conta 1']);
    }

    private function criarUsuario(string $nome): User
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = (new User())
            ->setEmail('abas_' . uniqid('', true) . '@test.com')
            ->setFullName($nome)
            ->setPassword('sem-login-por-senha')
            ->setRoles(['ROLE_USER'])
            ->setIsActive(true);
        $em->persist($user);
        // Papel de sistema: gestor do escritório, com acesso ao módulo.
        $papel = (new TenantRole())->setTenant($this->escritorio)->setName('Administrador ' . uniqid())->setIsSystem(true);
        $em->persist($papel);
        $em->persist((new UserTenant($user, $this->escritorio))->setTenantRole($papel));

        return $user;
    }
}
