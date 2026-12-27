<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Permission\Permission;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Entity\Tenant\TenantRolePermission;
use App\Master\Entity\RecursoEstado;
use App\Termo\Entity\AceiteTermo;
use App\Termo\Enum\OrigemDoAceite;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Whatsapp\Controller\WhatsappController;
use App\Whatsapp\DTO\TelaDoWhatsappOutput;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Enum\OrigemDaConexao;
use App\Whatsapp\Enum\SituacaoDaConexao;
use App\Whatsapp\Service\VersaoDoAceiteDoWhatsapp;
use App\Whatsapp\Twig\WhatsappExtension;
use App\Whatsapp\UseCase\AceitarTermosDoWhatsappUseCase;
use App\Whatsapp\UseCase\ObterTelaDoWhatsappUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Zenstruck\Foundry\Test\Factories;

/**
 * WhatsApp, PR 1.1 (docs/specs/whatsapp-api-oficial-1812.md): a tela "Conectar WhatsApp" (F11 a F13, C02) do desenho
 * 22, as três travas (chave `whatsapp` do Master, liberação do escritório e `modules.whatsapp.view`), o aceite só do
 * primário (B3) e o arranjo do desenho por filho direto.
 *
 * O estado do recurso é montado em cada teste, para não depender de a migration ter rodado no banco de teste. Quem não
 * é Master só abre a tela com o escritório liberado; os testes de cada trava liberam o escritório para que a recusa
 * venha só da trava testada.
 */
#[CoversClass(WhatsappController::class)]
#[CoversClass(WhatsappExtension::class)]
#[CoversClass(ObterTelaDoWhatsappUseCase::class)]
#[CoversClass(TelaDoWhatsappOutput::class)]
final class ConectarWhatsappTelaTest extends JusPrimeWebTestCase
{
    use Factories;

