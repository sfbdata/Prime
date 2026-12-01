<?php

declare(strict_types=1);

namespace App\Tests\Pasta\Functional;

use App\Entity\Tenant\Tenant;
use App\Pasta\Controller\PastaDocumentosSugeridosController;
use App\Pasta\Entity\AbaDaPasta;
use App\Pasta\Entity\AbaOcultaDaPasta;
use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\PastaChecklistItem;
use App\Pasta\Entity\MotivoDesativacaoChecklist;
use App\Tests\Functional\JusPrimeWebTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * "Atualizar" do painel de sugestões (M9.2/P6): o GET devolve só o painel, pelo mesmo parcial da aba,
 * com a mesma guarda (VER a pasta; outro escritório dá 404) e a mesma regra de escrita (EDITAR).
 */
#[CoversClass(PastaDocumentosSugeridosController::class)]
#[Group('pasta')]
final class PastaDocumentosSugeridosAtualizarTest extends JusPrimeWebTestCase
{
    use CriaFixturesPushDaPastaTrait;
    use CriaUsuarioComPermissoesTrait;

    #[TestDox('quem vê a pasta recebe 200 com o painel na raiz do fragmento, sem folha nem script repetidos')]
    public function testDevolveOFragmentoDoPainel(): void
    {
        $client           = static::createClient();
        [$admin, $tenant] = $this->criarAdmin();
        $pasta            = $this->criarPastaComAcao($tenant);
        $this->logarComTenant($client, $admin, $tenant);

        $crawler = $this->buscar($client, $pasta);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(1, $crawler->filter('body > #documentosSugeridos')->count(), 'o painel é a raiz do fragmento');
        self::assertGreaterThan(0, $crawler->filter('#documentosSugeridos > #documentosSugeridosCorpo > .ds-sug-grupo > .ds-sug-item')->count());
        self::assertSame(1, $crawler->filter('#documentosSugeridos > .ds-sug-cab > #btnDocumentosSugeridosAtualizar')->count());
        self::assertSame('/pasta/' . $pasta->getId() . '/documentos-sugeridos', $crawler->filter('#documentosSugeridos')->attr('data-url-atualizar'));
        self::assertSame(0, $crawler->filter('script, link')->count(), 'folha e JS já estão na página');
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
    }

    #[TestDox('o painel refeito mostra o que mudou no checklist desde que a aba abriu')]
    public function testRefazComOChecklistDeAgora(): void
    {
        $client           = static::createClient();
        [$admin, $tenant] = $this->criarAdmin();
        $pasta            = $this->criarPastaComAcao($tenant);
        $this->logarComTenant($client, $admin, $tenant);

        $antes = $this->buscar($client, $pasta)->filter('#documentosSugeridos .ds-sug-add-um')->count();
        self::assertGreaterThan(0, $antes, 'premissa: há faltantes');

        $titulo = $this->buscar($client, $pasta)->filter('#documentosSugeridos .ds-sug-add-um')->first()->attr('data-titulo');
        $item   = (new PastaChecklistItem())
            ->setPasta($this->em()->getReference(Pasta::class, $pasta->getId()))
            ->setTenant($this->em()->getReference(Tenant::class, $tenant->getId()))
            ->setTitulo((string) $titulo)->setOrdem(1);
        $this->em()->persist($item);
        $this->em()->flush();

        $depois = $this->buscar($client, $pasta)->filter('#documentosSugeridos .ds-sug-add-um')->count();
        self::assertLessThan($antes, $depois, 'o item que entrou no checklist deixou de ser faltante');
    }

    #[TestDox('só VIEW: 200 com o painel e sem "+ Checklist" nem token de escrita')]
    public function testSoLeitorNaoRecebeEscrita(): void
    {
        $client     = static::createClient();
        [, $tenant] = $this->criarAdmin();
        $pasta      = $this->criarPastaComAcao($tenant);
        $leitor     = $this->criarUsuarioComPermissoes($tenant, ['resources.pasta.view', 'modules.pastas.view']);
        $this->em()->flush();
        $this->logarComTenant($client, $leitor, $tenant);

        $crawler = $this->buscar($client, $pasta);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(0, $crawler->filter('.ds-sug-add-um, #btnDocumentosSugeridosFaltantes')->count());
        self::assertNull($crawler->filter('#documentosSugeridos')->attr('data-csrf'));
    }

