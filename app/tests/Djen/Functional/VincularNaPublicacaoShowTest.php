<?php

declare(strict_types=1);

namespace App\Tests\Djen\Functional;

use App\Djen\Controller\DjenController;
use App\Djen\Entity\PublicacaoDjen;
use App\Entity\Tenant\Tenant;
use App\Processo\Entity\Processo;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Pasta\Functional\CriaCenarioDoCadeadoFuncionalTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * Tela de UMA publicação do Push: o botão "Vincular a uma pasta" abre o mesmo modal da lista;
 * com a pasta já vinculada, mostra a pasta (com link) e o "Desvincular".
 */
#[CoversClass(DjenController::class)]
#[Group('djen')]
final class VincularNaPublicacaoShowTest extends JusPrimeWebTestCase
{
    use CriaCenarioDoCadeadoFuncionalTrait;
    use CriaFixturesDjenTrait;

    private const NUMERO = '07077777720268070001';
    private const PERMISSOES = ['modules.djen.view', 'modules.processos.view', 'resources.pasta.view', 'resources.pasta.edit'];

    private Tenant $tenant;
    private \App\Entity\Auth\User $primario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararCliente();
        [$this->primario, $this->tenant] = $this->criarEscritorio();
    }

    private function processo(Tenant $tenant): Processo
    {
        $processo = new Processo();
        $processo->setTenant($tenant);
        $processo->setNumeroProcesso(self::NUMERO);
        $processo->setClasseProcessual('Procedimento Comum');
        $processo->setOrgaoJulgador('1ª Vara Cível');
        $this->em()->persist($processo);
        $this->em()->flush();

        return $processo;
    }

    private function publicacaoDoProcesso(Tenant $tenant, Processo $processo): PublicacaoDjen
    {
        $pub = $this->criarPublicacao($tenant, (string) random_int(900000000, 999999999), self::NUMERO);
        $pub->setProcesso($processo);
        $this->em()->flush();

        return $pub;
    }

    #[TestDox('Avulsa: mostra "Vincular a uma pasta" ao lado do Voltar e inclui o mesmo modal da lista')]
    public function testAvulsaMostraOBotaoEOModal(): void
    {
        $ana = $this->criarColaborador($this->tenant, 'Ana Equipe', self::PERMISSOES);
        $pub = $this->criarPublicacao($this->tenant, (string) random_int(900000000, 999999999), self::NUMERO);
        $this->entrar($ana, $this->tenant);

        $crawler = $this->client->request('GET', '/push-processual/' . $pub->getId());

        self::assertResponseIsSuccessful();
        $botao = $crawler->filter('[data-pp-publicacao-pasta] > button.bjp-btn[data-pp-vincular-pagina]');
        self::assertCount(1, $botao);
        self::assertStringContainsString('Vincular a uma pasta', $botao->text());
        self::assertCount(1, $botao->filter('i.bi-link-45deg'));
        self::assertCount(1, $crawler->filter('[data-pp-publicacao-pasta] > #push-voltar'));
        self::assertCount(0, $crawler->filter('[data-pp-desvincular-pagina]'));
        self::assertSame((string) $pub->getId(), $crawler->filter('[data-pp-publicacao-pasta]')->attr('data-id'));
        $modal = $crawler->filter('[data-pp-modal-pasta]');
        self::assertCount(1, $modal);
        self::assertSame('/push-processual/publicacoes/%id%/vincular', $modal->attr('data-url-vincular'));
        self::assertSame('/push-processual/publicacoes/%id%/desvincular', $modal->attr('data-url-desvincular'));
        self::assertSame('/push-processual/publicacoes/%id%/partes', $modal->attr('data-url-partes'));
        self::assertCount(1, $crawler->filter('form[data-pp-vinculo-form]'));
        self::assertStringContainsString('push-publicacoes.js', $crawler->html());
    }

    #[TestDox('Vinculada: mostra a pasta com link e o Desvincular, sem o botão de vincular')]
    public function testVinculadaMostraAPastaEODesvincular(): void
    {
        $ana = $this->criarColaborador($this->tenant, 'Ana Equipe', self::PERMISSOES);
        $processo = $this->processo($this->tenant);
        $pasta = $this->criarPasta($this->tenant);
        $pasta->vincularProcesso($processo);
        $this->em()->flush();
        $pub = $this->publicacaoDoProcesso($this->tenant, $processo);
        $this->entrar($ana, $this->tenant);

        $crawler = $this->client->request('GET', '/push-processual/' . $pub->getId());

        self::assertResponseIsSuccessful();
        $link = $crawler->filter('[data-pp-publicacao-pasta] > a[data-pp-pasta-link]');
        self::assertCount(1, $link);
        self::assertSame('/pasta/' . $pasta->getId(), $link->attr('href'));
        self::assertStringContainsString('Pasta ' . $pasta->getNup(), $link->text());
        $desvincular = $crawler->filter('[data-pp-publicacao-pasta] > button[data-pp-desvincular-pagina]');
        self::assertCount(1, $desvincular);
        self::assertStringContainsString('Desvincular da pasta', $desvincular->text());
        self::assertSame((string) $pasta->getId(), $crawler->filter('[data-pp-publicacao-pasta]')->attr('data-pasta-id'));
        self::assertCount(0, $crawler->filter('[data-pp-vincular-pagina]'));
    }

    #[TestDox('Sem acesso ao módulo Push: a tela não abre e não há botão de vínculo')]
    public function testSemPermissaoNaoMostraOBotao(): void
    {
        $semDjen = $this->criarColaborador($this->tenant, 'Sem Push', ['resources.pasta.view']);
        $pub = $this->criarPublicacao($this->tenant, (string) random_int(900000000, 999999999), self::NUMERO);
        $this->entrar($semDjen, $this->tenant);

        $this->client->request('GET', '/push-processual/' . $pub->getId());

        self::assertResponseStatusCodeSame(302);
        self::assertStringNotContainsString('data-pp-vincular-pagina', (string) $this->client->getResponse()->getContent());
    }

    #[TestDox('Pasta de outro escritório não aparece como pasta da publicação')]
    public function testPastaDeOutroEscritorioNaoVaza(): void
    {
        $ana = $this->criarColaborador($this->tenant, 'Ana Equipe', self::PERMISSOES);
        [, $outro] = $this->criarEscritorio();
        $processoDeFora = $this->processo($outro);
        $pastaDeFora = $this->criarPasta($outro);
        $pastaDeFora->vincularProcesso($processoDeFora);
        $this->em()->flush();
        $pub = $this->criarPublicacao($this->tenant, (string) random_int(900000000, 999999999), self::NUMERO);
        $this->entrar($ana, $this->tenant);

        $crawler = $this->client->request('GET', '/push-processual/' . $pub->getId());

        self::assertCount(0, $crawler->filter('[data-pp-pasta-link]'));
        self::assertCount(1, $crawler->filter('[data-pp-vincular-pagina]'));
    }

    #[TestDox('Cadeado: processo só em pasta oculta para a pessoa, a publicação dá 404')]
    public function testTodasAsPastasOcultasDa404(): void
    {
        $ana = $this->criarColaborador($this->tenant, 'Ana Equipe', self::PERMISSOES);
        $processo = $this->processo($this->tenant);
        $oculta = $this->criarPasta($this->tenant, 'CLIENTE TRANCADO');
        $oculta->vincularProcesso($processo);
        $this->em()->flush();
        $this->trancar($oculta, $this->primario);
        $pub = $this->publicacaoDoProcesso($this->tenant, $processo);
        $this->entrar($ana, $this->tenant);

        $this->client->request('GET', '/push-processual/' . $pub->getId());

        self::assertResponseStatusCodeSame(404);
    }

    #[TestDox('Cadeado: com uma pasta oculta (id menor) e uma visível, só o número da visível aparece')]
    public function testMostraSoAPastaVisivel(): void
    {
        $ana = $this->criarColaborador($this->tenant, 'Ana Equipe', self::PERMISSOES);
        $processo = $this->processo($this->tenant);
        $oculta = $this->criarPasta($this->tenant, 'CLIENTE TRANCADO');
        $visivel = $this->criarPasta($this->tenant, 'CLIENTE LIVRE');
        $oculta->vincularProcesso($processo);
        $visivel->vincularProcesso($processo);
        $this->em()->flush();
        $this->trancar($oculta, $this->primario);
        $pub = $this->publicacaoDoProcesso($this->tenant, $processo);
        $this->entrar($ana, $this->tenant);

        $crawler = $this->client->request('GET', '/push-processual/' . $pub->getId());

        self::assertResponseIsSuccessful();
        self::assertLessThan($visivel->getId(), $oculta->getId());
        self::assertSame('/pasta/' . $visivel->getId(), $crawler->filter('[data-pp-pasta-link]')->attr('href'));
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Pasta ' . $visivel->getNup(), $html);
        self::assertStringNotContainsString((string) $oculta->getNup(), $html);
        self::assertStringNotContainsString('/pasta/' . $oculta->getId(), $html);
    }
}
