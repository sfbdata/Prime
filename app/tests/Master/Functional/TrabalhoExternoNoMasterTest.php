<?php

declare(strict_types=1);

namespace App\Tests\Master\Functional;

use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\TrabalhoExterno\Functional\CriaFixturesTrabalhoExternoTrait;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Seção "Trabalho Externo" do /master (pedido do dono de 01/12/2026, M1.2): as chaves globais da Central, que ficavam
 * no menu da tela do módulo, moram no painel do Master. Aqui: a seção e as caixas (por filho direto), a recusa a quem
 * não é Master e a gravação pelo mesmo endpoint de antes.
 */
final class TrabalhoExternoNoMasterTest extends JusPrimeWebTestCase
{
    use CriaFixturesTrabalhoExternoTrait;

    private const SECAO = '.mp-secao-externa[data-sec-externa="te"] > [data-mte]';

    #[TestDox('a seção Trabalho Externo existe no painel, com as 5 caixas como filhas diretas e o script e o CSS próprios')]
    public function testSecaoComAsCaixas(): void
    {
        $client = static::createClient();
        $sede = $this->criarTenant('Sede');
        $master = $this->criarMaster($sede);
        $this->logarComTenant($client, $master, $sede);

        $crawler = $client->request('GET', '/master');

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['visibilidade', 'central', 'equipe', 'privacidade', 'vagas'],
            $crawler->filter(self::SECAO . ' > section.mte-caixa[data-mte-caixa]')->each(fn ($c) => $c->attr('data-mte-caixa')),
        );
        self::assertSame(
            ['Visibilidade da aba', 'Central de Solicitações', 'Equipe do Master (secundários)', 'Privacidade para contas externas', 'Vagas e currículos'],
            $crawler->filter(self::SECAO . ' > section.mte-caixa > header.mte-cab > .mte-cab-texto > b')->each(fn ($b) => trim($b->text())),
        );
        self::assertSame(5, $crawler->filter(self::SECAO . ' > section.mte-caixa > .mte-corpo[data-mte-corpo]')->count());
        self::assertSame(1, $crawler->filter(self::SECAO . ' > section.mte-caixa[data-mte-caixa="vagas"][hidden]')->count(), 'vagas só aparece com a aba de vagas');
        self::assertSame('/trabalho-externo/api/configuracao', $crawler->filter(self::SECAO)->attr('data-url-gravar'));
        self::assertSame(1, $crawler->filter('script[src*="js/master/trabalho-externo-config.js"]')->count());
        self::assertSame(1, $crawler->filter('link[href*="css/master-trabalho-externo.css"]')->count());
    }

    #[TestDox('quem não é Master não vê o painel (403)')]
    public function testNaoMasterNaoVeOPainel(): void
    {
        $client = static::createClient();
        $sede = $this->criarTenant('Sede');
        $comum = $this->criarUsuario($sede, [self::PERMISSAO]);
        $this->logarComTenant($client, $comum, $sede);

        $client->request('GET', '/master');

        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('o Master grava pelo endpoint de sempre e a seção lê o valor de volta; usuário comum é recusado e nada muda')]
    public function testGravacaoPeloMasterERecusaAoComum(): void
    {
        $client = static::createClient();
        $this->instalarCsrf($client);
        $sede = $this->criarTenant('Sede');
        $this->definirSede($sede);
        $master = $this->criarMaster($sede);
        $comum = $this->criarUsuario($sede, [self::PERMISSAO], nome: 'Comum');

        $this->logarComTenant($client, $comum, $sede);
        $this->postarJson($client, '/trabalho-externo/api/configuracao', ['visibilidade' => 'oculta', 'motivo' => 'Teste']);
        self::assertResponseStatusCodeSame(403);

        $this->logarComTenant($client, $master, $sede);
        $client->request('GET', '/trabalho-externo/api/painel');
        self::assertSame('todos', $this->json($client)['painel']['configuracao']['visibilidade'], 'a recusa ao comum não mudou nada');

        $this->postarJson($client, '/trabalho-externo/api/configuracao', [
            'visibilidade' => 'interno',
            'disponibilidade' => 'rest',
            'bloquearSuspenso' => true,
            'privacidade' => ['nomeResp' => false],
            'vagas' => ['sino' => false, 'dur' => 30],
        ]);
        self::assertResponseIsSuccessful();

        $client->request('GET', '/trabalho-externo/api/painel');
        $cfg = $this->json($client)['painel']['configuracao'];
        self::assertSame('interno', $cfg['visibilidade']);
        self::assertSame('rest', $cfg['disponibilidade']);
        self::assertTrue($cfg['bloquearSuspenso']);
        self::assertFalse($cfg['privacidade']['nomeResp']);

        $client->request('GET', '/trabalho-externo/api/vagas');
        $vagas = $this->json($client)['vagas'];
        self::assertTrue($vagas['master']);
        self::assertFalse($vagas['configuracao']['sino']);
        self::assertSame(30, $vagas['configuracao']['dur']);
    }

    #[TestDox('o menu da tela do Trabalho Externo não tem mais as configurações e leva ao painel do Master')]
    public function testTelaDoModuloSemAsConfiguracoes(): void
    {
        $js = (string) file_get_contents(__DIR__ . '/../../../public/js/trabalho-externo.js');

        foreach (['Equipe e privacidade', 'Ofertas, avisos e mensagens', 'Alertas de vagas ativados', 'VISIBILIDADE DA ABA', 'abrirCfgVagas', 'abrirCfg(', 'gravarCfg'] as $removido) {
            self::assertStringNotContainsString($removido, $js, $removido);
        }
        self::assertStringContainsString("href: '/master#aba=painel&sec=te'", $js);
        self::assertStringContainsString("item('Campanha por e-mail…'", $js);
        self::assertStringContainsString("item('Copiar link da aba'", $js);
    }
}
