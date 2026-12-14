<?php

declare(strict_types=1);

namespace App\Tests\Produto\Functional;

use App\Central\Entity\Conversa;
use App\Central\Entity\Mensagem;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Produto\Entity\ModuloDoEscritorio;
use App\Produto\Enum\Produto;
use App\Produto\EventListener\BloqueioDeModuloDesligado;
use App\Produto\Service\CatalogoDeModulos;
use App\Produto\Service\ModulosDoEscritorio;
use App\Produto\Twig\ModulosExtension;
use App\Produto\UseCase\AlterarModulosDoEscritorioUseCase;
use App\Tests\Functional\JusPrimeWebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\RouterInterface;

/**
 * Módulos do escritório (Configurações, spec configuracoes-m8-secoes-e-finblue §3): o primário e o Master ligam e
 * desligam; o desligado some do menu lateral, da barra do topo e tem a rota bloqueada (403); a lista mostra só o que
 * o escritório tem; "Restaurar padrão" do primário religa todos; rota pública e o Master passam.
 */
#[CoversClass(AlterarModulosDoEscritorioUseCase::class)]
#[CoversClass(ModulosDoEscritorio::class)]
#[CoversClass(BloqueioDeModuloDesligado::class)]
#[CoversClass(ModulosExtension::class)]
#[CoversClass(ModuloDoEscritorio::class)]
final class ModulosDoEscritorioTest extends JusPrimeWebTestCase
{
    use ComEscritoriosPorProduto;

