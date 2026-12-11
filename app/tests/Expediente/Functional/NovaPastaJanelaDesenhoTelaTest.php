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
 * Janela Nova Pasta do Expediente no desenho "03 - EXPEDIENTE - VS 09.12.26" (dc 296-312 e 518): Salvar com padding
 * 0 20px e hover só com scale(1.03), fundo rgba(15,32,43,.35), janela em top:14vh, campos sem sombra de foco com
 * placeholder #5b7383 e o toast do desenho. Fechar por clique fora e por Esc continua (função do sistema).
 */
#[CoversClass(ExpedienteController::class)]
final class NovaPastaJanelaDesenhoTelaTest extends JusPrimeWebTestCase
{
    #[TestDox('arranjo: a janela não é centrada na vertical; Salvar é filho direto do rodapé, depois do Cancelar; clique fora e Esc seguem fechando')]
    public function testArranjoDaJanela(): void
    {
        $client = static::createClient();
        $this->entrar($client);

        $crawler = $client->request('GET', '/expediente');
        self::assertResponseIsSuccessful();

        self::assertCount(1, $crawler->filter('#modalNovaPasta.exp-nova > .modal-dialog > .modal-content'));
        self::assertCount(0, $crawler->filter('#modalNovaPasta.exp-nova > .modal-dialog-centered'), 'o desenho abre em top:14vh');
        self::assertCount(1, $crawler->filter('#modalNovaPasta .exp-nova-rodape > .exp-btn--cinza + button.exp-nova-salvar.js-nova-salvar[type="submit"]'));
        $modal = $crawler->filter('#modalNovaPasta');
        self::assertNull($modal->attr('data-bs-backdrop'), 'clique fora continua fechando');
        self::assertNull($modal->attr('data-bs-keyboard'), 'Esc continua fechando');
    }

    #[TestDox('CSS: top 14vh, fundo, placeholder, sem sombra de foco, Salvar e toast com os valores do desenho')]
    public function testCssDoDesenho(): void
    {
        $css = $this->ler('public/css/expediente-lista-12.css');
        self::assertStringContainsString('.exp-nova .modal-dialog { margin-top: 14vh; margin-left: auto; margin-right: auto; }', $css);
        self::assertStringContainsString('body.exp-nova-aberta > .modal-backdrop { --bs-backdrop-bg: #0f202b; --bs-backdrop-opacity: .35; }', $css);
        self::assertStringContainsString('.exp-nova input::placeholder { color: #5b7383; opacity: 1; }', $css);
        self::assertStringNotContainsString('.exp-nova-campo input:focus-visible { box-shadow', $css);
        self::assertStringContainsString('.exp-nova-rodape .exp-nova-salvar { padding: 0 20px; }', $css);
        self::assertStringContainsString('.exp-nova-rodape .exp-nova-salvar:hover:not(:disabled) { background: #0a6fa0; }', $css);

        $lista = $this->ler('public/css/expediente-lista.css');
        self::assertStringContainsString('display: flex; align-items: center; gap: 10px;', $lista);
        self::assertStringContainsString('padding: 12px 16px; border-radius: 4px;', $lista);
        self::assertStringContainsString('background: var(--ex-toast, #0f202b); color: #fff; font-size: 14px;', $lista);
        self::assertStringContainsString('box-shadow: 0 8px 24px rgba(15,32,43,.3);', $lista);
    }

    #[TestDox('JS: a classe do fundo entra ao abrir e sai depois de fechar')]
    public function testJsDoFundo(): void
    {
        $js = $this->ler('public/js/expediente-lista.js');
        self::assertStringContainsString("modal.addEventListener('show.bs.modal', function () { document.body.classList.add('exp-nova-aberta'); });", $js);
        self::assertStringContainsString("modal.addEventListener('hidden.bs.modal', function () { document.body.classList.remove('exp-nova-aberta'); });", $js);
    }

    private function ler(string $arquivo): string
    {
        return (string) file_get_contents(static::getContainer()->getParameter('kernel.project_dir') . '/' . $arquivo);
    }

    private function entrar($client): void
    {
        $container = static::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $hasher = $container->get(UserPasswordHasherInterface::class);

        $tenant = new Tenant();
        $tenant->setName('Tenant Janela Nova ' . uniqid());
        $em->persist($tenant);

        $user = new User();
        $user->setEmail('janela_nova_' . uniqid() . '@test.com');
        $user->setFullName('Admin Janela Nova');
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
