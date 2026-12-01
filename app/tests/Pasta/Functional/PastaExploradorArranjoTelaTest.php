<?php

declare(strict_types=1);

namespace App\Tests\Pasta\Functional;

use App\Controller\PastaController;
use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\PastaChecklistItem;
use App\Pasta\Entity\PastaDocumento;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Pasta\Unit\TextoDosScriptsDaPasta;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * ONDE cada bloco do explorador da aba Documentos fica — o arranjo que a suíte de
 * comportamento não vê (desenho 02 - EXPEDIENTES 1.2.3, dc L2020-2297).
 *
 * Combinador de FILHO DIRETO em tudo: é o que distingue "está no lugar certo" de "existe em
 * algum lugar da aba" — que continuaria verdade com o checklist de volta numa coluna lateral,
 * ou com um modal caído dentro do painel animado. E, porque roda sobre o DOM já PARSEADO, é
 * também o que pega `</div>` sobrando: tag desbalanceada faz o parser fechar os ancestrais
 * cedo e a relação pai→filho some. Estilo (cor, fonte, raio) segue invisível aqui e é do smoke.
 */
#[CoversClass(PastaController::class)]
final class PastaExploradorArranjoTelaTest extends JusPrimeWebTestCase
{
    use TextoDosScriptsDaPasta;

    /** @return array{User, Tenant} */
    private function criarUsuarioAdmin(): array
    {
        $container = static::getContainer();
        $em        = $container->get(EntityManagerInterface::class);
        $hasher    = $container->get(UserPasswordHasherInterface::class);

        $tenant = new Tenant();
        $tenant->setName('Tenant Arranjo Explorador ' . uniqid());
        $em->persist($tenant);

        $user = new User();
        $user->setEmail('test_pex_arr_' . uniqid() . '@test.com');
        $user->setFullName('Admin Arranjo Explorador');
        $user->setRoles(['ROLE_SUPER_ADMIN']);
        $user->setIsActive(true);
        $user->setPassword($hasher->hashPassword($user, 'senha123'));
        $em->persist($user);
        $em->persist(new UserTenant($user, $tenant));
        $em->flush();

        return [$user, $tenant];
    }

    private function criarPasta(Tenant $tenant): Pasta
    {
        $em    = static::getContainer()->get(EntityManagerInterface::class);
        $pasta = new Pasta();
        $pasta->setNup('NUP-PEX-ARR-' . uniqid());
        $pasta->setTenant($tenant);
        $em->persist($pasta);
        $em->flush();

        return $pasta;
    }

    private function criarDocumento(Pasta $pasta, Tenant $tenant, string $nomeOriginal): PastaDocumento
    {
        $em  = static::getContainer()->get(EntityManagerInterface::class);
        $doc = new PastaDocumento();
        $doc->setTitulo($nomeOriginal);
        $doc->setCategoria(PastaDocumento::CATEGORIA_DEMAIS);
        $doc->setCaminhoArquivo('uploads/fake/' . $nomeOriginal);
        $doc->setNomeOriginal($nomeOriginal);
        $doc->setMimeType('application/pdf');
        $doc->setTamanhoBytes(1024);
        $doc->setPasta($pasta);
        $doc->setTenant($tenant);
        $pasta->addDocumento($doc);
        $em->persist($doc);
        $em->flush();

        return $doc;
    }

