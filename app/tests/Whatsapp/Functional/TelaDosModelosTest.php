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
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Zenstruck\Foundry\Test\Factories;

/**
 * Tela dos modelos de mensagem (PR 2.5b, desenho 22 L398 e L686-699): a janela "Modelos aprovados" dentro da central, o
 * botão "Gerenciar modelos" só para o primário, textos literais, componentes do desenho (nada de modal, card ou
 * botão do sistema) e os arquivos de front (JS e CSS) sem travessão.
 */
final class TelaDosModelosTest extends JusPrimeWebTestCase
{
    use CenarioDoWhatsapp;
    use Factories;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $escritorio;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        [$this->escritorio] = $this->escritorioConectado('PN-MODTELA-' . uniqid(), 'WABA-MODTELA-' . uniqid());
        $configuracao = new ConfiguracaoDoWhatsapp($this->escritorio);
        $configuracao->liberarPeloMaster();
        $this->em->persist($configuracao);
        $estado = $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'whatsapp']);
        $estado?->reativar(null, new \DateTimeImmutable());
        $this->em->flush();
    }

    #[TestDox('O primário vê a janela dentro da central, com o desenho: caixa, cabeçalho, subtítulo, Gerenciar modelos e Fechar')]
    public function testJanelaDoPrimario(): void
    {
        $this->entrar($this->usuario(true));

        $tela = $this->client->request('GET', '/whatsapp');

        self::assertResponseIsSuccessful();
        $janela = $tela->filter('[data-whatsapp-central] > .wm[data-modelos]');
        self::assertCount(1, $janela, 'a janela é filha direta da raiz da central');
        self::assertSame('1', $janela->attr('data-pode-gerenciar'));
        self::assertSame('/whatsapp/modelos', $janela->attr('data-url-lista'));
        self::assertSame('/whatsapp/modelos/sincronizar', $janela->attr('data-url-sincronizar'));
        self::assertSame('/whatsapp/modelos/__ID__/editar', $janela->attr('data-url-editar'));
        self::assertSame('/whatsapp/modelos/__ID__/excluir', $janela->attr('data-url-excluir'));
        self::assertSame('/whatsapp/conversas/__ID__/modelo', $janela->attr('data-url-enviar'));
        self::assertNotSame('', (string) $janela->attr('data-csrf'));
        self::assertCount(1, $janela->filter('.wm > .waC.wmCaixa > .waH > i.bi-file-earmark-text'));
        self::assertSame('Modelos aprovados', trim($janela->filter('.waC > .waH')->text()));
        self::assertSame(
            'Fora da janela de 24 horas, a Meta só permite iniciar a conversa com um modelo previamente aprovado.',
            trim($janela->filter('.wmCorpo > [data-wm-vista="lista"] > .wmSub')->text()),
        );
        self::assertSame('Gerenciar modelos', trim($janela->filter('[data-wm-vista="lista"] > .wmRodape > button.waB2[data-wm-gerenciar]')->text()));
        self::assertSame('Fechar', trim($janela->filter('[data-wm-vista="lista"] > .wmRodape > button.waB2[data-wm-fechar]')->text()));
    }

    #[TestDox('O colaborador vê a janela de uso, sem o botão de gestão e sem a permissão de gerir no atributo')]
    public function testColaboradorNaoVeGestao(): void
    {
        $this->entrar($this->usuario(false));

        $tela = $this->client->request('GET', '/whatsapp');

        self::assertResponseIsSuccessful();
        $janela = $tela->filter('[data-whatsapp-central] > .wm[data-modelos]');
        self::assertCount(1, $janela);
        self::assertSame('0', $janela->attr('data-pode-gerenciar'));
        self::assertCount(0, $janela->filter('[data-wm-gerenciar]'));
        self::assertCount(1, $janela->filter('[data-wm-fechar]'));
        self::assertStringNotContainsString('Gerenciar modelos', $janela->text());
    }

    #[TestDox('A janela não usa componente do sistema: nada de modal, card, btn, Select2 nem form-control')]
    public function testSemComponenteDoSistema(): void
    {
        $this->entrar($this->usuario(true));

        $tela = $this->client->request('GET', '/whatsapp');

        $janela = $tela->filter('[data-modelos]');
        self::assertCount(1, $janela);
        self::assertCount(0, $janela->filter('.modal, .modal-dialog, .card, .card-outline, .btn, .btn-primary, .form-control, .select2, [data-toggle], [data-bs-toggle]'));
        self::assertCount(0, $tela->filter('.wa-tela .modal, .wa-tela .card-outline'));
    }

    #[TestDox('A página carrega o CSS e o JS dos modelos antes do JS da central')]
    public function testCarregaOsArquivos(): void
    {
        $this->entrar($this->usuario(true));

        $this->client->request('GET', '/whatsapp');

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('css/whatsapp-modelos.css', $html);
        self::assertStringContainsString('js/whatsapp/modelos.js', $html);
        self::assertLessThan(strpos($html, 'js/whatsapp/central.js'), strpos($html, 'js/whatsapp/modelos.js'));
    }

    #[TestDox('O JS, o CSS e o partial novos não têm travessão e trazem os textos e o contrato do desenho')]
    public function testArquivosDeFront(): void
    {
        $base = \dirname(__DIR__, 3);
        $js = (string) file_get_contents($base . '/public/js/whatsapp/modelos.js');
        $css = (string) file_get_contents($base . '/public/css/whatsapp-modelos.css');
        $twig = (string) file_get_contents($base . '/templates/whatsapp/_modelos.html.twig');
        $central = (string) file_get_contents($base . '/public/js/whatsapp/central.js');

        foreach ([$js, $css, $twig] as $arquivo) {
            self::assertStringNotContainsString("\u{2014}", $arquivo);
            self::assertStringNotContainsString("\u{2013}", $arquivo);
        }
        self::assertStringContainsString('window.BJWhatsappModelos = { escolher: escolher, enviar: enviar }', $js);
        self::assertStringContainsString('window.BlueJusWhatsapp = window.BlueJusWhatsapp || {}', $js);
        self::assertStringContainsString('window.BlueJusWhatsapp.modelos = {', $js);
        self::assertStringContainsString('Excluir o modelo \' + m.nome + \'? Ele também sai da conta do escritório na Meta e não pode mais ser enviado. As mensagens já enviadas continuam na conversa.', $js);
        self::assertStringContainsString('Este modelo tem botões ou outros blocos que só o WhatsApp Manager edita.', $js);
        self::assertStringContainsString('Autenticação é o modelo de código de uso único e se cria no WhatsApp Manager.', $js);
        self::assertStringContainsString("'Usar modelo aprovado'", $central);
        self::assertStringContainsString("'bi-file-earmark-text'", $central);
        foreach (['#e8f5ee', '#1e7b45', '#fff3cd', '#7a5200', '#fdecee', '#7f1c23', '#e5f1f7', '#0b4f75', '#eef3f6', '#5b7383'] as $cor) {
            self::assertStringContainsString($cor, $css);
        }
        self::assertStringContainsString('rgba(8,24,34,.55)', $css);
        self::assertStringContainsString('width: min(520px, 100%)', $css);
    }

    private function usuario(bool $primario): User
    {
        $this->escritorio = $this->em->getReference(Tenant::class, $this->escritorio->getId());
        $user = UserFactory::createOne(['fullName' => 'Pessoa ' . uniqid(), 'roles' => ['ROLE_USER']])->_real();
        $papel = (new TenantRole())->setTenant($this->escritorio)->setName('Perfil ' . uniqid())->setIsSystem($primario);
        $this->em->persist($papel);
        $permissao = $this->em->getRepository(Permission::class)->findOneBy(['code' => 'modules.whatsapp.view']);
        if (null === $permissao) {
            $permissao = (new Permission())->setCode('modules.whatsapp.view')->setDescription('Acesso ao módulo')->setGroup('modules');
            $this->em->persist($permissao);
        }
        $concessao = (new TenantRolePermission())->setTenantRole($papel)->setPermission($permissao);
        $this->em->persist($concessao);
        $papel->getTenantRolePermissions()->add($concessao);
        $this->em->persist((new UserTenant($user, $this->escritorio))->setTenantRole($papel));
        $this->em->flush();

        return $user;
    }

    private function entrar(User $user): void
    {
        $this->logarComTenant($this->client, $user, $this->escritorio);
    }
}