    private const TERMOS_DO_DESENHO = [
        'Declaro que sou responsável pelo número ou possuo autorização para conectá-lo.',
        'Estou ciente de que a integração utilizará os serviços oficiais ou provedores autorizados do WhatsApp.',
        'Comprometo-me a observar as políticas de utilização da Meta e a legislação aplicável.',
        'Autorizo o tratamento dos dados necessários à prestação do serviço, conforme a política de privacidade.',
    ];

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $escritorio;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->escritorio = TenantFactory::createOne(['name' => 'Escritório do WhatsApp ' . uniqid()])->_real();
    }

    #[TestDox('primário vê a tela do desenho com o botão, conecta e a conexão fica em Conectando com o aceite de origem whatsapp')]
    public function testPrimarioConecta(): void
    {
        $this->ligar();
        $this->liberarOEscritorio();
        $primario = $this->usuario('sistema', false);
        $this->entrar($primario);

        $crawler = $this->client->request('GET', '/whatsapp');
        self::assertResponseIsSuccessful();
        $botao = $crawler->filter('.wa-tela > .wa-conectar > form > .wa-acoes > button.waB1[data-whatsapp-cadastro]');
        self::assertCount(1, $botao);
        self::assertSame('/whatsapp/aceite', $botao->attr('data-url-aceite'));
        self::assertNotNull($botao->attr('disabled'), 'desabilitado até as quatro declarações e o número (F13)');
        self::assertSame('Marque as quatro declarações para continuar.', trim($crawler->filter('.wa-acoes > .waNota')->text()));

        $this->postarAceite($crawler);

        self::assertResponseRedirects('/whatsapp');
        $aceite = $this->em->getRepository(AceiteTermo::class)->findOneBy(['user' => $primario, 'origem' => OrigemDoAceite::Whatsapp]);
        self::assertInstanceOf(AceiteTermo::class, $aceite);
        self::assertSame(VersaoDoAceiteDoWhatsapp::vigente((int) $this->escritorio->getId())->texto(), $aceite->getVersao());
        self::assertSame($this->escritorio->getId(), $aceite->getTenant()?->getId());
        $conexao = $this->conexao();
        self::assertInstanceOf(ConexaoWhatsapp::class, $conexao);
        self::assertSame(SituacaoDaConexao::Conectando, $conexao->getSituacao());
        self::assertSame($aceite->getId(), $conexao->getAceite()?->getId());

        $depois = $this->client->followRedirect();
        self::assertStringContainsString('A conexão com a Meta é o próximo passo.', $depois->filter('.wa-conectar > form > .wa-registrado')->text());

        // Repetir o aceite (o cadastro na Meta não terminou) reaproveita o mesmo aceite, sem violar o índice único.
        $this->postarAceite($depois);
        self::assertResponseRedirects('/whatsapp');
        self::assertCount(1, $this->em->getRepository(AceiteTermo::class)->findBy(['user' => $primario, 'origem' => OrigemDoAceite::Whatsapp]));
    }

    #[TestDox('pedido JSON (o cadastro na Meta do PR 1.2): {ok: true}; recusa com 422 e o texto do erro')]
    public function testAceiteEmJson(): void
    {
        $this->ligar();
        $this->liberarOEscritorio();
        $this->entrar($this->usuario('sistema', false));
        $crawler = $this->client->request('GET', '/whatsapp');

        $this->postarAceite($crawler, termos: \array_slice(AceitarTermosDoWhatsappUseCase::TERMOS, 0, 3), json: true);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['ok' => false, 'erro' => 'Marque as quatro declarações para continuar.'], json_decode((string) $this->client->getResponse()->getContent(), true));

        $this->postarAceite($crawler, json: true);
        self::assertResponseIsSuccessful();
        self::assertSame(['ok' => true], json_decode((string) $this->client->getResponse()->getContent(), true));
    }

    #[TestDox('colaborador com a permissão vê a tela sem o botão, com os campos travados; o POST dele dá 403 e não grava nada')]
    public function testColaboradorVeSemBotao(): void
    {
        $this->ligar();
        $this->liberarOEscritorio();
        $this->entrar($this->usuario('comum', true));

        $crawler = $this->client->request('GET', '/whatsapp');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.wa-tela button.waB1, .wa-tela [data-whatsapp-cadastro], .wa-tela input[name="_token"]'));
        self::assertSame('Configurar o número é função do usuário primário.', trim($crawler->filter('.wa-acoes > .waNota')->text()));
        self::assertCount(5, $crawler->filter('.wa-conectar input[disabled]'), 'número e as quatro caixas travados');

        // A guarda do primário vem antes do CSRF: a recusa é a dela, não a da sessão.
        $tela = $this->client->request('POST', '/whatsapp/aceite', [
            '_token' => 'qualquer',
            'numero' => '+55 61 98256-9322',
            'termos' => AceitarTermosDoWhatsappUseCase::TERMOS,
        ]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('Só o usuário primário do escritório conecta o número.', trim($tela->filter('.wa-acoes > .waNota')->text()));
        self::assertNull($this->conexao());
    }

    #[TestDox('sem a permissão modules.whatsapp.view: 403 na tela e no aceite, e o item some do menu')]
    public function testSemPermissao(): void
    {
        $this->ligar();
        $this->liberarOEscritorio();
        $this->entrar($this->usuario('comum', false));

        $this->client->request('GET', '/whatsapp');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/whatsapp/aceite');
        self::assertResponseStatusCodeSame(403);

        $novidades = $this->client->request('GET', '/novidades');
        self::assertCount(0, $novidades->filter('a[href="/whatsapp"]'));
        self::assertCount(0, $novidades->filter('#bjWhatsappPrecarga'), 'sem o WhatsApp no menu, sem pré-carregamento');
    }

    #[TestDox('escritório não liberado pelo Master: 403 mesmo para o primário, e o item some do menu e do topo')]
    public function testEscritorioNaoLiberado(): void
    {
        $this->ligar();
        $this->entrar($this->usuario('sistema', false));

        $this->client->request('GET', '/whatsapp');
        self::assertResponseStatusCodeSame(403);

        $expediente = $this->client->request('GET', '/expediente');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $expediente->filter('a[href="/whatsapp"]'));
        self::assertCount(0, $expediente->filter('#bjWhatsappPrecarga'), 'escritório não liberado, sem pré-carregamento');
    }

    #[TestDox('chave whatsapp desligada no Master: quem não é Master recebe "em preparação" (503)')]
    public function testChaveDoMasterDesligada(): void
    {
        $this->desligar();
        $this->liberarOEscritorio();
        $this->entrar($this->usuario('sistema', false));

        $this->client->request('GET', '/whatsapp');
        self::assertResponseStatusCodeSame(503);
        $this->client->request('POST', '/whatsapp/aceite');
        self::assertResponseStatusCodeSame(503);
        self::assertNull($this->conexao());
    }

    #[TestDox('liberado e ligado: item no menu lateral (bi-whatsapp) e atalho na barra do topo, ao lado do Trabalho Externo')]
    public function testMenuEAtalho(): void
    {
        $this->ligar();
        $this->liberarOEscritorio();
        $this->entrar($this->usuario('sistema', false));

        $crawler = $this->client->request('GET', '/expediente');

        $item = $crawler->filter('.pje-menu-list > li.pje-menu-item > a[href="/whatsapp"]');
        self::assertCount(1, $item);
        self::assertSame('WhatsApp', trim($item->filter('span')->text()));
        self::assertCount(1, $item->filter('i.bi.bi-whatsapp'));
        $atalhos = $crawler->filter('nav .navtop-subnav > a.navtop-subnav-link:not([hidden])')->each(static fn (Crawler $a): string => (string) $a->attr('data-atalho'));
        self::assertContains('whatsapp', $atalhos);
        $posicao = array_search('whatsapp', $atalhos, true);
        self::assertSame('trabalho', $atalhos[$posicao - 1] ?? null, 'ao lado do Trabalho Externo');
        self::assertSame('/whatsapp', $crawler->filter('nav .navtop-subnav > a[data-atalho="whatsapp"]')->attr('href'));

        // A10: na entrada do sistema, quem tem o WhatsApp no menu leva o pré-carregamento da caixa (precarga.js).
        $precarga = $crawler->filter('#bjWhatsappPrecarga[hidden]');
        self::assertCount(1, $precarga);
        self::assertSame('/whatsapp/central/conversas', $precarga->attr('data-url'));
        self::assertMatchesRegularExpression('/^\d+:\d+$/', (string) $precarga->attr('data-dono'), 'escritório:usuário, sem dado pessoal');
        self::assertCount(1, $crawler->filter('script[src*="js/whatsapp/precarga.js"][defer]'));
    }

    #[TestDox('menos de quatro declarações ou número curto: 422 com o aviso na nota do desenho, sem gravar nada')]
    public function testRecusaDeclaracoesENumero(): void
    {
        $this->ligar();
        $this->liberarOEscritorio();
        $this->entrar($this->usuario('sistema', false));
        $crawler = $this->client->request('GET', '/whatsapp');

        $tela = $this->postarAceite($crawler, termos: \array_slice(AceitarTermosDoWhatsappUseCase::TERMOS, 0, 3));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Marque as quatro declarações para continuar.', trim($tela->filter('.wa-acoes > .waNota.wa-nota-erro')->text()));
        self::assertCount(3, $tela->filter('.wa-termos > label.waCheck > input[checked]'), 'o que a pessoa marcou volta marcado');

        $tela = $this->postarAceite($crawler, numero: '61 9825');
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Informe o número que será conectado, com DDD.', trim($tela->filter('.wa-acoes > .waNota')->text()));
        self::assertSame('61 9825', $tela->filter('.wa-conectar input[name="numero"]')->attr('value'));
        self::assertNull($this->conexao());
    }

    #[TestDox('CSRF inválido: 403, sem gravar nada')]
    public function testCsrfInvalido(): void
    {
        $this->ligar();
        $this->liberarOEscritorio();
        $this->entrar($this->usuario('sistema', false));
        $this->client->request('GET', '/whatsapp');

        $tela = $this->client->request('POST', '/whatsapp/aceite', [
            '_token' => 'invalido',
            'numero' => '+55 61 98256-9322',
            'termos' => AceitarTermosDoWhatsappUseCase::TERMOS,
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('Sua sessão expirou. Recarregue a página e tente de novo.', trim($tela->filter('.wa-acoes > .waNota')->text()));
        self::assertNull($this->conexao());
    }

    #[TestDox('arranjo do desenho por filho direto: título no topo, caixa com a faixa azul, três parágrafos, número, quatro termos, aviso e botão; nada do AdminLTE')]
    public function testArranjoDoDesenho(): void
    {
        $this->ligar();
        $this->liberarOEscritorio();
        $this->entrar($this->usuario('sistema', false));

        $crawler = $this->client->request('GET', '/whatsapp');

        self::assertSame('WhatsApp', $crawler->filter('.wa-tela > .waTopo > h1')->text());
        self::assertCount(1, $crawler->filter('.wa-tela > section.waC.wa-conectar'));
        $faixa = $crawler->filter('.wa-tela > .wa-conectar > .waH');
        self::assertSame('Conecte seu WhatsApp ao BlueJus', trim($faixa->text()));
        self::assertCount(1, $faixa->filter('i.bi.bi-whatsapp'));
        $form = '.wa-tela > .wa-conectar > form.wa-conectar-corpo';
        self::assertCount(3, $crawler->filter($form . ' > p.wa-paragrafo'));
        self::assertStringStartsWith('A integração centraliza o atendimento do WhatsApp no BlueJus', $crawler->filter($form . ' > p.wa-paragrafo')->first()->text());
        self::assertSame('Número que será conectado', $crawler->filter($form . ' > label.waL')->text());
        self::assertSame('+55 61 99999-0000', $crawler->filter($form . ' > input.waIn[name="numero"]')->attr('placeholder'));
        $termos = $crawler->filter($form . ' > .wa-termos > label.waCheck');
        self::assertSame(self::TERMOS_DO_DESENHO, $termos->each(static fn (Crawler $l): string => trim($l->filter('span')->text())));
        self::assertCount(4, $termos->filter('label.waCheck > input[type="checkbox"]:not([checked])'), 'nenhuma declaração vem marcada');
        self::assertStringStartsWith('O aceite registra usuário, data e hora, conta, número e versão dos termos.', $crawler->filter($form . ' > .waAviso > span')->text());
        self::assertCount(1, $crawler->filter($form . ' > .waAviso > i.bi-info-circle'));
        self::assertSame('Li e aceito. Conectar WhatsApp.', trim($crawler->filter($form . ' > .wa-acoes > button.waB1')->text()));
        self::assertCount(1, $crawler->filter($form . ' > .wa-acoes > button.waB1 > i.bi-shield-check'));
        self::assertCount(0, $crawler->filter('.wa-tela .card, .wa-tela .btn, .wa-tela .modal, .wa-tela .form-control'), 'componentes do AdminLTE não entram');
        self::assertCount(0, $crawler->filter('.wa-tela .waAbas'), 'as abas chegam nos PRs seguintes');
    }

    #[TestDox('isolamento: a conexão de outro escritório não aparece nem muda quando o primário deste escritório conecta')]
    public function testConexaoDeOutroEscritorioNaoInterfere(): void
    {
        $this->ligar();
        $this->liberarOEscritorio();
        $outro = TenantFactory::createOne(['name' => 'Outro escritório do WhatsApp ' . uniqid()])->_real();
        $doOutro = new ConexaoWhatsapp($outro, OrigemDaConexao::Manual, null, null);
        $this->em->persist($doOutro);
        $this->em->flush();
        $idDoOutro = $doOutro->getId();
        $this->entrar($this->usuario('sistema', false));

        $crawler = $this->client->request('GET', '/whatsapp');
        self::assertCount(1, $crawler->filter('.wa-acoes > button.waB1[data-whatsapp-cadastro]'), 'a conexão do outro escritório não conta como deste');
        $this->postarAceite($crawler);

        self::assertResponseRedirects('/whatsapp');
        self::assertInstanceOf(ConexaoWhatsapp::class, $this->conexao());
        // Pelo SQL: o filtro de escritório da sessão logada esconde a linha do outro, que é justamente o isolamento.
        $outraDepois = $this->em->getConnection()->fetchAssociative('SELECT tenant_id, origem, aceite_id FROM whatsapp_conexao WHERE id = ?', [$idDoOutro]);
        self::assertSame(['tenant_id' => $outro->getId(), 'origem' => OrigemDaConexao::Manual->value, 'aceite_id' => null], $outraDepois);
    }

    #[TestDox('Master logado no escritório sem perfil de primário: vê a tela, mas o aceite dá 403 e não grava nada (B3, B5)')]
    public function testMasterSemPrimarioNaoConecta(): void
    {
        $this->ligar();
        $this->liberarOEscritorio();
        $master = $this->usuario('comum', false, ['ROLE_SUPER_ADMIN', 'ROLE_MASTER_PRIMARIO']);
        $this->entrar($master);
        $this->client->request('GET', '/whatsapp');

        $this->client->request('POST', '/whatsapp/aceite', [
            '_token' => 'qualquer',
            'numero' => '+55 61 98256-9322',
            'termos' => AceitarTermosDoWhatsappUseCase::TERMOS,
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->conexao());
    }

    /** @param list<string>|null $termos */
    private function postarAceite(Crawler $tela, string $numero = '+55 61 98256-9322', ?array $termos = null, bool $json = false): Crawler
    {
        $token = (string) $tela->filter('.wa-acoes > input[name="_token"]')->attr('value');

        return $this->client->request('POST', '/whatsapp/aceite', [
            '_token' => $token,
            'numero' => $numero,
            'termos' => $termos ?? AceitarTermosDoWhatsappUseCase::TERMOS,
        ], [], $json ? ['HTTP_ACCEPT' => 'application/json'] : []);
    }

    private function conexao(): ?ConexaoWhatsapp
    {
        $this->em->clear();

        return $this->em->getRepository(ConexaoWhatsapp::class)->findOneBy(['tenant' => $this->escritorio->getId()]);
    }

    private function liberarOEscritorio(): void
    {
        $configuracao = new ConfiguracaoDoWhatsapp($this->escritorio);
        $configuracao->liberarPeloMaster();
        $this->em->persist($configuracao);
        $this->em->flush();
    }

    private function ligar(): void
    {
        $estado = $this->estado();
        if ($estado !== null) {
            $estado->reativar(null, new \DateTimeImmutable());
            $this->em->flush();
        }
    }

    private function desligar(): void
    {
        $estado = $this->estado() ?? new RecursoEstado('whatsapp');
        $estado->desativar(null, null, null, new \DateTimeImmutable());
        $this->em->persist($estado);
        $this->em->flush();
    }

    private function estado(): ?RecursoEstado
    {
        return $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'whatsapp']);
    }

    /** @param 'sistema'|'comum' $perfil 'sistema' é o primário (e passa pelo bypass do PermissionChecker) */
    /** @param list<string> $papeis */
    private function usuario(string $perfil, bool $comPermissao, array $papeis = ['ROLE_USER']): User
    {
        $user = UserFactory::createOne(['fullName' => 'Usuário do WhatsApp', 'roles' => $papeis])->_real();
        $papel = (new TenantRole())->setTenant($this->escritorio)->setName('Perfil do WhatsApp ' . uniqid())->setIsSystem($perfil === 'sistema');
        $this->em->persist($papel);
        if ($comPermissao) {
            $this->conceder($papel);
        }
        $this->em->persist((new UserTenant($user, $this->escritorio))->setTenantRole($papel));
        $this->em->flush();

        return $user;
    }

    private function conceder(TenantRole $papel): void
    {
        $permissao = $this->em->getRepository(Permission::class)->findOneBy(['code' => 'modules.whatsapp.view']);
        if ($permissao === null) {
            $permissao = (new Permission())->setCode('modules.whatsapp.view')->setDescription('Acesso ao módulo WhatsApp')->setGroup('modules');
            $this->em->persist($permissao);
        }
        $concessao = (new TenantRolePermission())->setTenantRole($papel)->setPermission($permissao);
        $this->em->persist($concessao);
        $papel->getTenantRolePermissions()->add($concessao);
    }

    private function entrar(User $user): void
    {
        $this->logarComTenant($this->client, $user, $this->escritorio);
    }
}
