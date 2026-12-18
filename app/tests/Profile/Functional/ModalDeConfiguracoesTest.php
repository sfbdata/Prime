<?php

declare(strict_types=1);

namespace App\Tests\Profile\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Permission\Permission;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Entity\Tenant\TenantRolePermission;
use App\Profile\Preferencia\EstadoDoGuia;
use App\Tests\Factory\Pasta\PastaFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Modal "Configurações" (M12.1, M8.1 e M8.2, desenho bj-config.js) renderizado no base: as 5 abas do menu lateral com as suas seções (INTEGRAÇÕES só do primário), os atalhos do menu
 * superior na ordem do desenho, o atalho sem acesso que não aparece e o estado do acesso guiado nos data-attributes.
 */
#[CoversNothing]
final class ModalDeConfiguracoesTest extends JusPrimeWebTestCase
{
    private const MODAL = 'body #bjcf-ov > .bjcf-caixa';
    private const PAGINA = self::MODAL . ' > .bjcf-grade > .bjcf-painel > .bjcf-pagina';

    /** Ordem padrão do desenho (spec §3). */
    private const ORDEM_PADRAO = ['expediente', 'demandas', 'metas', 'push', 'assinatura', 'agenda', 'trabalho', 'whatsapp', 'painel', 'ponto', 'voto', 'calculo', 'servicedesk'];

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $tenant;
    private User $primario;
    private User $secundario;
    private TenantRole $perfilSecundario;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $this->tenant = (new Tenant())->setName('Escritório Config ' . uniqid());
        $this->em->persist($this->tenant);
        $perfilPrimario = $this->criarPerfil('Administrador do Escritório', true);
        $this->perfilSecundario = $this->criarPerfil('Advogado (a)', false);
        $this->primario = $this->criarUsuario('Primário Config');
        $this->secundario = $this->criarUsuario('Secundário Config');
        $this->vincular($this->primario, $perfilPrimario);
        $this->vincular($this->secundario, $this->perfilSecundario);
        $this->tenant->setCriadoPor($this->primario);
        $this->em->flush();
    }

    #[TestDox('o modal do primário tem, como filhos diretos da caixa: cabeçalho, grade (menu lateral e painel) e rodapé com Restaurar padrão e Concluir')]
    public function testMoldura(): void
    {
        $caixa = $this->abrir($this->primario)->filter(self::MODAL);
        self::assertCount(1, $caixa);
        self::assertSame(['bjcf-topo', 'bjcf-grade', 'bjcf-rodape'], $caixa->children()->each(static fn (Crawler $f): string => (string) $f->attr('class')));
        self::assertSame(['bjcf-abas', 'bjcf-painel'], $caixa->filter('.bjcf-caixa > .bjcf-grade')->children()->each(static fn (Crawler $f): string => (string) $f->attr('class')));
        self::assertSame('Configurações', trim($caixa->filter('.bjcf-caixa > .bjcf-topo > b')->text()));
        self::assertCount(1, $caixa->filter('.bjcf-caixa > .bjcf-topo > i.bi-gear'));
        self::assertSame('Restaurar padrão', trim($caixa->filter('.bjcf-caixa > .bjcf-rodape > button[data-bjcf-pad]')->text()));
        self::assertSame('Concluir', trim($caixa->filter('.bjcf-caixa > .bjcf-rodape > button.bjcf-concluir')->text()));
        self::assertStringContainsString($this->tenant->getName(), $caixa->filter('[data-bjcf-sec="conta"] .bjcf-escritorio')->text());
    }

    #[TestDox('menu lateral: 5 abas do desenho com ícone, nome e nome acessível; só Conta e segurança nasce aberta')]
    public function testMenuLateral(): void
    {
        $caixa = $this->abrir($this->primario)->filter(self::MODAL);

        $abas = $caixa->filter('.bjcf-grade > nav.bjcf-abas[aria-label="Seções das configurações"] > button.bjcf-aba');
        $nomes = ['Conta e segurança', 'Minha tela', 'Aparência', 'Escritório', 'Ajuda e privacidade'];
        self::assertSame($nomes, $abas->each(static fn (Crawler $a): string => trim($a->filter('button > span')->text())));
        self::assertSame($nomes, $abas->each(static fn (Crawler $a): string => (string) $a->attr('aria-label')), 'no celular só o ícone aparece');
        self::assertSame(['bi bi-person-badge', 'bi bi-layout-text-window-reverse', 'bi bi-palette', 'bi bi-building', 'bi bi-life-preserver'], $abas->filter('button > i')->each(static fn (Crawler $i): string => (string) $i->attr('class')));
        self::assertSame(['true', 'false', 'false', 'false', 'false'], $abas->each(static fn (Crawler $a): string => (string) $a->attr('aria-current')));

        $paginas = $caixa->filter('.bjcf-painel > .bjcf-pagina');
        self::assertSame(['conta', 'tela', 'visual', 'escritorio', 'ajuda'], $paginas->each(static fn (Crawler $p): string => (string) $p->attr('data-bjcf-pagina')));
        self::assertSame($abas->each(static fn (Crawler $a): string => (string) $a->attr('data-bjcf-aba')), $paginas->each(static fn (Crawler $p): string => (string) $p->attr('data-bjcf-pagina')));
        self::assertSame(['conta'], $caixa->filter('.bjcf-painel > .bjcf-pagina:not([hidden])')->each(static fn (Crawler $p): string => (string) $p->attr('data-bjcf-pagina')));
        self::assertSame($nomes, $paginas->filter('.bjcf-pagina > .bjcf-pagina-topo > b')->each(static fn (Crawler $b): string => trim($b->text())));
        self::assertSame([
            'Quem você é no sistema e como a entrada é protegida.',
            'O que aparece para você: atalhos do topo e nomes das colunas.',
            'Cores, contraste e ajustes para leitura.',
            'Regras que valem para a conta inteira: módulos e integrações.',
            'Acesso guiado e o que o sistema guarda no navegador.',
        ], $paginas->filter('.bjcf-pagina > .bjcf-pagina-topo > span')->each(static fn (Crawler $t): string => trim($t->text())));
    }

    #[TestDox('cada seção fica na aba do desenho, como filha direta da página; nenhuma das que já existiam saiu')]
    public function testSecoesPorAba(): void
    {
        $caixa = $this->abrir($this->primario)->filter(self::MODAL);

        $secoes = [];
        foreach ($caixa->filter('.bjcf-painel > .bjcf-pagina') as $no) {
            $pagina = new Crawler($no);
            $secoes[(string) $pagina->attr('data-bjcf-pagina')] = $pagina->filter('.bjcf-pagina > .bjcf-sec > .bjcf-t')->each(static fn (Crawler $t): string => trim($t->text()));
        }
        self::assertSame([
            'conta' => ['CONTA', 'SEGURANÇA DA ENTRADA'],
            'tela' => ['MENU SUPERIOR', 'NOMES DAS COLUNAS DO EXPEDIENTE'],
            'visual' => ['CORES E CONTRASTE'],
            'escritorio' => ['MÓDULOS DO ESCRITÓRIO', 'INTEGRAÇÕES'],
            'ajuda' => ['ACESSO GUIADO', 'PRIVACIDADE E COOKIES'],
        ], $secoes);
        self::assertStringNotContainsString('flutuantes', $caixa->text(), 'os atalhos flutuantes do desenho ainda não existem');
    }

    #[TestDox('PRIVACIDADE E COOKIES: o texto do desenho e o botão que abre a janela de cookies que já existe')]
    public function testPrivacidadeECookies(): void
    {
        $tela = $this->abrir($this->primario);
        $sec = $tela->filter(self::PAGINA . ' > [data-bjcf-sec="cookies"]');

        self::assertSame('Escolha o que o BlueJus pode guardar neste aparelho: funcionalidade, análise de uso e marketing. Os essenciais ficam sempre ativos.', trim($sec->filter('.bjcf-linha > span')->text()));
        self::assertSame('Preferências de cookies', trim($sec->filter('.bjcf-linha > button[data-bj-cookies][data-bjcf-cookies]')->text()));
        self::assertCount(1, $sec->filter('button > i.bi-shield-check'));
        self::assertCount(1, $tela->filter('script[src*="/js/cookies.js"]'));
    }

    #[TestDox('MENU SUPERIOR: os atalhos aparecem na ordem do desenho, cada um com caixa, ícone e setas; só expediente e demandas dispensam permissão')]
    public function testAtalhosNaOrdemPadrao(): void
    {
        $crawler = $this->abrir($this->primario);

        $itens = $crawler->filter(self::MODAL . ' [data-bjcf-lista] > .bjcf-item');
        $chaves = $itens->each(static fn (Crawler $i): string => (string) $i->attr('data-k'));
        self::assertGreaterThanOrEqual(2, count($chaves));
        $esperada = array_values(array_intersect(self::ORDEM_PADRAO, $chaves));
        self::assertSame($esperada, $chaves, 'a ordem é a do desenho (filtrada pelo que a pessoa pode abrir)');
        self::assertContains('expediente', $chaves);
        self::assertContains('agenda', $chaves, 'o perfil de sistema abre os módulos');

        $marcados = $itens->filter('.bjcf-item > label > input[type="checkbox"][checked]')->each(static fn (Crawler $c): string => (string) $c->attr('data-on'));
        self::assertSame(array_values(array_intersect(['expediente', 'demandas', 'metas', 'push', 'assinatura', 'agenda', 'trabalho', 'whatsapp'], $chaves)), $marcados, 'marcados por padrão: os 7 do desenho e o WhatsApp');
        self::assertCount(0, $itens->filter('.bjcf-item > label > i.bi'), 'desenho: só caixa e nome, sem ícone');
        self::assertCount(count($chaves), $itens->filter('.bjcf-item > button[data-up] > i.bi-chevron-up'));
        self::assertCount(count($chaves), $itens->filter('.bjcf-item > button[data-dn] > i.bi-chevron-down'));
    }

    #[TestDox('atalho a que a pessoa não tem acesso some da lista; com a permissão do módulo, volta')]
    public function testAtalhoSemAcessoSome(): void
    {
        $semAcesso = $this->chavesDaLista($this->abrir($this->secundario));
        self::assertContains('expediente', $semAcesso);
        self::assertContains('demandas', $semAcesso);
        self::assertNotContains('agenda', $semAcesso);
        self::assertNotContains('push', $semAcesso);

        $permissao = $this->em->getRepository(Permission::class)->findOneBy(['code' => 'modules.agenda.view']);
        if ($permissao === null) {
            $permissao = (new Permission())->setCode('modules.agenda.view')->setDescription('agenda')->setGroup('modules');
            $this->em->persist($permissao);
        }
        $vinculo = (new TenantRolePermission())->setTenantRole($this->perfilSecundario)->setPermission($permissao);
        $this->em->persist($vinculo);
        $this->perfilSecundario->getTenantRolePermissions()->add($vinculo);
        $this->em->flush();

        $comAgenda = $this->chavesDaLista($this->abrir($this->secundario));
        self::assertContains('agenda', $comAgenda);
        self::assertNotContains('push', $comAgenda);
    }

    #[TestDox('CONTA: "Trocar de conta" para todos e "Minha conta" só para o primário; ambos abrem as abas do modal Conta do escritório')]
    public function testSecaoConta(): void
    {
        $sec = '[data-bjcf-sec="conta"] .bjcf-linha > ';
        $secundario = $this->abrir($this->secundario);
        self::assertCount(1, $secundario->filter(self::MODAL . ' ' . $sec . 'button[data-mu-conta="trocar"]'));
        self::assertCount(0, $secundario->filter(self::MODAL . ' ' . $sec . 'button[data-mu-conta="conta"]'));

        $primario = $this->abrir($this->primario);
        self::assertCount(1, $primario->filter(self::MODAL . ' ' . $sec . 'button[data-mu-conta="conta"]'));
        self::assertCount(1, $primario->filter('#modalContaEscritorio [data-mu-aba="conta"]'));
    }

    #[TestDox('INTEGRAÇÕES: só o primário vê a seção do FinBlue; o secundário não a recebe no HTML')]
    public function testIntegracoesSoDoPrimario(): void
    {
        $secundario = $this->abrir($this->secundario);
        self::assertCount(0, $secundario->filter(self::MODAL . ' [data-bjcf-sec="integracoes"]'));
        self::assertCount(0, $secundario->filter('[data-bjcf-fb]'));

        $primario = $this->abrir($this->primario);
        self::assertCount(1, $primario->filter(self::PAGINA . ' > [data-bjcf-sec="integracoes"]'));
    }

    #[TestDox('INTEGRAÇÕES: textos do desenho, botões de cada estado, rotas da tela e o aviso do segredo de justiça; sem o botão Simular do protótipo')]
    public function testIntegracoesTextosDoDesenho(): void
    {
        $sec = $this->abrir($this->primario)->filter(self::PAGINA . ' > [data-bjcf-sec="integracoes"]');

        self::assertStringStartsWith('O BlueJus cuida das pastas e o FinBlue cuida do financeiro.', trim($sec->filter('.bjcf-sec > .bjcf-fb-texto')->text()));
        $cartao = $sec->filter('.bjcf-sec > .bjcf-fb[data-fbcard]');
        self::assertCount(1, $cartao);
        self::assertSame('/perfil/configuracoes/finblue', $cartao->attr('data-url'));
        self::assertSame('/perfil/configuracoes/finblue/codigo', $cartao->attr('data-url-codigo'));
        self::assertSame('/perfil/configuracoes/finblue/desvincular', $cartao->attr('data-url-desvincular'));
        self::assertSame('FinBlue', trim($cartao->filter('.bjcf-fb-cab > .bjcf-fb-nome > b')->text()));
        self::assertCount(1, $cartao->filter('.bjcf-fb-cab > .bjcf-fb-icone > i.bi-cash-coin'));
        self::assertSame('Vincular ao FinBlue', trim($cartao->filter('.bjcf-fb-cab > button[data-fb="vincular"]')->text()));
        self::assertSame('Código de vínculo, de uso único', trim($cartao->filter('.bjcf-fb-codigo > .bjcf-fb-rotulo')->text()));
        self::assertSame('Copiar', trim($cartao->filter('.bjcf-fb-codigo button[data-fb="copiar"]')->text()));
        self::assertStringContainsString('Expira em', $cartao->filter('.bjcf-fb-codigo > .bjcf-fb-instrucao[data-fb-com-codigo]')->text());
        self::assertCount(1, $cartao->filter('.bjcf-fb-codigo > .bjcf-fb-instrucao > b[data-fbt]'));
        self::assertSame('Sincronizar agora', trim($cartao->filter('[data-fb-acoes] > button[data-fb="sincronizar"]')->text()));
        self::assertSame('Desvincular', trim($cartao->filter('[data-fb-acoes] > button[data-fb="desvincular"]')->text()));
        self::assertStringStartsWith('A integração será desligada.', trim($cartao->filter('[role="alertdialog"][data-fb-confirma]')->text()));
        self::assertSame('Manter vínculo', trim($cartao->filter('[data-fb-confirma] button[data-fb="manter"]')->text()));
        self::assertSame('Código copiado.', $cartao->attr('data-msg-copiado'));
        self::assertSame('Pasta em segredo de justiça não sai pela integração.', trim($sec->filter('.bjcf-sec > .bjcf-fb-info')->text()));
        self::assertStringNotContainsString('Simular', $sec->text());
        self::assertStringNotContainsString('Demonstração', $sec->text());
        // Os documentos da pasta entraram com a B1 do FinBlue (spec docs-pasta-finblue-1512); o bloco é conferido em IntegracaoFinblueControllerTest.
        self::assertCount(1, $cartao->filter('[data-fb-mostra="vinculado"] > .bjcf-fb-docs[data-fbdocs]'));
    }

    #[TestDox('ACESSO GUIADO: data-attributes com o estado padrão (os antigos e o JSON dos 3 níveis), o nome da pessoa, caixa marcada e botão Abrir acesso guiado com o capelo')]
    public function testEstadoPadraoDoGuia(): void
    {
        $crawler = $this->abrir($this->primario);

        $raiz = $crawler->filter('body #bjcf-ov');
        self::assertSame('0', $raiz->attr('data-guia-nao'));
        self::assertSame('0', $raiz->attr('data-guia-fim'));
        self::assertSame('0', $raiz->attr('data-guia-fonte'));
        self::assertSame('/perfil/configuracoes/atalhos', $raiz->attr('data-url-atalhos'));
        self::assertSame('/perfil/configuracoes/guia', $raiz->attr('data-url-guia'));
        self::assertNotNull(json_decode((string) $raiz->attr('data-guia-links'), true)['expediente'] ?? null);
        $secao = $crawler->filter(self::PAGINA . ' > [data-bjcf-sec="guia"]');
        self::assertSame('Abrir acesso guiado', trim($secao->filter('button[data-bjcf-guia]')->text()));
        self::assertCount(1, $secao->filter('button[data-bjcf-guia] > i.bi-mortarboard'));
        self::assertSame(EstadoDoGuia::padrao(), json_decode((string) $raiz->attr('data-guia-estado'), true));
        self::assertSame('Primário Config', $raiz->attr('data-guia-nome'));
        self::assertCount(1, $secao->filter('label.bjcf-check > input[data-bjcf-guia-auto][checked]'));
    }

    #[TestDox('depois de gravado, o estado do guia volta nos data-attributes e a caixa fica desmarcada; outra pessoa segue no padrão')]
    public function testEstadoGravadoDoGuia(): void
    {
        $crawler = $this->abrir($this->primario);
        $token = (string) $crawler->filter('meta[name="csrf-token"]')->attr('content');
        $this->client->request('POST', '/perfil/configuracoes/guia', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], '{"nao":true,"fonte":2}');
        self::assertResponseIsSuccessful();

        $this->client->request('POST', '/perfil/configuracoes/guia', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], '{"trat":"Dra.","av":{"passo":6}}');
        self::assertResponseIsSuccessful();

        $raiz = $this->abrir($this->primario)->filter('body #bjcf-ov');
        $estado = json_decode((string) $raiz->attr('data-guia-estado'), true);
        self::assertSame('Dra.', $estado['trat']);
        self::assertSame(6, $estado['av']['passo']);
        self::assertTrue($estado['nao']);
        self::assertSame('1', $raiz->attr('data-guia-nao'));
        self::assertSame('2', $raiz->attr('data-guia-fonte'));
        self::assertCount(0, $raiz->filter('input[data-bjcf-guia-auto][checked]'));

        $outro = $this->abrir($this->secundario)->filter('body #bjcf-ov');
        self::assertSame('0', $outro->attr('data-guia-nao'));
        self::assertSame('0', $outro->attr('data-guia-fonte'));
    }

    #[TestDox('entradas do acesso guiado: o capelo na barra do topo, antes do sino, e o item Acesso guiado logo abaixo de Configurações no menu do perfil, com o selo treinamento')]
    public function testEntradasDoGuia(): void
    {
        $crawler = $this->abrir($this->primario);

        $capelo = $crawler->filter('.navtop-action > button.navtop-action-btn.bj-guia-topo[data-bj-guia]');
        self::assertCount(1, $capelo);
        self::assertCount(1, $capelo->filter('i.bi-mortarboard'));
        self::assertSame('Acesso guiado', $capelo->attr('aria-label'));
        self::assertSame('Acesso guiado: conhecer o sistema e treinar um atendimento', $capelo->attr('data-tip'));
        $acaoDoCapelo = $capelo->closest('.navtop-action');
        self::assertNotNull($acaoDoCapelo);
        $depois = $acaoDoCapelo->nextAll()->first();
        self::assertCount(1, $depois->filter('#notificacaoDropdownToggle'), 'o sino vem logo depois do capelo');

        $item = $crawler->filter('[data-bj-cfg] + button.mu-item[data-bj-guia]');
        self::assertCount(1, $item, 'Acesso guiado fica logo abaixo de Configurações');
        self::assertCount(1, $item->filter('i.bi-mortarboard'));
        self::assertSame('Acesso guiado', trim($item->filter('.mu-item-titulo')->text()));
        self::assertSame('treinamento', trim($item->filter('.mu-item-selo-guia')->text()));
    }

    #[TestDox('o Expediente traz o marcador data-guia-auto (só ele abre o guia sozinho); o Meu Perfil não')]
    public function testMarcadorDoExpediente(): void
    {
        $this->logarComTenant($this->client, $this->primario, $this->tenant);
        $expediente = $this->client->request('GET', '/expediente');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $expediente->filter('[data-guia-auto]'));

        $perfil = $this->client->request('GET', '/perfil');
        self::assertCount(0, $perfil->filter('[data-guia-auto]'));
    }

    #[TestDox('barra do topo: sai da preferência (ordem e marcas), filho direto da .navtop-subnav; atalho desligado ou sem acesso não aparece')]
    public function testBarraDoTopo(): void
    {
        $crawler = $this->abrir($this->primario);
        $lista = $this->chavesDaLista($crawler);
        $padrao = array_values(array_intersect(['expediente', 'demandas', 'metas', 'push', 'assinatura', 'agenda', 'trabalho'], $lista));
        self::assertSame($padrao, $this->chavesDaBarra($crawler), 'padrão: os marcados do desenho que a pessoa pode abrir');
        self::assertContains('agenda', $padrao);
        self::assertSame('/agenda', $crawler->filter('nav .navtop-subnav > a[data-atalho="agenda"]')->attr('href'));
        self::assertSame('Compromissos, audiências e prazos', $crawler->filter('nav .navtop-subnav > a[data-atalho="agenda"]')->attr('data-tip'));
        $this->client->request('GET', '/expediente');
        self::assertCount(1, $this->client->getCrawler()->filter('nav .navtop-subnav > a.active[data-atalho="expediente"]'), 'realce da tela aberta');

        $token = (string) $crawler->filter('meta[name="csrf-token"]')->attr('content');
        $this->client->request('POST', '/perfil/configuracoes/atalhos', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], '{"atalhos":[{"k":"agenda","on":true},{"k":"expediente","on":true},{"k":"demandas","on":false}]}');
        self::assertResponseIsSuccessful();

        $gravado = $this->abrir($this->primario);
        self::assertSame(array_values(array_intersect(['agenda', 'expediente', 'metas', 'push', 'assinatura', 'trabalho'], $lista)), $this->chavesDaBarra($gravado), 'ordem gravada; o desligado some; os que faltaram entram no fim com a marca do padrão');
        self::assertCount(1, $gravado->filter('nav .navtop-subnav > a[data-atalho="demandas"][hidden]'), 'o desligado fica na barra escondido, para o modal ligar na hora');
        self::assertSame(['agenda', 'expediente', 'demandas'], array_slice($this->chavesDaLista($gravado), 0, 3), 'a lista do modal segue a mesma ordem');

        $secundario = $this->chavesDaBarra($this->abrir($this->secundario));
        self::assertSame(['expediente', 'demandas'], $secundario, 'sem permissão dos módulos: só o que dispensa permissão; a preferência é por pessoa');

        // Só a Agenda ligada, mas sem acesso a ela: a barra não fica vazia, volta aos marcados do padrão que a pessoa abre.
        $tokenSec = (string) $this->abrir($this->secundario)->filter('meta[name="csrf-token"]')->attr('content');
        $this->client->request('POST', '/perfil/configuracoes/atalhos', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $tokenSec], '{"atalhos":[{"k":"agenda","on":true},{"k":"expediente","on":false},{"k":"demandas","on":false}]}');
        self::assertResponseIsSuccessful();
        self::assertSame(['expediente', 'demandas'], $this->chavesDaBarra($this->abrir($this->secundario)));
    }

    #[TestDox('CORES E CONTRASTE: textos, 3+3 botões do desenho com Padrão e Desligado marcados, amostra com 6 selos; sem ajuste o <html> não tem filtro')]
    public function testCoresPadrao(): void
    {
        $crawler = $this->abrir($this->primario);

        $sec = $crawler->filter(self::PAGINA . ' > [data-bjcf-sec="cores"]');
        self::assertStringContainsString('Vale só para você, em todas as telas.', $sec->filter('.bjcf-sec > .bjcf-texto-cores')->text());
        self::assertSame(['Intensidade das cores', 'Modo para daltonismo', 'Amostra'], $sec->filter('.bjcf-sec > .bjcf-rotulo')->each(static fn (Crawler $r): string => trim($r->text())));
        self::assertSame(['Padrão', 'Mais viva', 'Forte'], $sec->filter('.bjcf-sec > .bjcf-opcoes > button.bjcf-op[data-cor]')->each(static fn (Crawler $b): string => trim($b->text())));
        self::assertSame(['Desligado', 'Vermelho e verde', 'Azul e amarelo'], $sec->filter('.bjcf-sec > .bjcf-opcoes > button.bjcf-op[data-dalt]')->each(static fn (Crawler $b): string => trim($b->text())));
        self::assertSame('padrao', $sec->filter('button[data-cor][aria-pressed="true"]')->attr('data-cor'));
        self::assertSame('nao', $sec->filter('button[data-dalt][aria-pressed="true"]')->attr('data-dalt'));
        self::assertSame(['Atrasado', 'Atenção', 'Em dia', 'Em andamento', 'Master', 'Concluído'], $sec->filter('.bjcf-sec > .bjcf-amostra > span.bjcf-chip')->each(static fn (Crawler $c): string => trim($c->text())));

        self::assertCount(1, $crawler->filter('body > svg.bjcf-svg > filter#bjcf-dalt-vv'), 'o SVG dos filtros fica fora do modal');
        self::assertCount(1, $crawler->filter('body > svg.bjcf-svg > filter#bjcf-dalt-aa'));
        $html = $crawler->filter('html');
        self::assertNull($html->attr('data-bj-cor'));
        self::assertNull($html->attr('data-bj-dalt'));
        self::assertCount(1, $crawler->filter('head > link[href*="cores-e-contraste.css"]'));
    }

    #[TestDox('CORES E CONTRASTE gravado: o <html> traz data-bj-cor e data-bj-dalt em toda tela e o botão escolhido vem marcado; outra pessoa segue sem filtro')]
    public function testCoresGravadas(): void
    {
        $crawler = $this->abrir($this->primario);
        $token = (string) $crawler->filter('meta[name="csrf-token"]')->attr('content');
        $this->client->request('POST', '/perfil/configuracoes/cores', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], '{"cores":{"cor":"forte","dalt":"vv"}}');
        self::assertResponseIsSuccessful();

        $perfil = $this->abrir($this->primario);
        self::assertSame('forte', $perfil->filter('html')->attr('data-bj-cor'));
        self::assertSame('vv', $perfil->filter('html')->attr('data-bj-dalt'));
        self::assertSame('forte', $perfil->filter(self::MODAL . ' button[data-cor][aria-pressed="true"]')->attr('data-cor'));
        self::assertSame('vv', $perfil->filter(self::MODAL . ' button[data-dalt][aria-pressed="true"]')->attr('data-dalt'));

        $expediente = $this->client->request('GET', '/expediente');
        self::assertSame('forte', $expediente->filter('html')->attr('data-bj-cor'), 'vale em todas as telas');

        $outro = $this->abrir($this->secundario);
        self::assertNull($outro->filter('html')->attr('data-bj-cor'));
        self::assertNull($outro->filter('html')->attr('data-bj-dalt'));
    }

    #[TestDox('NOMES DAS COLUNAS: texto do desenho e 9 campos na ordem do desenho, rótulo em maiúsculas, placeholder com o nome padrão e campo vazio sem ajuste')]
    public function testColunasPadrao(): void
    {
        $sec = $this->abrir($this->primario)->filter(self::PAGINA . ' > [data-bjcf-sec="colunas"]');

        self::assertStringContainsString('por exemplo "Réu/Parte" por "Parte contrária". Deixe em branco para manter o nome padrão.', $sec->filter('.bjcf-sec > .bjcf-texto-colunas')->text());
        $campos = $sec->filter('.bjcf-sec > .bjcf-colunas > label.bjcf-coluna > input[data-col]');
        self::assertSame(['nup', 'cliente', 'reu', 'acao', 'prio', 'resp', 'metas', 'marc', 'sit'], $campos->each(static fn (Crawler $c): string => (string) $c->attr('data-col')));
        self::assertSame(['NUP', 'Cliente', 'Réu/Parte', 'Ação', 'Prioridade', 'Responsável', 'Metas', 'Marcadores', 'Situação'], $campos->each(static fn (Crawler $c): string => (string) $c->attr('placeholder')));
        self::assertSame(['NUP', 'CLIENTE', 'RÉU/PARTE', 'AÇÃO', 'PRIORIDADE', 'RESPONSÁVEL', 'METAS', 'MARCADORES', 'SITUAÇÃO'], $sec->filter('label.bjcf-coluna')->each(static fn (Crawler $l): string => trim($l->text())));
        self::assertSame(['24'], array_unique($campos->each(static fn (Crawler $c): string => (string) $c->attr('maxlength'))));
        self::assertSame([''], array_unique($campos->each(static fn (Crawler $c): string => (string) $c->attr('value'))));
    }

    #[TestDox('NOMES DAS COLUNAS gravado: o campo vem preenchido, o título da coluna na Lista e o cabeçalho do CSV usam o nome; outra pessoa segue com o padrão')]
    public function testColunasGravadas(): void
    {
        $crawler = $this->abrir($this->primario);
        $token = (string) $crawler->filter('meta[name="csrf-token"]')->attr('content');
        $this->client->request('POST', '/perfil/configuracoes/colunas', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], '{"colunas":{"reu":"Parte contrária","sit":"=Fase"}}');
        self::assertResponseIsSuccessful();

        $perfil = $this->abrir($this->primario);
        self::assertSame('Parte contrária', $perfil->filter(self::MODAL . ' input[data-col="reu"]')->attr('value'));

        // A tabela da Lista só aparece com ao menos uma pasta.
        PastaFactory::createOne(['tenant' => $this->em->find(Tenant::class, $this->tenant->getId()), 'criadoPor' => $this->em->find(User::class, $this->primario->getId())]);

        $expediente = $this->client->xmlHttpRequest('GET', '/expediente/painel/acervo-geral');
        self::assertResponseIsSuccessful();
        $reu = $expediente->filter('#tabelaPastas > thead > tr > th[data-col="reu"]');
        self::assertSame('Parte contrária', trim($reu->filter('.exp-th-rot')->text()));
        self::assertSame('Parte contrária', $reu->attr('data-nome'));
        self::assertSame('Réu/Parte', $reu->attr('data-nome-padrao'));
        $acao = $expediente->filter('#tabelaPastas > thead > tr > th[data-col="acao"]');
        self::assertSame('Ação', trim($acao->filter('.exp-th-rot')->text()));
        self::assertNull($acao->attr('data-nome'));

        $this->client->request('GET', '/expediente/exportar.csv?colunas=reu,acao,sit');
        self::assertResponseIsSuccessful();
        $cabecalho = explode("\r\n", ltrim((string) $this->client->getResponse()->getContent(), "\u{FEFF}"))[0];
        self::assertSame('NUP;"Parte contrária";Ação;"\'=Fase"', $cabecalho, 'nome livre vai entre aspas e sem fórmula');

        $outro = $this->abrir($this->secundario);
        self::assertSame('', (string) $outro->filter(self::MODAL . ' input[data-col="reu"]')->attr('value'));
    }

    /** @return list<string> */
    private function chavesDaBarra(Crawler $crawler): array
    {
        return $crawler->filter('nav .navtop-subnav > a.navtop-subnav-link:not([hidden])')->each(static fn (Crawler $a): string => (string) $a->attr('data-atalho'));
    }

    /** @return list<string> */
    private function chavesDaLista(Crawler $crawler): array
    {
        return $crawler->filter(self::MODAL . ' [data-bjcf-lista] > .bjcf-item')->each(static fn (Crawler $i): string => (string) $i->attr('data-k'));
    }

    private function abrir(User $usuario): Crawler
    {
        $this->logarComTenant($this->client, $usuario, $this->tenant);
        $crawler = $this->client->request('GET', '/perfil');
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function criarPerfil(string $nome, bool $sistema): TenantRole
    {
        $perfil = new TenantRole();
        $perfil->setTenant($this->tenant);
        $perfil->setName($nome);
        $perfil->setIsSystem($sistema);
        $this->em->persist($perfil);

        return $perfil;
    }

    private function criarUsuario(string $nome): User
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user = new User();
        $user->setEmail(uniqid('cfg_') . '@test.com');
        $user->setFullName($nome);
        $user->setRoles(['ROLE_USER']);
        $user->setIsActive(true);
        $user->setPassword($hasher->hashPassword($user, 'senha123'));
        $this->em->persist($user);

        return $user;
    }

    private function vincular(User $user, TenantRole $perfil): void
    {
        $vinculo = new UserTenant($user, $this->tenant);
        $vinculo->setTenantRole($perfil);
        $this->em->persist($vinculo);
    }
}