    private const MODAL = 'body #bjcf-ov > .bjcf-caixa';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    #[TestDox('primário desliga a Agenda: grava quem e quando; some do menu lateral e da barra do topo; a rota dá 403 com a página do desenho e com JSON')]
    public function testPrimarioDesligaOModulo(): void
    {
        $tenant = $this->escritorio();
        $primario = $this->primario($tenant);
        $antes = $this->abrir($primario, $tenant);
        self::assertCount(1, $antes->filter('[data-modulo="agenda"]'), 'antes: a Agenda está no menu lateral');
        self::assertCount(1, $antes->filter('nav .navtop-subnav > a[data-atalho="agenda"]:not([hidden])'));

        $this->postar($antes, '{"modulo":"agenda","ligado":false}');
        self::assertResponseIsSuccessful();
        self::assertSame(['ok' => true, 'desligados' => ['agenda']], $this->resposta());
        $linha = $this->linha($tenant, 'agenda');
        self::assertNotNull($linha);
        self::assertFalse($linha->estaLigado());
        self::assertSame($primario->getId(), $linha->getAlteradoPor()?->getId());

        $depois = $this->abrir($primario, $tenant);
        self::assertCount(0, $depois->filter('[data-modulo="agenda"]'), 'some do menu lateral');
        self::assertCount(0, $depois->filter('nav .navtop-subnav > a[data-atalho="agenda"]'), 'some da barra do topo');
        self::assertCount(1, $antes->filter('#bjLembretes'));
        self::assertCount(0, $depois->filter('#bjLembretes'), 'o aviso de lembretes da Agenda não é montado (as rotas dele estão bloqueadas)');
        self::assertSame('false', $depois->filter(self::MODAL . ' [data-bjcf-mods] > button.bjcf-mod[data-mod="agenda"]')->attr('aria-checked'));
        self::assertSame('Desativado', trim($depois->filter(self::MODAL . ' button.bjcf-mod[data-mod="agenda"] > .bjcf-mod-estado')->text()));

        $pagina = $this->client->request('GET', '/agenda');
        self::assertResponseStatusCodeSame(403);
        self::assertSame('Agenda desativado', trim($pagina->filter('h1, h2, .bj-recurso-preparo-titulo')->first()->text()));

        $this->client->request('GET', '/agenda', [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
        self::assertStringStartsWith('Agenda desativado.', (string) ($this->resposta()['erro'] ?? ''));
    }

    #[TestDox('quem não é o primário: vê a lista travada, não altera (403) e também não abre o módulo desligado')]
    public function testSecundarioNaoAltera(): void
    {
        $tenant = $this->escritorio();
        $primario = $this->primario($tenant);
        $comum = $this->pessoa(['ROLE_USER'], false, $tenant);

        $tela = $this->abrir($comum, $tenant);
        $secao = $tela->filter(self::MODAL . ' > .bjcf-grade > .bjcf-painel > [data-bjcf-pagina="escritorio"] > .bjcf-sec[data-bjcf-sec="modulos"]');
        self::assertCount(1, $secao);
        self::assertSame('Definido pelo usuário primário do escritório. Você pode ver o que está ativo, mas não alterar.', trim($secao->filter('.bjcf-sec > .bjcf-texto-modulos')->text()));
        self::assertCount(1, $secao->filter('.bjcf-texto-modulos > i.bi-lock'));
        $botoes = $secao->filter('.bjcf-sec > [data-bjcf-mods] > button.bjcf-mod');
        self::assertGreaterThan(0, $botoes->count());
        self::assertCount($botoes->count(), $secao->filter('button.bjcf-mod[disabled]'), 'todos travados');
        self::assertNull($tela->filter('#bjcf-ov')->attr('data-pode-modulos'));

        $this->postar($tela, '{"modulo":"agenda","ligado":false}');
        self::assertResponseStatusCodeSame(403);
        self::assertSame('Só o usuário primário do escritório altera os módulos.', $this->resposta()['erro'] ?? null);
        self::assertNull($this->linha($tenant, 'agenda'));

        $this->postar($this->abrir($primario, $tenant), '{"modulo":"push","ligado":false}');
        self::assertResponseIsSuccessful();
        $this->abrir($comum, $tenant);
        $this->client->request('GET', '/push-processual');
        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('primário vê o texto do desenho e os interruptores ligados; só os módulos que o escritório tem aparecem')]
    public function testListaDoPrimario(): void
    {
        $tenant = $this->escritorio();
        $tela = $this->abrir($this->primario($tenant), $tenant);
        $secao = $tela->filter(self::MODAL . ' > .bjcf-grade > .bjcf-painel > [data-bjcf-pagina="escritorio"] > .bjcf-sec[data-bjcf-sec="modulos"]');
        self::assertSame('MÓDULOS DO ESCRITÓRIO', trim($secao->filter('.bjcf-sec > .bjcf-t')->text()));
        self::assertStringStartsWith('Você é o usuário primário: o que desativar aqui vale para o escritório inteiro.', trim($secao->filter('.bjcf-sec > .bjcf-texto-modulos')->text()));
        self::assertNotNull($tela->filter('#bjcf-ov')->attr('data-pode-modulos'));
        $chaves = $secao->filter('[data-bjcf-mods] > button.bjcf-mod')->each(static fn (Crawler $b): string => (string) $b->attr('data-mod'));
        self::assertSame(array_values(array_intersect(CatalogoDeModulos::chaves(), $chaves)), $chaves, 'ordem do desenho');
        self::assertContains('agenda', $chaves);
        self::assertCount(0, $secao->filter('button.bjcf-mod[disabled]'));
        self::assertCount(count($chaves), $secao->filter('button.bjcf-mod[aria-checked="true"] > .bjcf-mod-chave > span'));
        self::assertSame('Agenda', trim($secao->filter('button.bjcf-mod[data-mod="agenda"] > .bjcf-mod-nome')->text()));
    }

    #[TestDox('escritório só com o Ponto (chave em bloqueio): a lista não traz a Agenda e ligar ou desligar a Agenda dá 422')]
    public function testSoOQueOEscritorioTem(): void
    {
        $this->client->disableReboot();
        $this->modo('bloqueio');
        $tenant = $this->escritorio(Produto::Ponto);
        $tela = $this->abrir($this->primario($tenant), $tenant);
        $chaves = $tela->filter(self::MODAL . ' [data-bjcf-mods] > button.bjcf-mod')->each(static fn (Crawler $b): string => (string) $b->attr('data-mod'));
        self::assertNotContains('agenda', $chaves);
        self::assertNotContains('demandas', $chaves);

        $this->postar($tela, '{"modulo":"agenda","ligado":false}');
        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->linha($tenant, 'agenda'));
    }

    #[TestDox('menu lateral das Configurações: a aba sem nenhuma seção para a pessoa não aparece; Conta e segurança fica sempre, aberta')]
    public function testAbaSemSecaoNaoAparece(): void
    {
        $this->client->disableReboot();
        $this->modo('bloqueio');
        $tenant = $this->escritorio(Produto::Ponto);
        self::assertSame(['conta', 'visual', 'escritorio', 'ajuda'], $this->abas($this->abrir($this->primario($tenant), $tenant)), 'sem o Expediente não há Minha tela');
    }

    #[TestDox('Master sem escritório: sem a aba Escritório, e Conta e segurança continua lá')]
    public function testMasterSemEscritorioNaoVeAAbaEscritorio(): void
    {
        $this->client->loginUser($this->pessoa(['ROLE_SUPER_ADMIN'], false));
        $this->marcarTermosAceitos($this->client);
        $semEscritorio = $this->client->request('GET', '/master/med');
        self::assertResponseIsSuccessful();
        self::assertContains('conta', $this->abas($semEscritorio));
        self::assertNotContains('escritorio', $this->abas($semEscritorio), 'sem escritório não há módulos nem integrações');
    }

    #[TestDox('pedido inválido: 422 {erro} e nada gravado; sem token: 403')]
    public function testInvalidos(): void
    {
        $tenant = $this->escritorio();
        $tela = $this->abrir($this->primario($tenant), $tenant);
        foreach (['{"modulo":"xis","ligado":false}', '{"modulo":"agenda","ligado":"nao"}', '{"modulo":"agenda"}', '{"modulos":[]}', '{"outro":1}', '{quebrado', '"x"'] as $corpo) {
            $this->postar($tela, $corpo);
            self::assertResponseStatusCodeSame(422, $corpo);
            self::assertArrayHasKey('erro', $this->resposta());
        }
        $this->client->request('POST', '/perfil/configuracoes/modulos', [], [], ['CONTENT_TYPE' => 'application/json'], '{"modulo":"agenda","ligado":false}');
        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->linha($tenant, 'agenda'));
    }

