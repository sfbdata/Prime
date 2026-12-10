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
 * M1 (desenho 03 VS 09.12.26), a Nova Pasta com cliente já cadastrado: a marcação de que o CSS e o JS dependem.
 * Aparência (cor, hover) é da comparação na tela; aqui só a estrutura e o que não pode voltar (datalist, overflow).
 */
#[CoversClass(ExpedienteController::class)]
final class NovaPastaClienteExistenteTelaTest extends JusPrimeWebTestCase
{
    #[TestDox('a janela traz as rotas da busca e do painel, a lista e o painel do desenho, os campos ocultos e a dica; o datalist saiu')]
    public function testModalDaNovaPasta(): void
    {
        $client = static::createClient();
        $this->entrar($client);

        $crawler = $client->request('GET', '/expediente');
        self::assertResponseIsSuccessful();

        $modal = $crawler->filter('#modalNovaPasta.exp-nova');
        self::assertCount(1, $modal);
        self::assertSame('/expediente/nova-pasta/clientes', $modal->attr('data-url-clientes'));
        self::assertSame('/expediente/nova-pasta/clientes/0', $modal->attr('data-url-cliente'));
        self::assertNotEmpty($modal->attr('data-url-sugestoes'), 'o aviso "mesmo cadastro" segue pelas sugestões');

        self::assertCount(0, $crawler->filter('#expNovaClientes'), 'o datalist saiu, a lista é a do desenho');
        self::assertCount(0, $crawler->filter('#modal_nome_cliente[list]'));

        $campo = $crawler->filter('#modalNovaPasta .exp-nova-corpo > .exp-nova-campo--cliente');
        self::assertCount(1, $campo);
        self::assertCount(1, $campo->filter('> input#modal_nome_cliente[autocomplete="off"][required]'));
        self::assertCount(1, $campo->filter('> .exp-nova-lista.js-nova-lista[hidden]'), 'a lista fica dentro do campo (âncora do absolute)');
        self::assertCount(1, $campo->filter('> .exp-nova-homonimo.js-nova-homonimo[hidden]'));
        self::assertCount(1, $campo->filter('> .exp-nova-existe.js-nova-existe[hidden]'), 'o aviso "mesmo cadastro" continua');
        self::assertCount(1, $crawler->filter('#modalNovaPasta .exp-nova-corpo > .exp-nova-painel.js-nova-painel[hidden]'));

        self::assertCount(1, $crawler->filter('#form-nova-pasta-modal > input[type="hidden"][name="cliente_id"]'));
        self::assertCount(1, $crawler->filter('#form-nova-pasta-modal > input[type="hidden"][name="cliente_digitos"]'));
        self::assertCount(1, $crawler->filter('#modalNovaPasta .exp-nova-rodape > .exp-nova-dica.js-nova-dica[hidden]'));
    }

    #[TestDox('o JS monta a lista (ícones, selo, sem cadastro), o painel com a conferência e espera 250 ms; o POST leva o token ajax')]
    public function testJsDaLista(): void
    {
        $js = $this->ler('public/js/expediente-lista.js');
        self::assertStringContainsString("'bi-building' : 'bi-person-badge'", $js);
        self::assertStringContainsString("'bi-folder'", $js);
        self::assertStringContainsString("'exp-nova-selo'", $js);
        self::assertStringContainsString("'exp-nova-painel-cab'", $js);
        self::assertStringContainsString("icone('bi-shield-check')", $js);
        self::assertStringContainsString("icone('bi-magic')", $js);
        self::assertStringContainsString("'/conferir'", $js);
        self::assertStringContainsString("'X-CSRF-Token'", $js);
        self::assertStringContainsString("meta[name=\"csrf-token\"]", $js);
        self::assertStringContainsString('}, 250);', $js);
        self::assertStringContainsString('.slice(0, 3)', $js);
        self::assertStringContainsString("form.elements.cliente_id", $js);
        self::assertStringNotContainsString('expNovaClientes', $js);
        self::assertStringContainsString('function avisar(texto, ms)', $js);
    }

    #[TestDox('o aviso de pasta criada leva o cadastro aproveitado e os outros ouvintes de exp:pasta-criada continuam com nup e cliente')]
    public function testEventoDaPastaCriada(): void
    {
        $modal = $this->ler('templates/_partials/modal_nova_pasta.html.twig');
        self::assertStringContainsString('clienteId: comCliente ? escolhido.value', $modal);
        self::assertStringContainsString('pastasAproveitadas:', $modal);
        self::assertStringContainsString("fd.append(campo, c.value)", $modal, 'o "criar mesmo assim" reenvia o cadastro e a conferência');

        $index = $this->ler('templates/expediente/index.html.twig');
        self::assertStringContainsString('window.ExpAviso(texto, 5200)', $index);

        self::assertStringContainsString('e.detail.nup', $this->ler('public/js/demandas-lista.js'));
        self::assertStringContainsString('e.detail.nup', $this->ler('public/js/expediente-nova-pasta-push.js'));
    }

    #[TestDox('CSS: a lista passa da caixa (sem overflow no .modal-content) e os blocos exp-nova-* do desenho existem')]
    public function testCss(): void
    {
        $css = $this->ler('public/css/expediente-lista-12.css');
        self::assertMatchesRegularExpression('/^\.exp-nova \.modal-content \{[^}]*\}/m', $css);
        preg_match('/^\.exp-nova \.modal-content \{([^}]*)\}/m', $css, $m);
        self::assertStringNotContainsString('overflow', $m[1], 'D17: a lista absoluta passa da caixa');
        self::assertStringContainsString('.exp-nova-lista { position: absolute; top: 100%; left: 0; right: 0; z-index: 12; margin-top: 4px; background: #fff; border: 1px solid #c9d6df; border-radius: 4px; box-shadow: 0 12px 30px rgba(15,32,43,.2); max-height: 268px; overflow: auto; }', $css);
        self::assertStringContainsString('.exp-nova-painel { border: 1px solid #cfe0ea; border-left: 4px solid #0a6fa0; background: #f7fbfd; border-radius: 4px; padding: 12px 14px;', $css);
        self::assertStringContainsString('.exp-nova-selo { font-size: 10.5px; font-weight: bold; color: #8a6200; background: #fdf3dc; border-radius: 3px; padding: 3px 6px; white-space: nowrap; }', $css);
        self::assertStringContainsString('.exp-nova-conf.is-ok { border-color: #1e7b45; }', $css);
        self::assertStringContainsString('.exp-nova-conf.is-erro { border-color: #c0392b; }', $css);
    }

    private function ler(string $arquivo): string
    {
        return (string) file_get_contents(static::getContainer()->getParameter('kernel.project_dir') . '/' . $arquivo);
    }

    private function entrar($client): array
    {
        $container = static::getContainer();
        $em        = $container->get(EntityManagerInterface::class);
        $hasher    = $container->get(UserPasswordHasherInterface::class);

        $tenant = new Tenant();
        $tenant->setName('Tenant Nova Pasta ' . uniqid());
        $em->persist($tenant);

        $user = new User();
        $user->setEmail('nova_pasta_' . uniqid() . '@test.com');
        $user->setFullName('Admin Nova Pasta');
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

        return [$user, $tenant];
    }
}
