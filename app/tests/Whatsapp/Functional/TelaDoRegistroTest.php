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
 * Telas do registro (PR 2.6, desenho 22): exportar conversa, pacote com link e auditoria dentro da central, sem
 * componente do sistema, com os textos literais do desenho e os arquivos de front sem travessão.
 */
final class TelaDoRegistroTest extends JusPrimeWebTestCase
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
        [$this->escritorio] = $this->escritorioConectado('PN-REGTELA-' . uniqid(), 'WABA-REGTELA-' . uniqid());
        $configuracao = new ConfiguracaoDoWhatsapp($this->escritorio);
        $configuracao->liberarPeloMaster();
        $this->em->persist($configuracao);
        $estado = $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'whatsapp']);
        $estado?->reativar(null, new \DateTimeImmutable());
        $this->em->flush();
    }

    #[TestDox('A central traz as três janelas do desenho como filhas diretas da raiz, com as URLs e o token')]
    public function testJanelasNaCentral(): void
    {
        $this->entrar($this->usuario(true));

        $tela = $this->client->request('GET', '/whatsapp');

        self::assertResponseIsSuccessful();
        $raiz = $tela->filter('[data-whatsapp-central] > [data-registro]');
        self::assertCount(1, $raiz);
        self::assertSame('/whatsapp/conversas/__ID__/exportar', $raiz->attr('data-url-exportar'));
        self::assertSame('/whatsapp/conversas/__ID__/pacote', $raiz->attr('data-url-pacote'));
        self::assertSame('/whatsapp/auditoria', $raiz->attr('data-url-auditoria'));
        self::assertNotSame('', (string) $raiz->attr('data-csrf'));
        self::assertCount(3, $raiz->filter('[data-registro] > .wr[hidden] > .waC > .waH'));

        $exp = $raiz->filter('.wr[data-wr="exp"]');
        self::assertCount(1, $exp->filter('.wr > .waC > .waH > i.bi-download'));
        self::assertSame('Exportar conversa', trim($exp->filter('.waH')->text()));
        self::assertSame('Gera um documento com cabeçalho do escritório, transcrição, selo e código de validação. Abre para conferência e baixa o arquivo, que imprime ou salva em PDF.', trim($exp->filter('.wrCorpo > .wrSub')->text()));
        self::assertSame('Documento completo', trim($exp->filter('[data-wr-opcoes] > button.waB2[data-wr-notas="1"] > b')->text()));
        self::assertStringContainsString('Mensagens, horários, autores e notas internas da equipe', $exp->filter('[data-wr-notas="1"]')->text());
        self::assertSame('Documento sem notas internas', trim($exp->filter('[data-wr-opcoes] > button.waB2[data-wr-notas="0"] > b')->text()));
        self::assertStringContainsString('Somente o que foi trocado com o contato', $exp->filter('[data-wr-notas="0"]')->text());
        self::assertSame('Fechar', trim($exp->filter('.wrRodape > button.waB2[data-wr-fechar]')->text()));

        $pac = $raiz->filter('.wr[data-wr="pac"]');
        self::assertCount(1, $pac->filter('.wr > .waC > .waH > i.bi-files'));
        self::assertSame('Enviar vários arquivos', trim($pac->filter('.waH')->text()));
        self::assertSame('A Meta entrega um arquivo por mensagem. Mandar dezenas de arquivos seguidos enche o telefone do cliente e derruba a qualidade do número. Por isso o caminho recomendado é o pacote com link.', trim($pac->filter('.wrCorpo > .wrSub')->text()));
        self::assertSame('Pacote com link seguro (recomendado)', trim($pac->filter('[data-wr-opcoes] > button.waB2[data-wr-enviar] > b')->text()));
        self::assertStringContainsString('Uma única mensagem com link para a área de download do escritório. Prazo de validade, registro de quem abriu e nada ocupa a memória do telefone do cliente.', $pac->text());
    }

    #[TestDox('A auditoria tem os textos do desenho; o chip Equipe e os avisos por papel não estão na marcação (o JS os monta com o papel que o servidor devolve)')]
    public function testAuditoria(): void
    {
        $this->entrar($this->usuario(false));

        $tela = $this->client->request('GET', '/whatsapp');

        $aud = $tela->filter('[data-registro] > .wr[data-wr="aud"]');
        self::assertCount(1, $aud);
        self::assertCount(1, $aud->filter('.wr > .waC > .waH > i.bi-shield-lock'));
        self::assertSame('Auditoria e registro de uso', trim($aud->filter('.waH')->text()));
        self::assertSame('Nenhum registro ainda.', trim($aud->filter('.waNota[data-wr-vazio]')->text()));
        self::assertSame(['Quando', 'Quem', 'O que foi feito'], $aud->filter('.waAudT > .waAudH > span')->each(static fn ($n): string => trim($n->text())));
        self::assertCount(1, $aud->filter('.waKpis[data-wr-kpis]'));
        self::assertStringNotContainsString('Equipe', $aud->filter('[data-wr-conteudo]')->text());
        self::assertSame('Fechar', trim($aud->filter('.wrRodapeAud > button.waB2[data-wr-fechar]')->text()));
    }

    #[TestDox('Selo do topo (desenho 22, L273): "Auditoria" para o primário e "Uso monitorado" para o colaborador, filho direto do topo, com a dica do desenho')]
    public function testSeloDaAuditoriaNoTopo(): void
    {
        foreach ([true => 'Auditoria', false => 'Uso monitorado'] as $primario => $rotulo) {
            $this->entrar($this->usuario((bool) $primario));

            $tela = $this->client->request('GET', '/whatsapp');

            $selo = $tela->filter('.wa-tela > .waTopo > button.waAud[data-wr-aud-abrir]');
            self::assertCount(1, $selo);
            self::assertSame($rotulo, trim($selo->text()));
            self::assertCount(1, $selo->filter('button > i.bi.bi-shield-lock'));
            self::assertSame('Ver o que fica registrado do uso da central', $selo->attr('data-tip'));
            self::assertSame('Ver o que fica registrado do uso da central', $selo->attr('title'));
        }
    }

    #[TestDox('As janelas não usam componente do sistema: nada de modal, card, btn, Select2 nem form-control')]
    public function testSemComponenteDoSistema(): void
    {
        $this->entrar($this->usuario(true));

        $tela = $this->client->request('GET', '/whatsapp');

        $raiz = $tela->filter('[data-registro]');
        self::assertCount(1, $raiz);
        self::assertCount(0, $raiz->filter('.modal, .modal-dialog, .card, .card-outline, .btn, .btn-primary, .form-control, .select2, [data-toggle], [data-bs-toggle]'));
    }

    #[TestDox('A página carrega o CSS e o JS do registro antes do JS da central')]
    public function testCarregaOsArquivos(): void
    {
        $this->entrar($this->usuario(true));

        $this->client->request('GET', '/whatsapp');

        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('css/whatsapp-registro.css', $html);
        self::assertStringContainsString('js/whatsapp/registro.js', $html);
        self::assertLessThan(strpos($html, 'js/whatsapp/central.js'), strpos($html, 'js/whatsapp/registro.js'));
    }

    #[TestDox('O JS, o CSS e o partial novos não têm travessão, sem innerHTML, e trazem o contrato dos globais')]
    public function testArquivosDeFront(): void
    {
        $base = \dirname(__DIR__, 3);
        $js = (string) file_get_contents($base . '/public/js/whatsapp/registro.js');
        $css = (string) file_get_contents($base . '/public/css/whatsapp-registro.css');
        $twig = (string) file_get_contents($base . '/templates/whatsapp/_registro.html.twig');

        foreach ([$js, $css, $twig] as $arquivo) {
            self::assertStringNotContainsString("\u{2014}", $arquivo);
            self::assertStringNotContainsString("\u{2013}", $arquivo);
        }
        self::assertStringNotContainsString('innerHTML', $js);
        self::assertStringContainsString('window.BJWhatsappRegistro = { exportar: exportar, pacote: pacote, auditoria: auditoria }', $js);
        self::assertStringContainsString("'X-CSRF-Token': D.csrf", $js);
        self::assertStringContainsString("document.querySelectorAll('[data-wr-aud-abrir]')", $js);
        // O selo do topo divide a regra com o Código do dia: uma só, em whatsapp-central.css.
        self::assertStringNotContainsString('.wa-tela .waAud {', $css);
        self::assertStringContainsString('.wa-tela .waAud { display:flex; align-items:center; gap:5px; font-size:11.5px; color:#0b3550; background:#eef3f6;', (string) file_get_contents($base . '/public/css/whatsapp-central.css'));
        self::assertStringContainsString('rgba(8,24,34,.55)', $css);
        self::assertStringContainsString('width: min(760px, 100%)', $css);
        self::assertStringContainsString('#e9f3fb', $css);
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