    #[TestDox('Restaurar padrão do primário ({"modulos": null}) religa todos e a rota volta a abrir')]
    public function testRestaurarPadrao(): void
    {
        $tenant = $this->escritorio();
        $primario = $this->primario($tenant);
        $tela = $this->abrir($primario, $tenant);
        $this->postar($tela, '{"modulo":"agenda","ligado":false}');
        $this->postar($tela, '{"modulo":"push","ligado":false}');
        self::assertSame(['agenda', 'push'], $this->resposta()['desligados'] ?? null);

        $this->postar($tela, '{"modulos":null}');
        self::assertResponseIsSuccessful();
        self::assertSame(['ok' => true, 'desligados' => []], $this->resposta());
        self::assertTrue($this->linha($tenant, 'agenda')?->estaLigado());

        $this->client->request('GET', '/agenda');
        self::assertResponseIsSuccessful();
    }

    #[TestDox('o Master altera e abre o módulo desligado; rota pública do módulo (validar assinatura) não é bloqueada')]
    public function testMasterERotaPublica(): void
    {
        $tenant = $this->escritorio();
        $master = $this->pessoa(['ROLE_USER', 'ROLE_SUPER_ADMIN'], false, $tenant);
        $tela = $this->abrir($master, $tenant);
        $this->postar($tela, '{"modulo":"agenda","ligado":false}');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/agenda');
        self::assertNotSame(403, $this->client->getResponse()->getStatusCode(), 'o Master passa');

        $assinatura = new ModuloDoEscritorio($this->em()->getReference(Tenant::class, $tenant->getId()), 'assinatura');
        $assinatura->alterar(false, null, new \DateTimeImmutable());
        $this->em()->persist($assinatura);
        $this->em()->flush();
        $this->abrir($this->primario($tenant), $tenant);
        $this->client->request('GET', '/assinar/validar');
        self::assertNotSame(403, $this->client->getResponse()->getStatusCode(), 'quem assina de fora não depende do módulo');
    }