    private function abrir(KernelBrowser $client, Pasta $pasta): Crawler
    {
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        $crawler = $client->request('GET', "/pasta/{$pasta->getId()}");
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    #[TestDox('a aba Documentos é o explorador, com os sugeridos dentro do cartão do checklist — e nada do gerenciador antigo')]
    public function testAbaTemSugeridosEDepoisOExplorador(): void
    {
        $client          = static::createClient();
        [$user, $tenant] = $this->criarUsuarioAdmin();
        $pasta           = $this->criarPasta($tenant);
        $this->logarComTenant($client, $user, $tenant);
        $crawler = $this->abrir($client, $pasta);

        self::assertCount(1, $crawler->filter('#documentos > #pexExplorador'));
        self::assertCount(0, $crawler->filter('#documentos > #documentosSugeridos'), 'desde o L3 o painel não é mais cartão próprio acima do explorador');
        self::assertCount(1, $crawler->filter('#pexExplorador > #pexChecklist > .pex-ck-corpo > #documentosSugeridos'), 'mora no cartão do checklist (dc L2112)');

        // O fm compartilhado com a Cobrança não existe mais nesta tela — nem markup, nem assets.
        self::assertCount(0, $crawler->filter('#fileManager'), 'dois gerenciadores brigariam pelos mesmos ids globais');
        self::assertCount(0, $crawler->filter('link[href*="pasta-arquivos"]'));
        self::assertCount(0, $crawler->filter('script[src*="pasta-arquivos"]'));
        self::assertCount(1, $crawler->filter('link[href*="pasta-explorador.css"]'));
        self::assertCount(1, $crawler->filter('script[src*="pasta-explorador.js"]'));
    }

    #[TestDox('ordem dos blocos (dc L2024/2079/2181/2295): faixa → checklist → corpo → rodapé, como filhos diretos')]
    public function testOrdemDosBlocosDoExplorador(): void
    {
        $client          = static::createClient();
        [$user, $tenant] = $this->criarUsuarioAdmin();
        $pasta           = $this->criarPasta($tenant);
        $this->criarDocumento($pasta, $tenant, 'a.pdf');
        $this->logarComTenant($client, $user, $tenant);
        $crawler = $this->abrir($client, $pasta);

        self::assertCount(1, $crawler->filter('#pexExplorador > .pex-cab:first-child'), 'a faixa de cabeçalho abre o cartão');
        self::assertCount(1, $crawler->filter('#pexExplorador > #pexChecklist'), 'o checklist é FAIXA no topo, filho direto do explorador — não coluna lateral');
        self::assertCount(1, $crawler->filter('#pexExplorador > #pexChecklist ~ .pex-corpo'), 'o checklist vem ANTES do corpo');
        self::assertCount(0, $crawler->filter('#pexExplorador > .pex-corpo ~ #pexChecklist'), 'nunca depois dele');
        self::assertCount(1, $crawler->filter('#pexExplorador > .pex-rodape:last-child'), 'o rodapé com totais fecha o cartão');

        // A barra de upload e o aviso de duplicado ficam entre o checklist e o corpo, nesta ordem.
        self::assertCount(1, $crawler->filter('#pexExplorador > #pexUploadBar + #uploadDuplicadosAviso + .pex-corpo'));

        // Dentro do corpo: a lista é filha direta (é nela que o JS despeja o DocumentFragment).
        self::assertCount(1, $crawler->filter('#pexExplorador > .pex-corpo > #pexLista'));
        // O painel de detalhes é o irmão IMEDIATO da lista, no mesmo corpo (dc L2190/2271): é o
        // que deixa a grade do corpo pô-lo AO LADO dela — em outro lugar viraria um bloco solto.
        self::assertCount(1, $crawler->filter('#pexExplorador > .pex-corpo > #pexLista + aside#pexPainel'));
        self::assertCount(0, $crawler->filter('#pexLista #pexPainel'), 'o painel não pode cair dentro da lista que o JS esvazia a cada render');
        self::assertCount(1, $crawler->filter('.pex-corpo > #pexTrilha'), 'trilha própria do explorador, no corpo');
        self::assertCount(1, $crawler->filter('.pex-corpo > #pexCabecalho'));
    }

    #[TestDox('a faixa tem busca, "Nova pasta" e "ANEXAR" com clipe; Organizar e Visualizar só com o que faz alguma coisa')]
    public function testFaixaDeCabecalho(): void
    {
        $client          = static::createClient();
        [$user, $tenant] = $this->criarUsuarioAdmin();
        $pasta           = $this->criarPasta($tenant);
        $this->criarDocumento($pasta, $tenant, 'a.pdf');
        $this->logarComTenant($client, $user, $tenant);
        $crawler = $this->abrir($client, $pasta);

        self::assertCount(1, $crawler->filter('.pex-cab > .pex-busca > #pexBusca[placeholder="Buscar arquivos e pastas…"]'));
        self::assertSame('1', trim($crawler->filter('.pex-cab > .pex-titulo > #pexContagem')->text()), 'a contagem de arquivos vive na faixa');
        self::assertCount(1, $crawler->filter('.pex-cab > #pexNovaPasta > .bi-folder-plus'));
        self::assertSame('Nova pasta', trim($crawler->filter('#pexNovaPasta')->text()));
        self::assertCount(1, $crawler->filter('.pex-cab > #pexAnexar > .bi-paperclip'), 'Anexar com clipe (o 1.2.3), não "Enviar" com upload');
        self::assertSame('Anexar', trim($crawler->filter('#pexAnexar')->text()), 'maiúsculas são do CSS (text-transform), não do texto');

        // Organizar: Classificar por (Manual 1º, S-5) + coluna Categoria desligada (S-2) + Restaurar.
        self::assertSame(
            ['manual', 'nome', 'tipo', 'tamanho', 'data', 'categoria'],
            $crawler->filter('#pexOrganizarMenu #pexClassificar > [data-pex-classificar]')->each(fn (Crawler $n) => $n->attr('data-pex-classificar'))
        );
        self::assertSame('true', $crawler->filter('#pexClassificar > [data-pex-classificar="manual"]')->attr('aria-checked'), 'Manual é o padrão');
        self::assertNotNull($crawler->filter('#pexClassificar > [data-pex-classificar="categoria"]')->attr('hidden'), 'a pílula Categoria só aparece com a coluna ligada');
        self::assertSame('false', $crawler->filter('#pexOrganizarMenu [data-pex-coluna="categoria"]')->attr('aria-checked'), 'coluna Categoria nasce desligada');
        self::assertCount(1, $crawler->filter('#pexOrganizarMenu > #pexRestaurar'));
    }

    #[TestDox('Visualizar (dc EXP_MODOS): os oito modos na ordem do desenho, Detalhes marcado, e o "Painel de detalhes" desligado')]
    public function testMenuVisualizarComOsOitoModos(): void
    {
        $client          = static::createClient();
        [$user, $tenant] = $this->criarUsuarioAdmin();
        $pasta           = $this->criarPasta($tenant);
        $this->logarComTenant($client, $user, $tenant);
        $crawler = $this->abrir($client, $pasta);

        $modos = $crawler->filter('#pexVisualizarMenu > [role="menuitemradio"][data-pex-modo]');
        self::assertSame(
            ['xg', 'g', 'm', 'p', 'lista', 'det', 'blocos', 'cont'],
            $modos->each(fn (Crawler $n) => $n->attr('data-pex-modo')),
            'os oito modos do desenho, na ordem dele'
        );
        self::assertSame(
            ['Ícones extra grandes', 'Ícones grandes', 'Ícones médios', 'Ícones pequenos', 'Lista', 'Detalhes', 'Blocos', 'Conteúdo'],
            $modos->each(fn (Crawler $n) => trim($n->text()))
        );
        self::assertSame(
            ['bi-display', 'bi-laptop', 'bi-tablet-landscape', 'bi-grid', 'bi-list', 'bi-list-columns-reverse', 'bi-view-list', 'bi-card-list'],
            $modos->each(fn (Crawler $n) => trim(str_replace('bi ', '', (string) $n->filter('i.bi')->attr('class')))),
            'ícones do EXP_MODOS'
        );
        self::assertSame(
            ['false', 'false', 'false', 'false', 'false', 'true', 'false', 'false'],
            $modos->each(fn (Crawler $n) => $n->attr('aria-checked')),
            'Detalhes é o padrão (dc expModo: "det")'
        );
        // Cada rádio tem o ponto de 6px que marca o ativo.
        self::assertCount(8, $crawler->filter('#pexVisualizarMenu > [role="menuitemradio"] > .pex-ponto:first-child'));

        // Separador e depois o checkbox do painel, que nasce desligado (dc expPainel: false).
        $painel = $crawler->filter('#pexVisualizarMenu > .pex-pop-sep + #pexPainelAlternar[role="menuitemcheckbox"]');
        self::assertCount(1, $painel);
        self::assertSame('false', $painel->attr('aria-checked'));
        self::assertCount(1, $painel->filter('.bi-layout-sidebar-reverse'));
        self::assertSame('Painel de detalhes', trim($painel->text()));
        // M9.1 (dc 02 VS 31.10.26, L2197): logo depois, o "Painel de visualização". O aria-checked
        // real é do JS (a preferência pex:previa nasce ligada); o servidor não sabe dela.
        $previa = $crawler->filter('#pexVisualizarMenu > #pexPainelAlternar + #pexPreviaAlternar[role="menuitemcheckbox"]');
        self::assertCount(1, $previa);
        self::assertCount(1, $previa->filter('.pex-ponto + .bi-layout-split'));
        self::assertSame('Painel de visualização', trim($previa->text()));
        self::assertSame('Mostra o conteúdo do arquivo selecionado ao lado da lista (Alt+P)', $previa->attr('title'));
        self::assertCount(2, $crawler->filter('#pexVisualizarMenu [role="menuitemcheckbox"]'));
    }

    #[TestDox('M9.1 painel de visualização (dc 02 VS 31.10.26, L2404-2426): logo depois do painel de detalhes, no corpo, com cabeçalho, botões e o aviso de nada selecionado')]
    public function testPainelDeVisualizacaoEstatico(): void
    {
        $client          = static::createClient();
        [$user, $tenant] = $this->criarUsuarioAdmin();
        $pasta           = $this->criarPasta($tenant);
        $this->criarDocumento($pasta, $tenant, 'a.pdf');
        $this->logarComTenant($client, $user, $tenant);
        $crawler = $this->abrir($client, $pasta);

        // Ao lado da lista pela grade do .pex-corpo: irmão do painel de detalhes, nunca dentro da
        // lista que o JS esvazia a cada render.
        $previa = $crawler->filter('#pexExplorador > .pex-corpo > #pexLista + aside#pexPainel + aside#pexPrevia[data-prev="1"]');
        self::assertCount(1, $previa);
        self::assertCount(0, $crawler->filter('#pexLista #pexPrevia'));
        self::assertNotNull($previa->attr('hidden'), 'quem mostra é o JS, pela preferência pex:previa');
        self::assertSame('Painel de visualização', $previa->attr('aria-label'));

        // Cabeçalho: ícone, título/meta, tela cheia (só com arquivo) e fechar — nessa ordem.
        self::assertCount(1, $previa->filter('#pexPrevia > .pex-previa-cab > .bi-layout-split.pex-previa-ico + .pex-previa-titulo + #pexPreviaTelaCheia[hidden] + #pexPreviaFechar'));
        self::assertSame('Painel de visualização', trim($previa->filter('.pex-previa-titulo > #pexPreviaNome')->text()));
        self::assertCount(1, $previa->filter('.pex-previa-titulo > #pexPreviaNome + #pexPreviaMeta[hidden]'));
        self::assertSame('Abrir em tela cheia (Espaço)', $previa->filter('#pexPreviaTelaCheia')->attr('title'));
        self::assertSame('Abrir em tela cheia', $previa->filter('#pexPreviaTelaCheia')->attr('aria-label'));
        self::assertCount(1, $previa->filter('#pexPreviaTelaCheia > .bi-arrows-fullscreen'));
        self::assertSame('Fechar o painel de visualização (Alt+P)', $previa->filter('#pexPreviaFechar')->attr('title'));
        self::assertSame('Fechar o painel de visualização', $previa->filter('#pexPreviaFechar')->attr('aria-label'));
        self::assertCount(1, $previa->filter('#pexPreviaFechar > .bi-x-lg'));

        // Corpo: o alvo do visualizador (vazio, oculto) e o aviso de nada selecionado.
        self::assertCount(1, $previa->filter('#pexPrevia > .pex-previa-corpo > #pexPreviaAlvo[hidden] + #pexPreviaSem'));
        self::assertSame('', trim($previa->filter('#pexPreviaAlvo')->html()), 'o conteúdo é do VisualizadorDocumento, no navegador');
        self::assertCount(1, $previa->filter('#pexPreviaSem > i#pexPreviaSemIcone.bi-file-earmark-text + #pexPreviaSemTexto'));
        self::assertSame('Selecione um arquivo para visualizar o conteúdo aqui, sem abrir.', trim($previa->filter('#pexPreviaSemTexto')->text()));
    }

    #[TestDox('Organizar (dc L2038-2063): Ordem das colunas, Classificar por, Colunas, Tipo de documento com os 8 grupos e Restaurar — nessa ordem')]
    public function testMenuOrganizarCompleto(): void
    {
        $client          = static::createClient();
        [$user, $tenant] = $this->criarUsuarioAdmin();
        $pasta           = $this->criarPasta($tenant);
        $this->logarComTenant($client, $user, $tenant);
        $crawler = $this->abrir($client, $pasta);

        $menu = '#pexOrganizarMenu';
        self::assertSame(
            ['Ordem das colunas', 'Classificar por', 'Colunas', 'Tipo de documento'],
            $crawler->filter($menu . ' > .pex-pop-rotulo')->each(fn (Crawler $n) => trim($n->text())),
            'as seções do Organizar na ordem do desenho (Colunas/Categoria é a 5ª coluna opcional, S-2)'
        );
        // Ordem das colunas: o contêiner que o JS preenche vem logo depois do rótulo, e a nota do
        // arraste pelo título logo depois dele.
        self::assertCount(1, $crawler->filter($menu . ' > .pex-pop-rotulo + #pexOrdemColunas + .pex-pop-nota'));
        self::assertSame('', trim($crawler->filter('#pexOrdemColunas')->html()), 'a ordem é preferência do usuário: quem monta é o JS');

        // Tipo de documento: os 8 grupos do TIPOS_DOC, "Todos" marcado, cada um com a contagem.
        $tipos = $crawler->filter($menu . ' > #pexFiltroTipo > [role="menuitemradio"][data-pex-filtro]');
        self::assertSame(
            ['todos', 'pastas', 'pdf', 'word', 'excel', 'img', 'zip', 'outros'],
            $tipos->each(fn (Crawler $n) => $n->attr('data-pex-filtro'))
        );
        self::assertSame(
            ['Todos os itens', 'Pastas', 'PDF', 'Word', 'Excel', 'Imagens', 'Compactados', 'Outros'],
            $tipos->each(fn (Crawler $n) => trim($n->filter('.pex-filtro-rotulo')->text()))
        );
        self::assertSame(
            ['true', 'false', 'false', 'false', 'false', 'false', 'false', 'false'],
            $tipos->each(fn (Crawler $n) => $n->attr('aria-checked')),
            'nasce em "Todos os itens" (dc expTipoF: "todos")'
        );
        self::assertCount(8, $crawler->filter('#pexFiltroTipo > [data-pex-filtro] > .pex-filtro-n'));

        // Restaurar fecha o menu, depois do filtro.
        self::assertCount(1, $crawler->filter($menu . ' > #pexFiltroTipo + .pex-pop-sep + #pexRestaurar'));

        // Botão: selo "1" do filtro nasce oculto; chip "Mostrando somente" também, no topo do corpo.
        self::assertNotNull($crawler->filter('#pexOrganizar > #pexFiltroSelo')->attr('hidden'));
        self::assertCount(1, $crawler->filter('.pex-corpo > #pexFiltroInfo[hidden] + #pexBuscaInfo'), 'o chip do filtro vem antes da contagem da busca (dc L2184)');
        self::assertCount(1, $crawler->filter('#pexFiltroInfo .pex-filtro-chip > #pexFiltroLimpar[aria-label="Remover filtro"]'));
    }

    #[TestDox('painel de detalhes: nasce oculto, com o vazio do desenho, e as propriedades reais (L2b) só no JS')]
    public function testPainelDeDetalhesEstatico(): void
    {
        $client          = static::createClient();
        [$user, $tenant] = $this->criarUsuarioAdmin();
        $pasta           = $this->criarPasta($tenant);
        $this->criarDocumento($pasta, $tenant, 'a.pdf');
        $this->logarComTenant($client, $user, $tenant);
        $crawler = $this->abrir($client, $pasta);

        $painel = $crawler->filter('.pex-corpo > aside#pexPainel');
        self::assertCount(1, $painel);
        self::assertNotNull($painel->attr('hidden'), 'o desenho começa com o painel desligado; quem liga é a preferência pex:painel');
        self::assertCount(1, $painel->filter('#pexPainel > #pexPainelVazio > .bi-layout-sidebar-reverse'));
        self::assertSame('Selecione uma pasta ou arquivo para ver os detalhes.', trim($painel->filter('#pexPainelVazio > span')->text()));
        self::assertCount(1, $painel->filter('#pexPainel > #pexPainelVazio + #pexPainelSel[hidden]'));
        self::assertSame('', trim($painel->filter('#pexPainelSel')->html()), 'as propriedades do item selecionado são do JS, a partir de #pexDados');

        // L2b: o painel mostra enviadoPor/paginas/modificadoEm do #pexDados — os RÓTULOS moram
        // no JS (o desenho, `pProps` L4953, rotula a data de "Modificado"), nunca no HTML estático.
        $js = (string) file_get_contents(__DIR__ . '/../../../public/js/pasta-explorador.js');
        foreach (['Enviado por' => 'prop_enviado_por', 'Modificado' => 'col_data', 'Páginas' => 'prop_paginas'] as $rotulo => $chave) {
            self::assertTextoDoScript($rotulo, 'explorador.' . $chave, $js); // linha do painel de detalhes
        }
        foreach (['Enviado por', 'Modificado', 'Páginas'] as $rotulo) {
            self::assertStringNotContainsString($rotulo, $painel->html(), 'as propriedades nascem do JS, não do Twig');
        }
    }

    #[TestDox('cabeçalho estático de Detalhes: Nome, Tipo, Tamanho, Modificado — botões com a chave de classificar e aria-sort=none')]
    public function testCabecalhoDasColunas(): void
    {
        $client          = static::createClient();
        [$user, $tenant] = $this->criarUsuarioAdmin();
        $pasta           = $this->criarPasta($tenant);
        $this->criarDocumento($pasta, $tenant, 'a.pdf');
        $this->logarComTenant($client, $user, $tenant);
        $crawler = $this->abrir($client, $pasta);

        self::assertSame(
            ['nome', 'tipo', 'tamanho', 'data'],
            $crawler->filter('#pexCabecalho > .pex-col > [data-pex-classificar]')->each(fn (Crawler $n) => $n->attr('data-pex-classificar')),
            'as quatro colunas do desenho, na ordem; Categoria entra por JS quando ligada'
        );
        self::assertSame(
            ['none', 'none', 'none', 'none'],
            $crawler->filter('#pexCabecalho > .pex-col[aria-sort]')->each(fn (Crawler $n) => $n->attr('aria-sort')),
            'nenhuma coluna manda até alguém clicar'
        );
        // A lista nasce VAZIA no HTML: quem a preenche é o JS, a partir de #pexDados.
        self::assertSame('', trim($crawler->filter('#pexLista')->html()), 'linha pronta no HTML é o que a pasta de 1.128 docs não pode ter');
        self::assertCount(1, $crawler->filter('.pex-corpo > script#pexDados[type="application/json"]'));
    }

    #[TestDox('caixa "selecionar todos os visíveis": na coluna Nome do cabeçalho do Detalhes, antes do botão de classificar; nos demais modos, faixa própria entre a trilha e o cabeçalho, oculta')]
    public function testCaixasSelecionarTodos(): void
    {
        $client          = static::createClient();
        [$user, $tenant] = $this->criarUsuarioAdmin();
        $pasta           = $this->criarPasta($tenant);
        $this->criarDocumento($pasta, $tenant, 'a.pdf');
        $this->logarComTenant($client, $user, $tenant);
        $crawler = $this->abrir($client, $pasta);

        $rotulo = 'Selecionar todos os itens visíveis';
        // Detalhes: dentro da célula Nome do cabeçalho, sem coluna própria (a grade não muda).
        self::assertCount(1, $crawler->filter('#pexCabecalho > .pex-col-nome > .pex-chk:first-child > input#pexTodosCab[type="checkbox"].pex-chk-in + .pex-chk-caixa[aria-hidden="true"]'));
        self::assertCount(1, $crawler->filter('#pexCabecalho > .pex-col-nome > .pex-chk + button[data-pex-classificar="nome"]'));
        self::assertSame($rotulo, $crawler->filter('#pexTodosCab')->attr('aria-label'));
        self::assertCount(0, $crawler->filter('#pexCabecalho > .pex-chk'), 'não é coluna nova do cabeçalho');

        // Demais modos: faixa entre a trilha e o cabeçalho, nasce oculta (o JS liga).
        self::assertCount(1, $crawler->filter('.pex-corpo > #pexTrilha + #pexTodos[hidden] + #pexCabecalho'));
        self::assertCount(1, $crawler->filter('#pexTodos > .pex-chk > input#pexTodosFaixa[type="checkbox"].pex-chk-in + .pex-chk-caixa'));
        self::assertCount(1, $crawler->filter('#pexTodos > .pex-chk + label.pex-todos-txt[for="pexTodosFaixa"]'));
        self::assertSame($rotulo, $crawler->filter('#pexTodosFaixa')->attr('aria-label'));

        // As duas nascem desligadas; o JS liga com itens na tela.
        foreach (['#pexTodosCab', '#pexTodosFaixa'] as $sel) {
            self::assertNotNull($crawler->filter($sel)->attr('disabled'));
            self::assertNull($crawler->filter($sel)->attr('aria-checked'), 'checkbox nativo não leva aria-checked');
        }
        // As caixas das linhas são do JS: a lista nasce vazia no HTML.
        self::assertCount(0, $crawler->filter('#pexLista .pex-chk'));
    }

    #[TestDox('os ids do checklist (contrato com o JS inline) continuam todos dentro de #pexChecklist')]
    public function testIdsDoChecklistDentroDaFaixa(): void
    {
        $client          = static::createClient();
        [$user, $tenant] = $this->criarUsuarioAdmin();
        $pasta           = $this->criarPasta($tenant);
        $this->logarComTenant($client, $user, $tenant);
        $crawler = $this->abrir($client, $pasta);

        foreach (['checklistLista', 'checklistBadge', 'checklistBarra', 'btnChecklistEditar', 'btnChecklistAdicionar', 'btnChecklistModelos', 'checklistFormAdicionar', 'checklistModelosPainel', 'checklistModelosLista'] as $id) {
            self::assertCount(1, $crawler->filter('#pexChecklist #' . $id), "#{$id} é contrato com o JS e tem de continuar dentro do checklist");
        }
        self::assertCount(1, $crawler->filter('#pexChecklist > .pex-ck-cab'), 'cabeçalho da faixa');
        self::assertCount(1, $crawler->filter('#pexChecklist > .pex-ck-corpo > #checklistLista'), 'a lista mora no corpo da faixa');
    }

    #[TestDox('Cobrança ajuste 10 B2: o botão Documentos vive dentro de um [role=tablist] com irmãos')]
    public function testBotaoDocumentosViveDentroDeTablistComIrmaos(): void
    {
        $client          = static::createClient();
        [$user, $tenant] = $this->criarUsuarioAdmin();
        $pasta           = $this->criarPasta($tenant);
        $this->logarComTenant($client, $user, $tenant);
        $crawler = $this->abrir($client, $pasta);

        /* `#documentos-tab` dentro de `[role="tablist"]` é contrato de três lados
           (`data-ps-ir-aba`, `pasta-show.js#abaDoFragmento` e os testes). O gancho é
           `[role="tablist"]` e não `.nav-tabs`: o redesenho de 26/08 trocou o <ul> pelo
           controle segmentado `.ps-abas`. */
        self::assertCount(1, $crawler->filter('[role="tablist"] #documentos-tab'));
        self::assertGreaterThan(1, $crawler->filter('#pastaTabs [data-bs-toggle="tab"]')->count(), 'o container precisa ter outras abas');
        self::assertCount(1, $crawler->filter('#documentos[role="tabpanel"][aria-labelledby="documentos-tab"]'));
    }

    #[TestDox('a barra de progresso do checklist reflete os itens concluídos, e não um número solto')]
    public function testBarraDeProgressoDoChecklist(): void
    {
        $client          = static::createClient();
        [$user, $tenant] = $this->criarUsuarioAdmin();
        $pasta           = $this->criarPasta($tenant);
        $em              = static::getContainer()->get(EntityManagerInterface::class);

        // 4 itens, 1 concluído → 25%.
        foreach ([true, false, false, false] as $i => $concluido) {
            $item = new PastaChecklistItem();
            $item->setPasta($pasta);
            $item->setTenant($tenant);
            $item->setTitulo('Item ' . $i);
            $item->setOrdem($i);
            if ($concluido) {
                $item->toggle();
            }
            $em->persist($item);
        }
        $em->flush();

        $this->logarComTenant($client, $user, $tenant);
        $crawler = $this->abrir($client, $pasta);

        self::assertSame('1/4 itens', trim($crawler->filter('#checklistBadge')->text()));
        self::assertStringContainsString(
            'width: 25%',
            (string) $crawler->filter('#checklistBarra')->attr('style'),
            'a barra vem preenchida do servidor — não pode depender do JS para deixar de mentir no primeiro paint'
        );
        self::assertStringContainsString('incompleto', (string) $crawler->filter('#checklistBarra')->attr('class'));
        self::assertStringContainsString('incompleto', (string) $crawler->filter('#checklistBadge')->attr('class'));
    }

    #[TestDox('checklist sem item nenhum não divide por zero nem nasce dizendo 100%')]
    public function testChecklistVazioNaoDividePorZero(): void
    {
        $client          = static::createClient();
        [$user, $tenant] = $this->criarUsuarioAdmin();
        $pasta           = $this->criarPasta($tenant);
        $this->logarComTenant($client, $user, $tenant);
        $crawler = $this->abrir($client, $pasta);

        self::assertSame('0/0 itens', trim($crawler->filter('#checklistBadge')->text()));
        self::assertStringContainsString('width: 0%', (string) $crawler->filter('#checklistBarra')->attr('style'));

        /* Compara a LISTA de classes, não substring: "incompleto" contém "completo". */
        $classes = preg_split('/\s+/', trim((string) $crawler->filter('#checklistBadge')->attr('class')));
        self::assertContains('incompleto', $classes);
        self::assertNotContains('completo', $classes, '0/0 não é documentação conferida: é documentação não listada');
    }

    #[TestDox('nenhum modal mora dentro de um painel de aba; os três do explorador existem uma vez, fora de .ps-page')]
    public function testModaisForaDoPainelAnimado(): void
    {
        $client          = static::createClient();
        [$user, $tenant] = $this->criarUsuarioAdmin();
        $pasta           = $this->criarPasta($tenant);
        $this->criarDocumento($pasta, $tenant, 'a.pdf');
        $this->criarDocumento($pasta, $tenant, 'b.pdf');
        $this->logarComTenant($client, $user, $tenant);
        $crawler = $this->abrir($client, $pasta);

        /* Modal é `position: fixed`. Um ancestral com `transform` — inclusive o que vem da
           animação de entrada dos painéis — vira o bloco de contenção dele, e o modal cai
           ABAIXO do `.modal-backdrop`: aparece e não aceita clique nem digitação. */
        $dentro = $crawler->filter('.ps-paineis .modal')->each(fn (Crawler $n) => $n->attr('id') ?? '(sem id)');
        self::assertSame([], $dentro, 'estes modais estão dentro de um painel animado e vão ficar inertes: ' . implode(', ', $dentro));

        foreach (['pexDestinoModal', 'pexEditarModal'] as $id) {
            self::assertCount(1, $crawler->filter('#' . $id), "#{$id} tem de existir UMA vez na página");
            self::assertCount(0, $crawler->filter('.ps-page #' . $id), "#{$id} não pode voltar para dentro de .ps-page");
        }
        // Nova pasta e renomear são INLINE desde o L5 (DOC-53/54): o JS não usa mais o modal de texto.
        self::assertStringNotContainsString('pexInputModal', (string) file_get_contents(__DIR__ . '/../../../public/js/pasta-explorador.js'));
        self::assertCount(0, $crawler->filter('#pexInputModal'), 'o modal de texto ficou órfão no L5 e saiu da página');

        // UM modal de edição para a pasta inteira (DOC-90): com 2 documentos, nenhum `editDocModal<id>`.
        self::assertCount(0, $crawler->filter('[id^="editDocModal"]'), 'um formulário por documento é o que a pasta de 1.128 docs não aguenta');
    }

    #[TestDox('o modal único de edição tem os campos que o POST de pasta_documento_edit lê, e nasce vazio')]
    public function testModalDeEdicaoUnico(): void
    {
        $client          = static::createClient();
        [$user, $tenant] = $this->criarUsuarioAdmin();
        $pasta           = $this->criarPasta($tenant);
        $this->criarDocumento($pasta, $tenant, 'a.pdf');
        $this->logarComTenant($client, $user, $tenant);
        $crawler = $this->abrir($client, $pasta);

        $form = $crawler->filter('#pexEditarModal form#pexEditarForm[method="post"]');
        self::assertCount(1, $form);
        self::assertSame('', (string) $form->attr('action'), 'o action é preenchido pelo JS com o id da linha');
        self::assertCount(1, $form->filter('input[type="hidden"][name="_token"]#pexEditarToken'));
        self::assertSame('', (string) $form->filter('#pexEditarToken')->attr('value'), 'o token é o da linha (edit_documento_<id>), posto pelo JS');
        self::assertCount(1, $form->filter('input[name="nomeBase"]'));
        self::assertCount(1, $form->filter('input[name="descricao"]'));
        self::assertCount(1, $form->filter('input[name="numero"]'));
        self::assertSame(
            ['PECA', 'PROCURACAO', 'IDENTIFICACAO', 'COMPROVANTE_RESIDENCIA', 'GRATUIDADE_JUSTICA', 'DEMAIS'],
            $form->filter('select[name="categoria"] > option')->each(fn (Crawler $n) => $n->attr('value')),
            'as mesmas categorias do controller, na mesma ordem'
        );

        // Mover para…: a árvore é preenchida pelo JS; o Mover nasce desabilitado até escolher.
        self::assertCount(1, $crawler->filter('#pexDestinoModal #pexDestinoArvore[role="listbox"]'));
        self::assertNotNull($crawler->filter('#pexDestinoModal #pexDestinoConfirmar')->attr('disabled'));
    }

    #[TestDox('L5: barra de seleção entre a contagem da busca e a trilha; menu de contexto por <template>; toast e laço nascem ocultos; a lista é um listbox múltiplo')]
    public function testEstaticosDaInteracao(): void
    {
        $client          = static::createClient();
        [$user, $tenant] = $this->criarUsuarioAdmin();
        $pasta           = $this->criarPasta($tenant);
        $this->criarDocumento($pasta, $tenant, 'a.pdf');
        $this->logarComTenant($client, $user, $tenant);
        $crawler = $this->abrir($client, $pasta);

        // Barra de seleção (dc L2194): logo abaixo da contagem da busca e acima da trilha, oculta.
        self::assertCount(1, $crawler->filter('.pex-corpo > #pexBuscaInfo + #pexSelecao[hidden] + #pexTrilha'));
        self::assertCount(1, $crawler->filter('#pexSelecao > #pexSelecaoLimpar[aria-label="Limpar seleção"] + #pexSelecaoTexto'));
        self::assertSame(
            ['baixar', 'copiar', 'recortar', 'renomear', 'tudo', 'excluir'],
            $crawler->filter('#pexSelecao > .pex-selecao-acao[data-pex-sel]')->each(fn (Crawler $n) => $n->attr('data-pex-sel')),
            'a barra é a do desenho (dc `barra` L4844), na ordem dele; "Mover para…" mora no menu de contexto'
        );
        self::assertCount(0, $crawler->filter('#pexSelecao [data-pex-sel="mover"]'));
        self::assertNotNull($crawler->filter('#pexSelecao > [data-pex-sel="baixar"]')->attr('hidden'), 'Baixar nasce oculto — o JS dá o rótulo (Baixar / Baixar (.zip) / Baixar N itens (.zip))');
        self::assertNotNull($crawler->filter('#pexSelecao > [data-pex-sel="renomear"]')->attr('hidden'), 'Renomear só com um item');
        self::assertCount(1, $crawler->filter('#pexSelecao > [data-pex-sel="excluir"].pex-selecao-acao--perigo'));
        self::assertNotNull($crawler->filter('#pexSelecao > [data-pex-sel="copiar"][title="Copiar (Ctrl+C)"]')->attr('hidden'), 'Copiar só com algum arquivo — o JS decide');

        // Menu de contexto (dc L2266): fundo + menu vazios e ocultos; o item vem do <template>.
        self::assertCount(1, $crawler->filter('.pex-corpo > #pexMenuFundo[hidden] + #pexMenu[role="menu"][hidden]'));
        self::assertSame('', trim($crawler->filter('#pexMenu')->html()), 'os itens são montados pelo JS a cada abertura');
        self::assertCount(1, $crawler->filter('.pex-corpo > template#pexMenuItem'));
        $tpl = (string) $crawler->filter('template#pexMenuItem')->html();
        self::assertStringContainsString('class="pex-ctx-item" role="menuitem"', $tpl);
        foreach (['pex-ctx-ico', 'pex-ctx-rotulo', 'pex-ctx-atalho'] as $classe) {
            self::assertStringContainsString($classe, $tpl, "o JS preenche .{$classe}");
        }

        // Toast (dc L2272/L2277) e laço (dc L2264): existem uma vez, ocultos; o "Desfazer" do L7
        // vem logo depois do texto, oculto até uma exclusão.
        self::assertCount(1, $crawler->filter('.pex-corpo > #pexToast[role="status"][hidden] > #pexToastIcone[hidden] + #pexToastTexto + button#pexToastDesfazer[type="button"][hidden]'));
        self::assertSame('Desfazer', trim($crawler->filter('#pexToastDesfazer')->text()));
        // Lixeira (L7): no Organizar, depois do Restaurar padrão; a pasta viva não é lápide.
        self::assertCount(1, $crawler->filter('#pexOrganizarMenu > #pexRestaurar + .pex-pop-sep + button#pexLixeiraAbrir #pexLixeiraN'));
        self::assertSame('0', $crawler->filter('#pexExplorador')->attr('data-pasta-excluida'));
        self::assertCount(1, $crawler->filter('.pex-corpo > #pexLaco[hidden]'));

        // Lista: alvo do teclado e do laço, listbox com seleção múltipla.
        self::assertCount(1, $crawler->filter('#pexLista[tabindex="0"][role="listbox"][aria-multiselectable="true"]'));
        self::assertSame($pasta->getNup(), $crawler->filter('#pexExplorador')->attr('data-pasta-rotulo'), '"Copiar caminho" usa o NUP da pasta');

        // Nenhum dropdown do Bootstrap por linha: o ⋮ (só no toque) abre o menu de contexto.
        self::assertCount(0, $crawler->filter('#pexExplorador .dropdown-menu'));
    }

    #[TestDox('o pré-visualizador continua na página com o Baixar no rodapé, e o aviso de duplicado com seus ids')]
    public function testContratosQuePermanecem(): void
    {
        $client          = static::createClient();
        [$user, $tenant] = $this->criarUsuarioAdmin();
        $pasta           = $this->criarPasta($tenant);
        $this->logarComTenant($client, $user, $tenant);
        $crawler = $this->abrir($client, $pasta);

        self::assertCount(1, $crawler->filter('#previewDocModal .modal-footer #previewDocDownload'), 'tirar o download do clique no nome deixa o usuário SEM caminho se este botão sumir');
        self::assertCount(1, $crawler->filter('#previewDocModal #previewDocConteudo'));
        self::assertCount(1, $crawler->filter('#previewDocModal #previewDocNome'));

        $aviso = $crawler->filter('#pexExplorador > #uploadDuplicadosAviso');
        self::assertCount(1, $aviso);
        self::assertSame('/pasta/__ID__', $aviso->attr('data-url-pasta-tpl'));
        self::assertCount(1, $aviso->filter('#uploadDuplicadosLista'));
        self::assertCount(1, $aviso->filter('#uploadDuplicadosFechar'));

        // Os endereços e tokens de nível de pasta vivem na raiz do explorador.
        $raiz = $crawler->filter('#pexExplorador');
        self::assertSame("/pasta/{$pasta->getId()}/peticionar/upload", $raiz->attr('data-url-upload'));
        self::assertNotEmpty($raiz->attr('data-csrf-upload'));
        self::assertSame("/pasta/{$pasta->getId()}/secao", $raiz->attr('data-url-criar-secao'));
        self::assertSame("/pasta/{$pasta->getId()}/documentos/reordenar", $raiz->attr('data-url-reordenar-docs'));
        self::assertSame("/pasta/{$pasta->getId()}/secoes/reordenar", $raiz->attr('data-url-reordenar-secoes'));
        self::assertSame('/pasta/documento/__ID__/editar', $raiz->attr('data-url-editar-doc-tpl'));
        self::assertSame('/pasta/documento/__ID__/deletar', $raiz->attr('data-url-excluir-doc-tpl'));
        self::assertSame('/pasta/secao/__ID__/mover', $raiz->attr('data-url-mover-tpl'));
    }
}
