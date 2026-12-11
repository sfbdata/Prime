<?php

declare(strict_types=1);

namespace App\Tests\Expediente\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Expediente\Controller\ExpedienteController;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * M1.5: conferência do CSS do Expediente contra o desenho "03 - EXPEDIENTE - VS 09.12.26". A tela carrega os
 * arquivos certos e eles têm os valores do desenho (cabeçalho de 61px com fontes menores, `@media (max-width:900px)`,
 * coluna NUP com `gap:2px`, menu de contexto com `max-height` e botão fechar, bloco da I.A. em `top:calc(50% + 104px)`).
 * Aparência é da comparação na tela.
 */
#[CoversClass(ExpedienteController::class)]
final class ExpedienteDesenho03CssM15TelaTest extends JusPrimeWebTestCase
{
    private static function ler(string $arquivo): string
    {
        return (string) preg_replace('/\s+/', ' ', (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(__DIR__ . '/../../../' . $arquivo)));
    }

    #[TestDox('a tela carrega o CSS e o JS que levam os valores do desenho 03 VS 09.12.26')]
    public function testTelaCarregaOsArquivos(): void
    {
        $client = static::createClient();
        $this->entrar($client);

        $crawler = $client->request('GET', '/expediente');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('link[href$="/css/expediente-lista.css"]'));
        self::assertCount(1, $crawler->filter('script[src$="/js/expediente-lista.js"]'));
        self::assertStringContainsString('exp-body', (string) $crawler->filter('body')->attr('class'));
    }

    #[TestDox('cabeçalho de 61px (não 72px) com nome em 14px e papel em 9,5px (dc L.67, 75)')]
    public function testCabecalho(): void
    {
        $css = self::ler('public/css/app.css');
        self::assertMatchesRegularExpression('/--header-height:\s*61px;/', $css);
        self::assertDoesNotMatchRegularExpression('/--header-height:\s*72px;/', $css);
        self::assertStringContainsString('.navtop-username { display: block !important; font-size: 14px;', $css);
        self::assertStringContainsString('.navtop-user-papel { display: block; font-size: 9.5px; letter-spacing: .5px; opacity: .9;', $css);
    }

    #[TestDox('@media (max-width: 900px): título, corpo, tabela de 900px e cabeçalho sem acompanhar a rolagem (dc L.64)')]
    public function testMedia900(): void
    {
        $css = self::ler('public/css/expediente-lista-12.css');
        $i = strpos($css, '@media (max-width: 900px) { .exp-body:where(:not(.exp-demandas)) .app-content-header');
        self::assertNotFalse($i);
        $bloco = substr($css, $i, 1400);
        foreach ([
            'section.content-header { padding-top: 16px; }',
            '.app-content { padding-left: 10px; padding-right: 10px; padding-bottom: 24px; }',
            'section.content { padding-top: 12px; }',
            '{ gap: 12px; }',
            '#tabelaPastas { min-width: 900px; }',
            '#tabelaPastas thead { position: static; transform: none !important; }',
        ] as $trecho) {
            self::assertStringContainsString($trecho, $bloco);
        }
    }

    #[TestDox('coluna NUP: gap de 2px entre o número e os botões (dc L.225)')]
    public function testNupGap(): void
    {
        self::assertStringContainsString(
            '.exp-body:where(:not(.exp-demandas)) #tabelaPastas td[data-col="nup"] > .exp-nup-cel { column-gap: 2px; }',
            self::ler('public/css/expediente-lista-12.css'),
        );
    }

    #[TestDox('bloco da I.A. em top:calc(50% + 104px) (dc L.133)')]
    public function testBlocoDaIa(): void
    {
        $css = self::ler('public/css/expediente-lista-12.css');
        self::assertStringContainsString('.exp-ai-fx-rotulo { position: absolute; top: calc(50% + 104px);', $css);
        self::assertStringNotContainsString('calc(50% + 124px)', $css);
    }

    #[TestDox('menu de contexto: max-height de 100vh - 16px com rolagem e botão fechar de 24x24 só no menu da linha (dc L.465-466)')]
    public function testMenuDeContexto(): void
    {
        $css = self::ler('public/css/expediente-lista.css');
        self::assertStringContainsString('.exp-ctx { position: fixed; z-index: 2147483000; width: 250px; max-width: calc(100vw - 16px); max-height: calc(100vh - 16px); overflow: auto;', $css);
        self::assertStringContainsString('.exp-ctx-fechar { width: 24px; height: 24px;', $css);
        self::assertStringContainsString('border: 1px solid #c9d6df; border-radius: 4px; background: #eef2f5;', $css);
        self::assertStringContainsString('.exp-ctx-fechar:hover, .exp-ctx-fechar:focus-visible { background: #3b8fc2; border-color: #3b8fc2; color: #fff;', $css);

        $js = self::ler('public/js/expediente-lista.js');
        self::assertStringContainsString("if (!variante && !document.body.classList.contains('exp-demandas')) { cab.classList.add('exp-ctx-titulo--com-fechar');", $js);
        self::assertStringContainsString("fx.className = 'exp-ctx-fechar';", $js);
        self::assertStringContainsString("fx.setAttribute('aria-label', BJ_T.t('expediente.js.lista.menu.fechar'));", $js);
        self::assertStringContainsString("fx.addEventListener('click', function (ev) { ev.stopPropagation(); fechar(true); });", $js);
        self::assertStringContainsString("fi.className = 'bi bi-x-lg';", $js);

        foreach (['pt_BR' => 'Fechar', 'en' => 'Close'] as $idioma => $texto) {
            $yaml = (string) file_get_contents(__DIR__ . '/../../../translations/expediente/messages+intl-icu.' . $idioma . '.yaml');
            self::assertMatchesRegularExpression('/titulo_com_nome: [^\n]+\n\s+fechar: ' . $texto . '\n/', $yaml, $idioma);
        }
    }

    private function entrar($client): void
    {
        $container = static::getContainer();
        $em        = $container->get(EntityManagerInterface::class);
        $hasher    = $container->get(UserPasswordHasherInterface::class);

        $tenant = new Tenant();
        $tenant->setName('Tenant M15 ' . uniqid());
        $em->persist($tenant);

        $user = new User();
        $user->setEmail('m15_' . uniqid() . '@test.com');
        $user->setFullName('Admin M15');
        $user->setRoles(['ROLE_USER']);
        $user->setIsActive(true);
        $user->setPassword($hasher->hashPassword($user, 'senha123'));
        $em->persist($user);

        $role = new TenantRole();
        $role->setTenant($tenant);
        $role->setName('Administrador ' . uniqid());
        $role->setIsSystem(true);
        $em->persist($role);

        $ut = new UserTenant($user, $tenant);
        $ut->setTenantRole($role);
        $em->persist($ut);
        $em->flush();

        $this->logarComTenant($client, $user, $tenant);
    }
}
