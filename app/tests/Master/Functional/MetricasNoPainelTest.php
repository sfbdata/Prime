<?php

declare(strict_types=1);

namespace App\Tests\Master\Functional;

use App\Entity\Auth\User;
use App\Master\Controller\PainelMasterController;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Seção "Métricas e cookies" do Painel do Master (desenho 05 Perfis 1.2 VS 03.11.26, seção `metr`; spec
 * metricas-e-consentimento-login-v137 §4). O arranjo se prova pelo filho direto, não por "existe em algum lugar".
 * Tipografia, cores e o gráfico preenchido são smoke na tela, do dono.
 */
#[CoversClass(PainelMasterController::class)]
final class MetricasNoPainelTest extends JusPrimeWebTestCase
{
    private function painel(): Crawler
    {
        $client = $this->clienteMaster();

        $crawler = $client->request('GET', '/master');
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    #[TestDox('o ponto de entrada "metr" fica depois do de notificações, oculto, e traz a raiz da seção como filho direto')]
    public function testPontoDeEntrada(): void
    {
        $crawler = $this->painel();

        $externa = $crawler->filter('div.mp-painel[data-painel-aba="painel"] > div.mp-secao-externa[data-sec-externa="metr"]');
        self::assertCount(1, $externa);
        self::assertNotNull($externa->attr('hidden'));
        self::assertCount(1, $externa->filter(':scope > div.mt[data-mt]'));
        $ordem = $crawler->filter('div.mp-painel[data-painel-aba="painel"] > div.mp-secao-externa')->each(static fn (Crawler $n): ?string => $n->attr('data-sec-externa'));
        self::assertSame(array_search('notif', $ordem, true) + 1, array_search('metr', $ordem, true), 'logo depois da Central de Notificações');
    }

    #[TestDox('a raiz traz a barra do topo, os 5 indicadores, o gráfico, os 3 cartões e o catálogo, como filhos diretos')]
    public function testArranjo(): void
    {
        $mt = $this->painel()->filter('[data-sec-externa="metr"] > .mt');

        self::assertCount(1, $mt->filter(':scope > .mt-barra'));
        self::assertCount(1, $mt->filter(':scope > .mt-barra > select[data-mt-dias]'));
        self::assertSame(['7', '14', '30', '90'], $mt->filter(':scope > .mt-barra > select > option')->each(static fn (Crawler $o): string => (string) $o->attr('value')));
        self::assertSame('14', $mt->filter(':scope > .mt-barra > select > option[selected]')->attr('value'));
        self::assertCount(1, $mt->filter(':scope > .mt-barra > button[data-mt-demo]'));
        self::assertCount(1, $mt->filter(':scope > .mt-aviso[data-mt-demo-aviso][hidden]'));
        self::assertCount(5, $mt->filter(':scope > .mt-kpis > .mt-kpi'));
        self::assertSame(['acessos', 'telas', 'erros', 'conversoes', 'aceite'], $mt->filter(':scope > .mt-kpis > .mt-kpi')->each(static fn (Crawler $k): string => (string) $k->attr('data-mt-kpi')));
        self::assertCount(1, $mt->filter(':scope > .mt-cartao > .mt-barras[data-mt-barras]'));
        self::assertCount(3, $mt->filter(':scope > .mt-grade > .mt-cartao'));
        self::assertCount(6, $mt->filter(':scope > .mt-grade > .mt-cartao:last-child > .mt-lin'));
        self::assertCount(1, $mt->filter(':scope > .mt-cartao > .mt-rolar > .mt-tab > .mt-tab-cab'));
        self::assertCount(6, $mt->filter('.mt-tab-cab > span'), 'catálogo com 6 colunas');
        self::assertCount(1, $mt->filter('button[data-mt-prefs]'));
    }

    #[TestDox('os textos do desenho aparecem')]
    public function testTextosDoDesenho(): void
    {
        $html = (string) $this->painel()->filter('[data-sec-externa="metr"]')->html();

        foreach (['Acessos por dia', 'Uso por módulo', 'Conversões', 'Consentimento de cookies', 'Catálogo de cookies e armazenamento', 'Ver como o usuário escolhe', 'ORIGEM DAS VISITAS (MARKETING)', 'ACESSOS', 'TELAS ABERTAS', 'ERROS DE TELA', 'CONVERSÕES', 'ACEITE DE COOKIES', 'Ver com dados de demonstração', 'Voltar aos dados reais', 'Últimos 14 dias', 'Aceitaram todos', 'Recusaram os não essenciais', 'Personalizaram', 'Com funcionalidade ativa', 'Com analíticos ativos', 'Com marketing ativo', 'NOME', 'CATEGORIA', 'FINALIDADE', 'DURAÇÃO', 'TIPO', 'SITUAÇÃO'] as $texto) {
            self::assertStringContainsString($texto, $html, $texto);
        }
        self::assertStringNotContainsString('—', $html);
        self::assertStringNotContainsString('–', $html);
    }

    #[TestDox('usa só os componentes do desenho: nada de cartão, KPI nem botão do AdminLTE ou do Bootstrap na seção')]
    public function testSemComponentesDoSistema(): void
    {
        $secao = $this->painel()->filter('[data-sec-externa="metr"]');

        self::assertCount(0, $secao->filter('.card, .small-box, .info-box, .btn, .form-control, .modal, .table'));
    }

    #[TestDox('o painel registra a seção "metr" depois da de notificações e carrega o JS dela')]
    public function testPainelRegistraASecao(): void
    {
        $js = (string) file_get_contents(__DIR__ . '/../../../public/js/master/painel.js');

        self::assertMatchesRegularExpression("/EXTERNAS\\.notif\\) SECS\\.push.*\\n\\s*if \\(EXTERNAS\\.metr\\) SECS\\.push\\(\\['metr', T\\('master\\.js\\.secao\\.metr'\\), 'bi-bar-chart-line'\\]\\);/", $js);
        $html = (string) $this->painel()->filter('[data-sec-externa="metr"]')->outerHtml();
        self::assertStringContainsString('js/master/metricas.js', $html);
        self::assertStringContainsString('css/master-metricas.css', $html);
        self::assertStringContainsString('data-url="/master/dados/metricas"', $html);
    }

    private function clienteMaster(): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $master = new User();
        $master->setEmail('metricas_' . uniqid() . '@teste.com');
        $master->setFullName('Master Métricas');
        $master->setRoles(['ROLE_SUPER_ADMIN', 'ROLE_MASTER_PRIMARIO']);
        $master->setIsActive(true);
        $em->persist($master);
        $em->flush();
        $client->loginUser($master);
        $this->marcarTermosAceitos($client);

        return $client;
    }
}