    #[TestDox('com EDIT o fragmento traz "+ Checklist", "Adicionar N faltante(s)" e o token')]
    public function testEditorRecebeEscrita(): void
    {
        $client     = static::createClient();
        [, $tenant] = $this->criarAdmin();
        $pasta      = $this->criarPastaComAcao($tenant);
        $editor     = $this->criarUsuarioComPermissoes($tenant, ['resources.pasta.view', 'resources.pasta.edit', 'modules.pastas.view']);
        $this->em()->flush();
        $this->logarComTenant($client, $editor, $tenant);

        $crawler = $this->buscar($client, $pasta);

        self::assertGreaterThan(0, $crawler->filter('#documentosSugeridosCorpo > .ds-sug-grupo > .ds-sug-item > .ds-sug-add-um')->count());
        self::assertSame(1, $crawler->filter('#documentosSugeridosCorpo > .ds-sug-rodape > #btnDocumentosSugeridosFaltantes')->count());
        self::assertNotNull($crawler->filter('#documentosSugeridos')->attr('data-csrf'));
    }

    #[TestDox('aba Documentos oculta para a pessoa: 403 da barreira de aba oculta (`pasta_documento*`), sem o painel')]
    public function testAbaDocumentosOcultaDa403(): void
    {
        $client           = static::createClient();
        [$admin, $tenant] = $this->criarAdmin();
        $pasta            = $this->criarPastaComAcao($tenant);
        $leitor           = $this->criarUsuarioComPermissoes($tenant, ['resources.pasta.view', 'modules.pastas.view']);
        $this->em()->persist(AbaOcultaDaPasta::paraTodaAEquipe($tenant, $pasta, AbaDaPasta::Documentos, $admin, new \DateTimeImmutable()));
        $this->em()->flush();
        $this->logarComTenant($client, $leitor, $tenant);

        $this->buscar($client, $pasta);

        self::assertResponseStatusCodeSame(403);
        self::assertStringNotContainsString('documentosSugeridos', (string) $client->getResponse()->getContent());
    }

    #[TestDox('sem permissão de VER a pasta: 403')]
    public function testSemPermissaoDeVer(): void
    {
        $client     = static::createClient();
        [, $tenant] = $this->criarAdmin();
        $pasta      = $this->criarPastaComAcao($tenant);
        $sem        = $this->criarUsuarioSemNenhumaPermissao($tenant);
        $this->em()->flush();
        $this->logarComTenant($client, $sem, $tenant);

        $this->buscar($client, $pasta);

        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('pasta de outro escritório: 404, sem vazar o painel')]
    public function testOutroEscritorioDa404(): void
    {
        $client           = static::createClient();
        [$admin, $tenant] = $this->criarAdmin();
        [, $outro]        = $this->criarAdmin();
        $alheia           = $this->criarPastaComAcao($outro);
        $this->logarComTenant($client, $admin, $tenant);

        $crawler = $this->buscar($client, $alheia);

        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $crawler->filter('#documentosSugeridos')->count());
    }

    #[TestDox('checklist desativado: 404 (não há painel para trocar)')]
    public function testChecklistDesativadoDa404(): void
    {
        $client           = static::createClient();
        [$admin, $tenant] = $this->criarAdmin();
        $pasta            = $this->criarPastaComAcao($tenant);
        $pasta->desativarChecklist(MotivoDesativacaoChecklist::NaoSeAplica, $admin, new \DateTimeImmutable());
        $this->em()->flush();
        $this->logarComTenant($client, $admin, $tenant);

        $this->buscar($client, $pasta);

        self::assertResponseStatusCodeSame(404);
    }

    #[TestDox('só GET: POST, PUT e DELETE dão 405')]
    public function testSoGet(): void
    {
        $client           = static::createClient();
        [$admin, $tenant] = $this->criarAdmin();
        $pasta            = $this->criarPastaComAcao($tenant);
        $this->logarComTenant($client, $admin, $tenant);
        $url = '/pasta/' . $pasta->getId() . '/documentos-sugeridos';

        foreach (['POST', 'PUT', 'DELETE'] as $metodo) {
            $this->em()->clear();
            $client->request($metodo, $url);
            self::assertResponseStatusCodeSame(405, $metodo);
        }
    }

    // ----------------------------------------------------------------- helpers

    private function criarPastaComAcao(Tenant $tenant): Pasta
    {
        $pasta = $this->criarPasta($tenant);
        $pasta->setNomeAcao('Ação de indenização por danos morais');
        $this->em()->flush();

        return $pasta;
    }

    /** `clear()` antes: sem ele o identity map entrega a entidade do teste e esconde falha de tenant. */
    private function buscar(KernelBrowser $client, Pasta $pasta): \Symfony\Component\DomCrawler\Crawler
    {
        $this->em()->clear();

        return $client->request('GET', '/pasta/' . $pasta->getId() . '/documentos-sugeridos', server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    }
}
