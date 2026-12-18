<?php

declare(strict_types=1);

namespace App\Tests\Master\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Master\Controller\WhatsappDoMasterController;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;
use App\Whatsapp\UseCase\AlterarLiberacaoDoWhatsappParaTodosUseCase;
use App\Whatsapp\UseCase\AlterarLiberacaoDoWhatsappUseCase;
use App\Whatsapp\UseCase\ObterLiberacoesDoWhatsappUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;

/**
 * Aba "WhatsApp" do Painel do Master (docs/specs/whatsapp-api-oficial-1812.md, A17): a grade dos escritórios ativos e a
 * liberação de cada um. Só o Master. A aba não tem link nem consulta para mensagens ou conversas (B5).
 *
 * O armazém de CSRF é fixo ('TOKEN_<id>' sempre válido): o 403 de quem não é Master vem da regra, não do token.
 */
#[CoversClass(WhatsappDoMasterController::class)]
#[CoversClass(AlterarLiberacaoDoWhatsappUseCase::class)]
#[CoversClass(AlterarLiberacaoDoWhatsappParaTodosUseCase::class)]
#[CoversClass(ObterLiberacoesDoWhatsappUseCase::class)]
#[CoversClass(ConfiguracaoDoWhatsappRepository::class)]
final class WhatsappDoMasterControllerTest extends JusPrimeWebTestCase
{
    private const TOKEN = 'TOKEN_' . WhatsappDoMasterController::TOKEN;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->instalarCsrfFixo();
    }

    #[TestDox('Master lê a grade: só os escritórios ativos, com o nome e se o WhatsApp está liberado (sem linha = não liberado)')]
    public function testMasterLe(): void
    {
        $this->entrarComoMaster();
        $semLinha = $this->escritorio('Escritório sem linha ' . uniqid());
        $liberado = $this->escritorio('Escritório liberado ' . uniqid());
        $this->liberacaoGravada($liberado, true);
        $suspenso = $this->escritorio('Escritório suspenso ' . uniqid());
        $suspenso->setIsActive(false);
        $excluido = $this->escritorio('Escritório excluído ' . uniqid());
        $excluido->setExcluidoEm(new \DateTimeImmutable('-1 day'));
        $this->em->flush();

        $this->client->request('GET', '/master/whatsapp', server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        $d = $this->json();
        self::assertSame(['escritorios'], array_keys($d));
        self::assertSame(['tenantId' => $semLinha->getId(), 'nome' => $semLinha->getName(), 'liberado' => false], $this->linhaDe($d, $semLinha));
        self::assertSame(['tenantId' => $liberado->getId(), 'nome' => $liberado->getName(), 'liberado' => true], $this->linhaDe($d, $liberado));
        self::assertNull($this->linhaDe($d, $suspenso, false));
        self::assertNull($this->linhaDe($d, $excluido, false));
    }

    /** @return iterable<string, array{string, string}> */
    public static function rotas(): iterable
    {
        yield 'GET dados' => ['GET', '/master/whatsapp'];
        yield 'POST escritório' => ['POST', '/master/whatsapp/escritorios/1'];
        yield 'POST todos' => ['POST', '/master/whatsapp/todos'];
    }

    #[DataProvider('rotas')]
    #[TestDox('quem não é Master (primário de escritório) recebe 403 em $metodo $url, e nada muda')]
    public function testNaoMaster403(string $metodo, string $url): void
    {
        $tenant = $this->entrarComoPrimarioDeEscritorio();

        if ($metodo === 'GET') {
            $this->client->request('GET', $url, server: ['HTTP_ACCEPT' => 'application/json']);
        } else {
            $this->postar($url === '/master/whatsapp/todos' ? $url : '/master/whatsapp/escritorios/' . $tenant->getId(), ['liberado' => true]);
        }

        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->liberacaoDo($tenant), 'o primário do escritório não libera o WhatsApp para si');
    }

    #[TestDox('sem login: não chega ao JSON')]
    public function testSemLogin(): void
    {
        $this->client->request('GET', '/master/whatsapp');

        self::assertTrue($this->client->getResponse()->isRedirect(), 'vai para o login');
    }

    #[TestDox('CSRF errado ou ausente: 403 com a mensagem e nada é gravado')]
    public function testCsrfErrado(): void
    {
        $this->entrarComoMaster();
        $tenant = $this->escritorio('Escritório CSRF ' . uniqid());

        foreach (['errado', ''] as $token) {
            $this->postar('/master/whatsapp/escritorios/' . $tenant->getId(), ['liberado' => true], $token);
            self::assertResponseStatusCodeSame(403);
            self::assertSame('Token CSRF inválido. Recarregue a página.', $this->json()['erro']);
        }
        self::assertNull($this->liberacaoDo($tenant));
    }

    #[TestDox('liberar e bloquear: a linha nasce no primeiro clique, a resposta traz a grade nova e o segundo clique grava a mesma linha')]
    public function testLiberarEBloquear(): void
    {
        $this->entrarComoMaster();
        $tenant = $this->escritorio('Escritório do WhatsApp ' . uniqid());

        $this->postar('/master/whatsapp/escritorios/' . $tenant->getId(), ['liberado' => true]);

        self::assertResponseIsSuccessful();
        self::assertTrue($this->linhaDe($this->json(), $tenant)['liberado']);
        self::assertTrue($this->liberacaoDo($tenant)?->isLiberadoPeloMaster());

        $this->postar('/master/whatsapp/escritorios/' . $tenant->getId(), ['liberado' => false]);

        self::assertResponseIsSuccessful();
        self::assertFalse($this->linhaDe($this->json(), $tenant)['liberado']);
        self::assertFalse($this->liberacaoDo($tenant)?->isLiberadoPeloMaster());
        self::assertSame(1, $this->linhasDo($tenant), 'uma linha só por escritório');
    }

    #[TestDox('escritório de outro tenant que não o da sessão do Master: o Master alcança, mesmo com o filtro de tenant ligado')]
    public function testEscritorioDeOutroTenantComFiltroLigado(): void
    {
        $tenantDoMaster = $this->escritorio('Escritório do Master ' . uniqid());
        $master = $this->usuario(['ROLE_SUPER_ADMIN', 'ROLE_MASTER_PRIMARIO']);
        $this->em->persist(new UserTenant($master, $tenantDoMaster));
        $this->em->flush();
        $this->logarComTenant($this->client, $master, $tenantDoMaster);
        $outro = $this->escritorio('Outro escritório ' . uniqid());
        $this->liberacaoGravada($outro, false);

        $this->postar('/master/whatsapp/escritorios/' . $outro->getId(), ['liberado' => true]);

        self::assertResponseIsSuccessful();
        self::assertTrue($this->linhaDe($this->json(), $outro)['liberado']);
        self::assertSame(1, $this->linhasDo($outro), 'atualiza a linha que existe; não cria outra');
        self::assertNull($this->liberacaoDo($tenantDoMaster), 'o escritório da sessão do Master não é tocado');
    }

    /** @return iterable<string, array{mixed}> */
    public static function corposInvalidos(): iterable
    {
        yield 'texto' => [['liberado' => 'sim']];
        yield 'número' => [['liberado' => 1]];
        yield 'nulo' => [['liberado' => null]];
        yield 'ausente' => [[]];
        yield 'corpo que não é JSON' => ['liberado=true'];
    }

    #[DataProvider('corposInvalidos')]
    #[TestDox('corpo inválido ($_dataName): 422 com a mensagem e nada é gravado')]
    public function testCorpoInvalido(mixed $corpo): void
    {
        $this->entrarComoMaster();
        $tenant = $this->escritorio('Escritório inválido ' . uniqid());

        $this->postar('/master/whatsapp/escritorios/' . $tenant->getId(), $corpo);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Informe se o escritório fica liberado ou bloqueado.', $this->json()['erro']);
        self::assertNull($this->liberacaoDo($tenant));
    }

    #[TestDox('escritório inexistente, suspenso ou excluído: 404 e nada é gravado')]
    public function testEscritorioInexistente(): void
    {
        $this->entrarComoMaster();
        $suspenso = $this->escritorio('Suspenso ' . uniqid());
        $suspenso->setIsActive(false);
        $excluido = $this->escritorio('Excluído ' . uniqid());
        $excluido->setExcluidoEm(new \DateTimeImmutable('-1 day'));
        $this->em->flush();

        foreach ([999999999, (int) $suspenso->getId(), (int) $excluido->getId()] as $id) {
            $this->postar('/master/whatsapp/escritorios/' . $id, ['liberado' => true]);
            self::assertResponseStatusCodeSame(404);
            self::assertSame('Escritório não encontrado.', $this->json()['erro']);
        }
        self::assertNull($this->liberacaoDo($suspenso));
        self::assertNull($this->liberacaoDo($excluido));
    }

    #[TestDox('liberar todos: os ativos mudam e a resposta traz `alterados`; suspenso fica de fora; bloquear todos desfaz')]
    public function testLiberarEBloquearTodos(): void
    {
        $this->entrarComoMaster();
        $semLinha = $this->escritorio('Todos sem linha ' . uniqid());
        $bloqueado = $this->escritorio('Todos bloqueado ' . uniqid());
        $this->liberacaoGravada($bloqueado, false);
        $suspenso = $this->escritorio('Todos suspenso ' . uniqid());
        $suspenso->setIsActive(false);
        $this->em->flush();

        $this->postar('/master/whatsapp/todos', ['liberado' => true]);

        self::assertResponseIsSuccessful();
        $d = $this->json();
        self::assertGreaterThanOrEqual(2, $d['alterados']);
        self::assertTrue($this->linhaDe($d, $semLinha)['liberado']);
        self::assertTrue($this->linhaDe($d, $bloqueado)['liberado']);
        self::assertNull($this->liberacaoDo($suspenso), 'suspenso não entra no lote');

        $this->postar('/master/whatsapp/todos', ['liberado' => false]);

        self::assertResponseIsSuccessful();
        self::assertFalse($this->linhaDe($this->json(), $semLinha)['liberado']);
        $this->postar('/master/whatsapp/todos', ['liberado' => false]);
        self::assertSame(0, $this->json()['alterados'], 'já no estado pedido: ninguém muda');
    }

    #[TestDox('todos: CSRF errado é 403 e corpo inválido é 422, sem gravar nada')]
    public function testTodosCsrfECorpo(): void
    {
        $this->entrarComoMaster();
        $tenant = $this->escritorio('Todos recusa ' . uniqid());

        $this->postar('/master/whatsapp/todos', ['liberado' => true], 'errado');
        self::assertResponseStatusCodeSame(403);
        $this->postar('/master/whatsapp/todos', ['liberado' => 'sim']);
        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->liberacaoDo($tenant));
    }

    #[TestDox('tela: a aba "WhatsApp" vem logo depois do Voto; o painel só tem a grade Escritório | Liberado, sem link para mensagens ou conversas')]
    public function testAbaNoPainel(): void
    {
        $this->entrarComoMaster();

        $crawler = $this->client->request('GET', '/master');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('div.mp-abas > button.mp-aba[data-aba="voto"] + button.mp-aba[data-aba="whatsapp"]'));
        self::assertSame('WhatsApp', trim($crawler->filter('button.mp-aba[data-aba="whatsapp"]')->text()));
        $painel = $crawler->filter('#master-painel > div.mp-whatsapp[data-painel-aba="whatsapp"]');
        self::assertCount(1, $painel);
        self::assertNotNull($painel->attr('hidden'));
        $raiz = $painel->filter('div.mp-whatsapp > div.mp-whatsapp-raiz[data-mp-whatsapp]');
        self::assertCount(1, $raiz);
        self::assertSame('/master/whatsapp', $raiz->attr('data-url-dados'));
        self::assertSame('/master/whatsapp/escritorios/0', $raiz->attr('data-url-escritorio'));
        self::assertNotEmpty($raiz->attr('data-token'));
        self::assertSame(['Escritório', 'Liberado'], $raiz->filter('div.mp-whatsapp-cab > div')->each(static fn ($c): string => trim($c->text())));
        self::assertCount(0, $raiz->filter('a'), 'nenhum link para mensagens ou conversas');
        self::assertDoesNotMatchRegularExpression('/[—–]/u', $raiz->text());
        self::assertCount(1, $crawler->filter('script[src*="js/master/whatsapp.js"]'));
        self::assertCount(1, $crawler->filter('link[href*="css/master-whatsapp.css"]'));
    }

    #[TestDox('JS da aba: tudo pelo catálogo master.js.whatsapp.*, as chaves usadas existem e nenhuma tem travessão')]
    public function testJsUsaOCatalogo(): void
    {
        $js = (string) file_get_contents(static::getContainer()->getParameter('kernel.project_dir') . '/public/js/master/whatsapp.js');
        preg_match_all("/T\\('(master\\.js\\.whatsapp\\.[a-z_]+)'/", $js, $m);
        $tradutor = static::getContainer()->get('translator');

        self::assertNotEmpty($m[1]);
        foreach (array_unique($m[1]) as $chave) {
            foreach (['pt_BR', 'en'] as $lingua) {
                self::assertNotSame($chave, $tradutor->trans($chave, [], null, $lingua), $chave . ' existe em ' . $lingua);
            }
            self::assertDoesNotMatchRegularExpression('/[—–]/u', $tradutor->trans($chave, [], null, 'pt_BR'));
        }
    }

    private function entrarComoMaster(): User
    {
        $master = $this->usuario(['ROLE_SUPER_ADMIN', 'ROLE_MASTER_PRIMARIO']);
        $this->client->loginUser($master);
        $this->marcarTermosAceitos($this->client);

        return $master;
    }

    private function entrarComoPrimarioDeEscritorio(): Tenant
    {
        $tenant = $this->escritorio('Escritório comum ' . uniqid());
        $papel = (new TenantRole())->setTenant($tenant)->setName('Administrador do Escritório')->setIsSystem(true);
        $this->em->persist($papel);
        $user = $this->usuario(['ROLE_USER']);
        $this->em->persist((new UserTenant($user, $tenant))->setTenantRole($papel));
        $tenant->setCriadoPor($user);
        $this->em->flush();
        $this->logarComTenant($this->client, $user, $tenant);

        return $tenant;
    }

    private function escritorio(string $nome): Tenant
    {
        $tenant = (new Tenant())->setName($nome);
        $this->em->persist($tenant);
        $this->em->flush();

        return $tenant;
    }

    private function liberacaoGravada(Tenant $tenant, bool $liberado): void
    {
        $liberacao = new ConfiguracaoDoWhatsapp($tenant);
        if ($liberado) {
            $liberacao->liberarPeloMaster();
        }
        $this->em->persist($liberacao);
        $this->em->flush();
    }

    /** @param list<string> $papeis */
    private function usuario(array $papeis): User
    {
        $u = new User();
        $u->setEmail('whatsapp_master_' . uniqid() . '@teste.com');
        $u->setFullName('Usuário do WhatsApp do Master');
        $u->setPassword('x');
        $u->setRoles($papeis);
        $u->setIsActive(true);
        $this->em->persist($u);
        $this->em->flush();

        return $u;
    }

    private function liberacaoDo(Tenant $tenant): ?ConfiguracaoDoWhatsapp
    {
        $this->em->clear();

        return $this->em->getRepository(ConfiguracaoDoWhatsapp::class)->doEscritorioParaOMaster($this->em->getRepository(Tenant::class)->find($tenant->getId()));
    }

    private function linhasDo(Tenant $tenant): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM whatsapp_configuracao WHERE tenant_id = ?', [$tenant->getId()]);
    }

    /**
     * @param array<string, mixed> $dados
     *
     * @return ?array<string, mixed>
     */
    private function linhaDe(array $dados, Tenant $tenant, bool $exigir = true): ?array
    {
        foreach ($dados['escritorios'] as $linha) {
            if ($linha['tenantId'] === $tenant->getId()) {
                return $linha;
            }
        }
        if ($exigir) {
            self::fail('o escritório ' . $tenant->getId() . ' não está na grade');
        }

        return null;
    }

    private function postar(string $url, mixed $corpo, string $token = self::TOKEN): void
    {
        $this->client->request('POST', $url, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CSRF_TOKEN' => $token,
        ], content: is_string($corpo) ? $corpo : (string) json_encode($corpo));
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 8, \JSON_THROW_ON_ERROR);
    }

    private function instalarCsrfFixo(): void
    {
        static::getContainer()->set('security.csrf.token_storage', new class () implements ClearableTokenStorageInterface {
            public function getToken(string $tokenId): string
            {
                return 'TOKEN_' . $tokenId;
            }

            public function setToken(string $tokenId, string $token): void
            {
            }

            public function removeToken(string $tokenId): ?string
            {
                return null;
            }

            public function hasToken(string $tokenId): bool
            {
                return true;
            }

            public function clear(): void
            {
            }
        });
    }
}
