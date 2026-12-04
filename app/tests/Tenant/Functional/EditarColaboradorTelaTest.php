<?php

declare(strict_types=1);

namespace App\Tests\Tenant\Functional;

use App\Controller\TenantController;
use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Permission\ResourceAccess;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Edição do colaborador pelo desenho 20 (pedido M8.2, etapa 1; spec docs/specs/editar-colaborador-desenho-20.md):
 * botão de volta, cabeçalho .cab, abas .tabs, Perfil, Dados Pessoais e Acessos com os componentes do desenho,
 * arranjo por filho direto, e o que saiu da tela antiga (h1, abas e janelas do Bootstrap, lixeira).
 */
#[CoversClass(TenantController::class)]
final class EditarColaboradorTelaTest extends JusPrimeWebTestCase
{
    private KernelBrowser $client;
    private Tenant $tenant;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();

        $this->tenant = new Tenant();
        $this->tenant->setName('Escritório Edição ' . uniqid());
        $this->em()->persist($this->tenant);
        $this->em()->flush();

        $this->admin = $this->criarPessoa('Admin Edição', ['ROLE_SUPER_ADMIN']);
        $this->em()->persist(new UserTenant($this->admin, $this->tenant));
        $this->em()->flush();

        $this->logarComTenant($this->client, $this->admin, $this->tenant);
    }

    #[TestDox('Topo e cabeçalho do desenho: volta para Colaboradores, avatar, nome com lápis, e-mail · código, perfil e Ativo')]
    public function testCabecalhoDoDesenho(): void
    {
        $camila = $this->vincular($this->criarPessoa('Camila Tavares Costa'), '0007', $this->criarPerfil('Advogado (a)'));

        $tela = $this->abrir($camila);

        $volta = $tela->filter('.colab-ed > .colab-topo > a.b');
        self::assertCount(1, $volta);
        self::assertSame('/tenant/' . $this->tenant->getId() . '/users', $volta->attr('href'));
        self::assertSame('Colaboradores', trim($volta->text()));
        self::assertCount(1, $volta->filter('i.bi-arrow-left'));

        // A barra do topo mostra o nome da tela (moldura do #990), não "Tenants".
        self::assertSame('Colaboradores', trim($tela->filter('.navtop-page-title')->text()));

        $cab = $tela->filter('.colab-ed > section.colab-card > .cab');
        self::assertCount(1, $cab);
        self::assertSame('CT', trim($cab->filter('.cab > span.av')->text()));
        self::assertSame('Camila Tavares Costa', trim($cab->filter('.cab > .cab-id > .cab-nome > span')->text()));
        self::assertCount(1, $cab->filter('.cab > .cab-id > .cab-nome > button.cab-lapis[data-nome-abrir] > i.bi-pencil'));
        self::assertSame($camila->getEmail() . ' · código 0007', trim($cab->filter('.cab > .cab-id > .cab-sub')->text()));
        self::assertSame('Advogado (a)', trim($cab->filter('.cab > span.pfc')->text()));
        self::assertSame('Ativo', trim($cab->filter('.cab > span.et.et-ativo')->text()));

        // O lápis abre o form de nome no próprio cabeçalho (rota e token de antes); a janela do Bootstrap saiu.
        $formNome = $cab->filter('.cab > .cab-id > form.cab-nome-form[data-nome-form][hidden]');
        self::assertCount(1, $formNome);
        self::assertSame('/tenant/' . $this->tenant->getId() . '/user/' . $camila->getId() . '/edit-name', $formNome->attr('action'));
        self::assertCount(1, $formNome->filter('input.in[name="fullName"]'));

        // O que saiu: h1 da tela antiga, abas e janelas do Bootstrap de nome e remoção.
        self::assertCount(0, $tela->filter('section.content-header h1'));
        self::assertCount(0, $tela->filter('.nav-tabs, .nav-link'));
        self::assertCount(0, $tela->filter('#modalEditarNome, #modalConfirmarRemocao'));
    }

    #[TestDox('Abas .tabs na ordem do desenho, Perfil e Senha selecionada, ids e ?tab= de antes')]
    public function testAbasDoDesenho(): void
    {
        $pessoa = $this->vincular($this->criarPessoa('Bruno Lima'), '0008', null);

        $abas = $this->abrir($pessoa)->filter('.colab-ed > section.colab-card > .tabs[role="tablist"] > button[role="tab"]');

        self::assertSame(
            ['Perfil e Senha', 'Dados Pessoais', 'Acessos Específicos', 'Jornada Personalizada', 'Home Office', 'Batidas de Ponto', 'Justificativas', 'Horas pagas'],
            $abas->each(static fn (Crawler $b): string => trim($b->text())),
        );
        self::assertSame(
            ['perfil', 'dados-pessoais', 'acessos', 'escala', 'home-office', 'ponto', 'justificativas', 'horas-pagas'],
            $abas->each(static fn (Crawler $b): string => substr((string) $b->attr('id'), 4, -4)),
        );
        self::assertSame(
            ['true', 'false', 'false', 'false', 'false', 'false', 'false', 'false'],
            $abas->each(static fn (Crawler $b): string => (string) $b->attr('aria-selected')),
        );
        self::assertSame(
            ['bi-person', 'bi-person-vcard', 'bi-unlock', 'bi-clock', 'bi-house', 'bi-calendar-check', 'bi-calendar-x', 'bi-cash-coin'],
            $abas->each(static fn (Crawler $b): string => trim(str_replace('bi ', '', (string) $b->filter('i')->attr('class')))),
        );
    }

    #[TestDox('Perfil e Senha: seção VÍNCULO na grade, chave de Controladoria, senha opcional e rodapé do desenho')]
    public function testAbaPerfil(): void
    {
        $pessoa = $this->vincular($this->criarPessoa('Carla Souza'), '0009', null);

        $painel = $this->abrir($pessoa)->filter('#editUserTabsContent > #tab-perfil > section.colab-card');
        self::assertCount(1, $painel);

        $corpo = $painel->filter('section.colab-card > form#form-perfil-colaborador > .sc');
        self::assertSame(['VÍNCULO', 'ALTERAR SENHA (OPCIONAL)'], $corpo->filter('.sc > .st2')->each(static fn (Crawler $c): string => trim($c->text())));
        self::assertSame(
            ['Código do colaborador', 'Perfil', 'Cargo', 'Lotação', 'Data de admissão', 'Tipo de vínculo', 'Início do contrato', 'CNPJ'],
            $corpo->filter('.sc > .g2')->first()->filter('.g2 > label.f')->each(static fn (Crawler $l): string => trim((string) preg_replace('/\s+/', ' ', $l->getNode(0)->firstChild->textContent ?? ''))),
        );
        self::assertCount(8, $corpo->filter('.sc > .g2')->first()->filter('.g2 > label.f > .in'));
        self::assertSame('Define o que a pessoa vê e faz no sistema.', trim($corpo->filter('.g2 > label.f')->eq(1)->filter('small')->text()));
        self::assertCount(2, $corpo->filter('.sc > .g2')->last()->filter('.g2 > label.f > input.in[type="password"]'));
        self::assertSame('Preencha apenas se quiser alterar a senha.', trim($corpo->filter('.sc > .g2')->last()->filter('small')->text()));

        // Master logado: a Controladoria existe, como a chave .sw do desenho sobre o checkbox do form.
        $chave = $corpo->filter('.sc > label.sw');
        self::assertCount(1, $chave);
        self::assertCount(1, $chave->filter('label.sw > input.sw-caixa[type="checkbox"][role="switch"] + span.t > i'));

        // Confirmação do desligamento dentro da página, entre o corpo e o rodapé (com o substituto do sistema).
        $conf = $painel->filter('section.colab-card > .conf[role="alertdialog"][hidden] > form.conf-form');
        self::assertCount(1, $conf);
        self::assertSame('/tenant/' . $this->tenant->getId() . '/user/' . $pessoa->getId() . '/remover', $conf->attr('action'));
        self::assertCount(1, $conf->filter('label.f > select.in[name="substituto_id"]'));
        self::assertStringContainsString('Desligar Carla Souza do escritório? A pessoa perde o acesso na hora.', (string) preg_replace('/\s+/', ' ', $conf->filter('.conf-texto')->text()));
        self::assertSame(['Cancelar', 'Desligar'], $conf->filter('form > button.b.pq')->each(static fn (Crawler $b): string => trim($b->text())));

        $rodape = $painel->filter('section.colab-card > .rod');
        self::assertSame(
            ['Remover do escritório', 'Voltar', 'Salvar'],
            $rodape->filter('.rod > .b')->each(static fn (Crawler $b): string => trim($b->text())),
        );
        self::assertCount(1, $rodape->filter('.rod > button.b.pg[data-conf-abrir] > i.bi-person-dash'));
        self::assertCount(1, $rodape->filter('.rod > button.b.p[type="submit"][form="form-perfil-colaborador"]'));
        self::assertCount(1, $rodape->filter('.rod > span.rod-vao'));
    }

    #[TestDox('Dados Pessoais: seção IDENTIFICAÇÃO com os 5 campos, a nota de quem vê e o rodapé Voltar e Salvar')]
    public function testAbaDadosPessoais(): void
    {
        $pessoa = $this->vincular($this->criarPessoa('Diego Alves'), '0010', null);

        $form = $this->abrir($pessoa)->filter('#editUserTabsContent > #tab-dados-pessoais > section.colab-card > form');
        self::assertSame('/tenant/' . $this->tenant->getId() . '/user/' . $pessoa->getId() . '/dados-pessoais', $form->attr('action'));
        self::assertSame('IDENTIFICAÇÃO', trim($form->filter('form > .sc > .st2')->text()));
        self::assertCount(5, $form->filter('form > .sc > .g2 > label.f > .in'));
        self::assertStringContainsString('Dados pessoais ficam visíveis só para quem gerencia os colaboradores', $form->filter('form > .sc > .nota')->text());
        self::assertSame(['Voltar', 'Salvar'], $form->filter('form > .rod > .b')->each(static fn (Crawler $b): string => trim($b->text())));
    }

    #[TestDox('Acessos: vazio do desenho sem acesso; com acesso, tabela .tb e botão Retirar no lugar da lixeira')]
    public function testAbaAcessos(): void
    {
        $pessoa = $this->vincular($this->criarPessoa('Elisa Ramos'), '0011', null);

        $vazio = $this->abrir($pessoa)->filter('#editUserTabsContent > #tab-acessos > section.colab-card > .sc');
        self::assertSame('ACESSOS ESPECÍFICOS POR ITEM', trim($vazio->filter('.sc > .st2')->text()));
        self::assertSame('Nenhum acesso específico concedido. A pessoa segue apenas o que o perfil permite.', trim($vazio->filter('.sc > .vz')->text()));

        $acesso = new ResourceAccess();
        $acesso->setUser($pessoa);
        $acesso->setTenant($this->tenant);
        $acesso->setResourceType(ResourceAccess::RESOURCE_PASTA);
        $acesso->setResourceId(999999);
        $acesso->setCanView(true);
        $acesso->setCanEdit(true);
        $acesso->setGrantedBy($this->admin);
        $this->em()->persist($acesso);
        $this->em()->flush();

        $sc = $this->abrir($pessoa)->filter('#editUserTabsContent > #tab-acessos > section.colab-card > .sc');
        self::assertCount(0, $sc->filter('.sc > .vz'));
        self::assertSame(
            ['ITEM', 'TIPO', 'PERMISSÕES', 'CONCEDIDO POR', 'CONCEDIDO EM', ''],
            $sc->filter('.sc > table.tb > thead > tr > th')->each(static fn (Crawler $t): string => trim($t->text())),
        );
        $linha = $sc->filter('.sc > table.tb > tbody > tr');
        self::assertCount(1, $linha);
        self::assertSame('Ver, Editar', trim($linha->filter('td')->eq(2)->text()));
        self::assertSame('Admin Edição', trim($linha->filter('td')->eq(3)->text()));
        self::assertSame((new \DateTimeImmutable())->format('d/m/Y'), trim($linha->filter('td')->eq(4)->text()));
        $retirar = $linha->filter('td.tb-acao > form[data-confirma] > button.b.pq.pg[type="submit"]');
        self::assertSame('Retirar', trim($retirar->text()));
        self::assertCount(1, $retirar->filter('i.bi-trash3'));
        self::assertCount(0, $sc->filter('.bjp-ico, table.bjp-linhas'));
    }

    private function abrir(User $pessoa): Crawler
    {
        $tela = $this->client->request('GET', '/tenant/' . $this->tenant->getId() . '/user/' . $pessoa->getId() . '/edit-role');
        self::assertResponseIsSuccessful();

        return $tela;
    }

    /** @param list<string> $papeis */
    private function criarPessoa(string $nome, array $papeis = ['ROLE_USER']): User
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user = new User();
        $user->setEmail('edicao_' . uniqid() . '@test.com');
        $user->setFullName($nome);
        $user->setRoles($papeis);
        $user->setIsActive(true);
        $user->setPassword($hasher->hashPassword($user, 'senha123'));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function criarPerfil(string $nome): TenantRole
    {
        $perfil = new TenantRole();
        $perfil->setTenant($this->tenant);
        $perfil->setName($nome);
        $this->em()->persist($perfil);
        $this->em()->flush();

        return $perfil;
    }

    private function vincular(User $pessoa, string $codigo, ?TenantRole $perfil): User
    {
        $vinculo = new UserTenant($pessoa, $this->tenant);
        $vinculo->setCodigoFuncionario($codigo);
        if ($perfil !== null) {
            $vinculo->setTenantRole($perfil);
        }
        $this->em()->persist($vinculo);
        $this->em()->flush();

        return $pessoa;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