    #[TestDox('BlueJus IA desligada: a conversa com a IA sai da lista da Central e a pergunta à IA da Central dá 403; religada, volta a mesma conversa')]
    public function testIaDesligadaNaCentral(): void
    {
        $tenant = $this->escritorio();
        $primario = $this->primario($tenant);
        $tela = $this->abrir($primario, $tenant);
        $token = (string) $tela->filter('meta[name="csrf-token"]')->attr('content');

        $ligada = $this->conversasDaIa();
        self::assertCount(1, $ligada, 'com a IA ligada a conversa vem na lista (e nasce se não existir)');

        $this->postar($tela, '{"modulo":"ia","ligado":false}');
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->conversasDaIa(), 'desligada: some da lista');
        self::assertCount(0, $this->abrir($primario, $tenant)->filter('[data-chat-ia-rotas]'), 'o mini chat não é montado');
        $this->client->request('POST', '/central/ia/perguntas', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], '{"texto":"Oi"}');
        self::assertResponseStatusCodeSame(403);

        $this->postar($tela, '{"modulo":"ia","ligado":true}');
        self::assertSame($ligada, $this->conversasDaIa(), 'religada: a mesma conversa volta');
    }

    #[TestDox('BlueJus IA desligada: a resposta não lida da IA sai do total de não lidas e do polling da Central; religada, volta a contar')]
    public function testNaoLidasDaIaNaCentral(): void
    {
        $tenant = $this->escritorio();
        $primario = $this->primario($tenant);
        $tela = $this->abrir($primario, $tenant);
        [$iaId] = $this->conversasDaIa();
        $this->em()->persist(Mensagem::daIA(
            $this->em()->getReference(Tenant::class, $tenant->getId()),
            $this->em()->find(Conversa::class, $iaId),
            $this->em()->getReference(User::class, $primario->getId()),
            'resposta-da-ia',
            new \DateTimeImmutable(),
        ));
        $this->em()->flush();

        self::assertSame([1, 1], $this->novidadesDaIa($iaId), 'ligada: conta no total e vem no polling');

        $this->postar($tela, '{"modulo":"ia","ligado":false}');
        self::assertResponseIsSuccessful();
        self::assertSame([0, 0], $this->novidadesDaIa($iaId), 'desligada: fora do total e do polling');

        $this->postar($tela, '{"modulo":"ia","ligado":true}');
        self::assertSame([1, 1], $this->novidadesDaIa($iaId), 'religada: volta a contar');
    }

    #[TestDox('cada prefixo do catálogo é de ao menos uma rota que existe (um prefixo errado não bloquearia nada)')]
    public function testPrefixosTemRota(): void
    {
        $rotas = array_keys(static::getContainer()->get(RouterInterface::class)->getRouteCollection()->all());
        foreach (CatalogoDeModulos::chaves() as $chave) {
            foreach (CatalogoDeModulos::prefixos($chave) as $prefixo) {
                $donas = array_filter($rotas, static fn (string $r): bool => str_starts_with($r, $prefixo) && CatalogoDeModulos::moduloDaRota($r) === $chave);
                self::assertNotEmpty($donas, $chave . ': ' . $prefixo);
            }
        }
    }

    private function abrir(User $usuario, Tenant $tenant): Crawler
    {
        $this->logarComTenant($this->client, $usuario, $tenant);
        $crawler = $this->client->request('GET', '/perfil');
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /** @return list<string> as abas do menu, conferindo que cada uma tem a sua página, com ao menos uma seção, e só a primeira aberta */
    private function abas(Crawler $tela): array
    {
        $abas = $tela->filter(self::MODAL . ' > .bjcf-grade > .bjcf-abas > button')->each(static fn (Crawler $a): string => (string) $a->attr('data-bjcf-aba'));
        $paginas = $tela->filter(self::MODAL . ' > .bjcf-grade > .bjcf-painel > .bjcf-pagina');
        self::assertSame($abas, $paginas->each(static fn (Crawler $p): string => (string) $p->attr('data-bjcf-pagina')));
        self::assertNotContains(0, $paginas->each(static fn (Crawler $p): int => $p->filter('.bjcf-pagina > .bjcf-sec')->count()));
        self::assertSame(['conta'], $paginas->reduce(static fn (Crawler $p): bool => null === $p->attr('hidden'))->each(static fn (Crawler $p): string => (string) $p->attr('data-bjcf-pagina')));

        return $abas;
    }

    private function postar(Crawler $tela, string $corpo): void
    {
        $token = (string) $tela->filter('meta[name="csrf-token"]')->attr('content');
        $this->client->request('POST', '/perfil/configuracoes/modulos', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], $corpo);
    }

    /** @return array<string, mixed> */
    private function resposta(): array
    {
        $dados = json_decode((string) $this->client->getResponse()->getContent(), true);

        return is_array($dados) ? $dados : [];
    }

    /** @return list<int> os ids das conversas com a IA na lista da Central */
    private function conversasDaIa(): array
    {
        $this->client->request('GET', '/central/conversas', [], [], ['HTTP_X-Requested-With' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful();
        $conversas = $this->resposta()['conversas'] ?? [];
        self::assertIsArray($conversas);

        return array_values(array_map(static fn (array $c): int => (int) $c['id'], array_filter($conversas, static fn (array $c): bool => ($c['ia'] ?? false) === true)));
    }

    /** @return array{0: int, 1: int} o total de não lidas e quantas mensagens da conversa IA vêm no polling desde 0 */
    private function novidadesDaIa(int $iaId): array
    {
        $this->client->request('GET', '/central/novidades?desde=0', [], [], ['HTTP_X-Requested-With' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful();
        $dados = $this->resposta();
        $mensagens = is_array($dados['mensagens'] ?? null) ? $dados['mensagens'] : [];
        $daIa = array_filter($mensagens, static fn (array $m): bool => (int) ($m['conversaId'] ?? 0) === $iaId);

        return [(int) ($dados['naoLidas'] ?? -1), count($daIa)];
    }

    private function linha(Tenant $tenant, string $modulo): ?ModuloDoEscritorio
    {
        $this->em()->clear();

        return $this->em()->getRepository(ModuloDoEscritorio::class)->findOneBy(['tenant' => $tenant->getId(), 'modulo' => $modulo]);
    }
}
