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
 * M1 (desenho 03 VS 09.12.26), a Nova Pasta com cliente novo pelo documento: marcação, JS, CSS e toast.
 * Aparência (cor, hover) é da comparação na tela; aqui a estrutura e os valores copiados do desenho.
 */
#[CoversClass(ExpedienteController::class)]
final class NovaPastaClienteNovoTelaTest extends JusPrimeWebTestCase
{
    #[TestDox('a janela traz a rota do documento e os campos ocultos do documento e da confirmação, filhos diretos do form')]
    public function testModalDaNovaPasta(): void
    {
        $client = static::createClient();
        $this->entrar($client);

        $crawler = $client->request('GET', '/expediente');
        self::assertResponseIsSuccessful();

        $modal = $crawler->filter('#modalNovaPasta.exp-nova');
        self::assertCount(1, $modal);
        self::assertSame('/expediente/nova-pasta/documento', $modal->attr('data-url-documento'));
        self::assertCount(1, $crawler->filter('#form-nova-pasta-modal > input[type="hidden"][name="cliente_documento"]'));
        self::assertCount(1, $crawler->filter('#form-nova-pasta-modal > input[type="hidden"][name="cliente_mesma"]'));
        self::assertCount(1, $crawler->filter('#modalNovaPasta .exp-nova-corpo > .exp-nova-painel.js-nova-painel[hidden]'), 'o painel novo usa o lugar do painel do cadastro');
    }

    #[TestDox('o JS monta a linha Cadastrar e o painel novo: máscara, pesos do CNPJ, 250 ms, campos ocultos e a rota do documento')]
    public function testJs(): void
    {
        $js = $this->ler('public/js/expediente-lista.js');
        self::assertStringContainsString("'exp-nova-cadastrar'", $js);
        self::assertStringContainsString("icone('bi-person-plus')", $js);
        self::assertStringContainsString("icone('bi-x-circle-fill')", $js);
        self::assertStringContainsString("icone('bi-check-circle-fill')", $js);
        self::assertStringContainsString("icone('bi-exclamation-triangle-fill')", $js);
        self::assertStringContainsString("'000.000.000-00'", $js);
        self::assertStringContainsString("'$1.$2.$3/$4-$5'", $js);
        self::assertStringContainsString('[5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]', $js);
        self::assertStringContainsString('[6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2]', $js);
        self::assertStringContainsString("replace(/\\D/g, '')", $js);
        self::assertStringContainsString("data-url-documento", $js);
        self::assertStringContainsString('}, 250);', $js);
        self::assertStringContainsString('form.elements.cliente_documento', $js);
        self::assertStringContainsString('form.elements.cliente_mesma', $js);
        self::assertStringContainsString("doc.length > 11 ? 'CNPJ' : 'CPF'", $js);
        self::assertStringNotContainsString('maxLength = 14', $js);
    }

    #[TestDox('os textos do desenho estão literais nas traduções, sem travessão')]
    public function testTextos(): void
    {
        $t = $this->ler('translations/expediente/messages+intl-icu.pt_BR.yaml');
        foreach ([
            'Cadastrar “{nome}” como cliente novo',
            'Cliente novo: {nome}',
            'Dígitos não conferem. Confira o número digitado.',
            '{tipo} válido. O cliente nasce com este documento como chave.',
            'Este {tipo} já está cadastrado como {nome}, em {n} pastas.',
            'Este {tipo} já está cadastrado no escritório, num cliente que você não vê.',
            'É a mesma pessoa. Use o cadastro que já existe e aproveite a qualificação.',
            'O documento é o que identifica o cliente no sistema. Duas pessoas de mesmo nome ficam separadas por ele, e a qualificação de todas as pastas se junta por ele.',
            'Informe um CPF ou CNPJ válido.',
            'Marque a confirmação de que é a mesma pessoa.',
            'Cadastro novo pelo documento.',
            'Vinculada ao cadastro que já existia.',
        ] as $texto) {
            self::assertStringContainsString($texto, $t);
        }
        foreach (['pt_BR', 'en'] as $lingua) {
            $y = $this->ler('translations/expediente/messages+intl-icu.' . $lingua . '.yaml');
            self::assertStringContainsString('dica_cadastro_novo:', $y);
            self::assertStringContainsString('pasta_cliente_novo:', $y);
            self::assertStringContainsString('doc_oculto:', $y);
        }
    }

    #[TestDox('o evento da pasta criada leva clienteNovo e vinculado, o reenvio da duplicada leva os campos novos e o toast tem as duas frases')]
    public function testEventoEToast(): void
    {
        $modal = $this->ler('templates/_partials/modal_nova_pasta.html.twig');
        self::assertStringContainsString('clienteNovo: json.clienteNovo', $modal);
        self::assertStringContainsString('vinculado: !!json.vinculado', $modal);
        self::assertStringContainsString("'cliente_documento', 'cliente_mesma'", $modal);

        $index = $this->ler('templates/expediente/index.html.twig');
        self::assertStringContainsString('e.detail.clienteNovo', $index);
        self::assertStringContainsString('e.detail.vinculado', $index);
        self::assertStringContainsString('window.ExpAviso(texto, 5200)', $index);
    }

    #[TestDox('CSS: valores do desenho para a linha Cadastrar, o painel novo, o campo, o duplicado e o D7')]
    public function testCss(): void
    {
        $css = $this->ler('public/css/expediente-lista-12.css');
        self::assertStringContainsString('.exp-nova-lista > .exp-nova-cadastrar { width: 100%; display: flex; align-items: center; gap: 9px; padding: 10px 12px; border: none; background: #f7fbfd; font: inherit; font-size: 13px; color: #0a6fa0; font-weight: bold; text-align: left; cursor: pointer; }', $css);
        self::assertStringContainsString('.exp-nova-lista > .exp-nova-cadastrar:hover { background: #e5f1f7; }', $css);
        self::assertStringContainsString('.exp-nova-painel.exp-nova-painel--novo { border: 1px solid #cfe0ea; border-left: 4px solid #1e7b45; background: #f6fbf8; gap: 9px; }', $css);
        self::assertStringContainsString('.exp-nova-doc-input { height: 38px; border: 1px solid #d6e0e7; border-radius: 4px; padding: 0 12px; font: inherit; font-size: 15px; letter-spacing: .4px;', $css);
        self::assertStringContainsString('.exp-nova-doc-input.is-ok { border-color: #1e7b45; }', $css);
        self::assertStringContainsString('.exp-nova-doc-input.is-erro { border-color: #c0392b; }', $css);
        self::assertStringContainsString('.exp-nova-doc-dup { background: #fdf6e6; border: 1px solid #f0dca8; border-radius: 4px; padding: 9px 11px;', $css);
        self::assertStringContainsString('.exp-nova-doc-d7 { font-size: 12px; color: #5b7383; line-height: 1.45; }', $css);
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
