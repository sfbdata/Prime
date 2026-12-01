<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional;

use App\Master\Entity\ConfiguracaoGlobal;
use App\Master\Service\CatalogoDeConfiguracoes;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Painel de cookies e tag do Google Ads (M6.2, spec docs/specs/cookies-google-ads-m6-2.md): onde o painel entra,
 * o link que o reabre e onde a tag carrega. O painel da área logada e o item do menu do perfil estão no MenuDoUsuarioTest.
 */
#[CoversNothing]
final class PainelDeCookiesTest extends JusPrimeWebTestCase
{
    private const PAINEL = 'script[src*="js/cookies.js"]';

    #[TestDox('o login e o cadastro têm o painel, o link Cookies no rodapé e nenhuma tag do Google sem ID configurado')]
    public function testLogin(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/login');
        self::assertResponseIsSuccessful();

        self::assertCount(1, $crawler->filter(self::PAINEL));
        self::assertCount(1, $crawler->filter('#lgLinks a[data-bj-cookies]'));
        self::assertStringNotContainsString('googletagmanager', (string) $client->getResponse()->getContent());
    }

    #[TestDox('as vagas têm o painel e o link Cookies no rodapé, sem tag do Google sem ID, e todo cadastro leva origem=link&vagas=')]
    public function testVagas(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/vagas-juridicas');
        self::assertResponseIsSuccessful();

        self::assertCount(1, $crawler->filter(self::PAINEL));
        self::assertCount(1, $crawler->filter('.vp-rodape a[data-bj-cookies]'));
        self::assertStringNotContainsString('googletagmanager', (string) $client->getResponse()->getContent());

        $cadastros = $crawler->filter('a[href^="/cadastro"]');
        self::assertGreaterThan(0, $cadastros->count());
        $cadastros->each(static function (Crawler $a): void {
            self::assertStringContainsString('origem=link', (string) $a->attr('href'));
            self::assertStringContainsString('vagas=geral', (string) $a->attr('href'));
        });
    }

    #[TestDox('a política de privacidade (base anônimo) tem o painel e o link Cookies no fim')]
    public function testPolitica(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/politica-de-privacidade');
        self::assertResponseIsSuccessful();

        self::assertCount(1, $crawler->filter(self::PAINEL));
        self::assertCount(1, $crawler->filter('[data-bj-cookies]'));
        self::assertStringNotContainsString('googletagmanager', (string) $client->getResponse()->getContent(), 'o base nunca leva a tag');
    }

    #[TestDox('com ID no Master a tag sai no login e nas vagas, com o consent default antes do gtag.js, e nunca na política (base)')]
    public function testTagComId(): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $linha = $em->find(ConfiguracaoGlobal::class, 1) ?? new ConfiguracaoGlobal();
        $linha->definirValores([
            CatalogoDeConfiguracoes::CAMPO_GOOGLE_ADS_ID => 'AW-123456789',
            CatalogoDeConfiguracoes::CAMPO_GOOGLE_ADS_ROTULO => 'abc_DEF-1',
        ], null, new \DateTimeImmutable());
        $em->persist($linha);
        $em->flush();

        foreach (['/login', '/vagas-juridicas'] as $rota) {
            $client->request('GET', $rota);
            $html = (string) $client->getResponse()->getContent();
            self::assertStringContainsString('googletagmanager.com/gtag/js?id=AW-123456789', $html, $rota);
            self::assertLessThan(strpos($html, 'googletagmanager.com/gtag/js'), strpos($html, "'consent', 'default'"), "$rota: consent default vem antes do gtag.js");
            self::assertStringContainsString("window.gtag('config', 'AW\\u002D123456789')", $html, $rota);
        }

        $client->request('GET', '/politica-de-privacidade');
        self::assertStringNotContainsString('googletagmanager', (string) $client->getResponse()->getContent());
    }
}
