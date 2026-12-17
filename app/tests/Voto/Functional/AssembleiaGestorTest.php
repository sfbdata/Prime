<?php

declare(strict_types=1);

namespace App\Tests\Voto\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Master\Entity\RecursoEstado;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Factory\Voto\AssembleiaFactory;
use App\Tests\Factory\Voto\OpcaoDaPautaFactory;
use App\Tests\Factory\Voto\PautaDaAssembleiaFactory;
use App\Tests\Factory\Voto\UnidadeDaAssembleiaFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Voto\Controller\AssembleiaController;
use App\Voto\Controller\MesaDaAssembleiaController;
use App\Voto\Controller\PautasDaAssembleiaController;
use App\Voto\Controller\UnidadesDaAssembleiaController;
use App\Voto\Entity\Assembleia;
use App\Voto\Message\EnviarLinkDaUnidade;
use App\Voto\Entity\LiberacaoDoVoto;
use App\Voto\Entity\OpcaoDaPauta;
use App\Voto\Entity\ParticipacaoNaPauta;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\UseCase\AbrirPautaUseCase;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\BaseDaDecisao;
use App\Voto\Enum\EstadoDaAssembleia;
use App\Voto\Enum\EstadoDaPauta;
use App\Voto\Enum\RegraDeDecisao;
use App\Voto\Enum\TipoDaPauta;
use App\Voto\Repository\OpcaoDaPautaRepository;
use App\Voto\Service\AvisosDoVoto;
use App\Voto\Service\GuardaDaEquipeDoVoto;
use App\Voto\Service\GuiaDoEleitor;
use App\Voto\Service\LeituraDaAssembleia;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Mime\Email;
use Zenstruck\Foundry\Test\Factories;

/**
 * Gestor da assembleia de condomínio pela tela (spec docs/specs/voto-assembleia-condominio.md, seção 1, Gestor):
 * as travas de acesso iguais às de /voto, a posse por escritório (404), o fluxo criar, pautas, unidades, publicar,
 * abrir, encerrar, resultado e ata, e a regra de sigilo: com a pauta aberta, nenhuma tela mostra parcial de votos.
 *
 * Os votos são simulados como a cédula grava (contrato, seção 2): a participação da unidade e a soma no contador da
 * opção por OpcaoDaPautaRepository::somarVoto.
 */
#[CoversClass(AssembleiaController::class)]
#[CoversClass(PautasDaAssembleiaController::class)]
#[CoversClass(MesaDaAssembleiaController::class)]
#[CoversClass(UnidadesDaAssembleiaController::class)]
#[CoversClass(GuardaDaEquipeDoVoto::class)]
#[CoversClass(LeituraDaAssembleia::class)]
#[CoversClass(AvisosDoVoto::class)]
final class AssembleiaGestorTest extends JusPrimeWebTestCase
{
    use Factories;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $escritorio;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->escritorio = TenantFactory::createOne(['name' => 'Condomínio do Voto ' . uniqid()])->_real();
        $this->ligar();
    }

    #[TestDox('Escritório não liberado: as telas e as ações da assembleia recebem 403, como /voto')]
    public function testSemLiberacaoRecebe403(): void
    {
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::createOne(['tenant' => $this->escritorio])->_real();

        $this->client->request('GET', '/voto/assembleias/nova');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/voto/assembleias/nova', ['titulo' => 'AGO', 'peso' => 'fracao']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/voto/assembleias/' . $assembleia->getId() . '/pautas');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/voto/assembleias/' . $assembleia->getId() . '/ata');
        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, $this->contarAssembleias(), 'nada foi criado');
    }

    #[TestDox('Assembleia de outro escritório: telas e ações dão 404, como um id que não existe')]
    public function testAssembleiaDeOutroEscritorioDa404(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $alheia = AssembleiaFactory::new()->publicada()->create()->_real();
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $alheia])->comOpcoesPadrao()->create()->_real();
        $unidade = UnidadeDaAssembleiaFactory::createOne(['assembleia' => $alheia])->_real();
        $a = $alheia->getId();
        $p = $pauta->getId();

        foreach (['/editar', '/pautas', '/unidades', '/unidades/andamento-do-envio', '/ata', '/pautas/' . $p . '/assistir'] as $tela) {
            $this->client->request('GET', '/voto/assembleias/' . $a . $tela);
            self::assertResponseStatusCodeSame(404, $tela);
        }
        $token = $this->tokenValido('voto_assembleia_' . $a);
        $u = $unidade->getId();
        $acoes = [
            '/editar', '/publicar', '/pautas/' . $p . '/abrir', '/pautas/' . $p . '/encerrar', '/pautas/' . $p . '/prazo',
            '/pautas', '/pautas/modelo', '/pautas/' . $p . '/editar', '/unidades/' . $u . '/novo-link', '/unidades/' . $u . '/editar', '/unidades/importar',
            '/unidades/enviar-links', '/unidades/' . $u . '/reenviar', '/pautas/' . $p . '/remover', '/unidades/' . $u . '/remover',
            '/pautas/' . $p . '/mover/cima', '/pautas/' . $p . '/mover/baixo', '/pautas/' . $p . '/duplicar',
        ];
        foreach ($acoes as $acao) {
            $this->client->request('POST', '/voto/assembleias/' . $a . $acao, [
                '_token' => $token, 'lista' => '999;Z', 'minutos' => '5', 'titulo' => 'Pauta invasora', 'modelo' => 'condominio_ago',
                'opcao_numero' => ['1', '2'], 'opcao_rotulo' => ['Sim', 'Não'],
            ]);
            self::assertResponseStatusCodeSame(404, $acao);
            self::assertEmailCount(0, null, $acao);
        }
        // Pelo banco: o filtro de tenant da sessão esconderia as linhas do outro escritório do EntityManager.
        $banco = $this->em->getConnection();
        $pautaNoBanco = $banco->fetchAssociative('SELECT estado, titulo, prazo_ate FROM voto.assembleia_pauta WHERE id = ?', [$p]);
        self::assertSame('aguardando', $pautaNoBanco['estado'] ?? null, 'a pauta alheia não foi aberta nem removida');
        self::assertSame($pauta->getTitulo(), $pautaNoBanco['titulo'], 'a pauta alheia não foi editada');
        self::assertNull($pautaNoBanco['prazo_ate'], 'nem ganhou prazo');
        self::assertSame(1, (int) $banco->fetchOne('SELECT COUNT(*) FROM voto.assembleia_pauta WHERE assembleia_id = ?', [$a]), 'nenhuma pauta criada');
        self::assertSame($unidade->getSemente(), $banco->fetchOne('SELECT semente FROM voto.assembleia_unidade WHERE id = ?', [$u]), 'o link alheio não mudou');
        self::assertNull($banco->fetchOne('SELECT link_enviado_em FROM voto.assembleia_unidade WHERE id = ?', [$u]), 'nenhum link enviado');
        self::assertSame(1, (int) $banco->fetchOne('SELECT COUNT(*) FROM voto.assembleia_unidade WHERE assembleia_id = ?', [$a]), 'nada importado nem removido');
    }

    /**
     * Cartão enxuto do Painel (A2) e janela "Abrir votação" (A3) da assembleia publicada: a linha visível só tem
     * Relatório consolidado e o menu de três pontos; Pautas, Unidades e links, Link e QR Code e Resultados ficam
     * só dentro do menu; a abertura mora na janela do desenho, não mais na linha da pauta.
     */
    private function conferirCartaoEnxutoEJanelaDeAbrir(Crawler $cartao, int $id): void
    {
        $linha = $cartao->filter('.voto-acoes');
        $faixa = $cartao->filter('#assembleia-' . $id . ' > .vEvH');
        self::assertCount(1, $faixa->filter('.vChip + .vKw > button.vK[aria-label="Mais opções"]'), 'menu na faixa do nome, depois do chip');
        self::assertCount(0, $linha->filter('.vKw'));
        self::assertSame(
            ['Pautas', 'Unidades e links', 'Link e QR Code', 'Resultados', 'Conduzir no telão (modo assembleia)', 'Lembrar quem não votou'],
            $faixa->filter('.vKw > .vKm > a')->each(static fn (Crawler $c): string => trim($c->text())),
            'publicada: a configuração está bloqueada, então "Editar configuração" não entra',
        );
        self::assertSame(['Relatório consolidado', 'Conduzir no telão'], $linha->filter('.voto-acoes > .vB')->each(static fn (Crawler $c): string => trim($c->text())));
        self::assertCount(0, $cartao->filter('.voto-pauta select.voto-mesa-conv, .voto-pauta .voto-mesa-min, .voto-pauta button[name="modo"][value="minutos"]'), 'a convocação e os minutos saíram da linha da pauta');

        $pauta = $cartao->filter('.voto-pauta[data-situacao="publicada"]')->first();
        self::assertSame('Abrir votação', trim($pauta->filter('.voto-pauta-acoes > button[data-voto-janela]')->text()));
        $janela = $pauta->filter('.voto-pauta-acoes > .vModAbrir[hidden][data-voto-janela-raiz] > .vModC[role="dialog"]');
        self::assertCount(1, $janela);
        self::assertStringContainsString('/voto/assembleias/' . $id . '/pautas/', (string) $janela->filter('form')->attr('action'));
        self::assertSame(['1ª convocação', '2ª convocação'], $janela->filter('select[name="convocacao"] > option')->each(static fn (Crawler $c): string => trim($c->text())));
        self::assertSame(
            ['Sem prazo: a mesa encerra quando decidir', 'Por tempo definido'],
            $janela->filter('select[name="duracao"] > option')->each(static fn (Crawler $c): string => trim($c->text())),
        );
        self::assertCount(1, $janela->filter('label[data-voto-minutos] > input[name="minutos"]'));
        self::assertSame('Cancelar', trim($janela->filter('.vModRodape > button[type="button"]')->text()));
        self::assertSame('Abrir votação', trim($janela->filter('.vModRodape > button[type="submit"]')->text()));
        self::assertSame($pauta->filter('.voto-pauta-nome')->text() === '' ? '' : trim((string) preg_replace('/^\d+\.\s*/', '', $pauta->filter('.voto-pauta-nome')->text())), trim($janela->filter('.vModCorpo > b')->text()), 'título da janela: só o nome da pauta');
        self::assertStringNotContainsString('—', $janela->html());

        // Regressão: a divulgação tem a janela própria (.vqModal) e o JS/CSS novos não podem tocar nela.
        $divulgacao = $this->client->request('GET', '/voto/assembleias/' . $id . '/divulgacao');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $divulgacao->filter('.vqModal'));
        self::assertCount(0, $divulgacao->filter('.vqModal[data-voto-janela-raiz], .vqModal.vModAbrir, .vqModal.vModConfirma'));
        self::assertCount(0, $divulgacao->filter('[data-voto-janela-raiz]'));
    }

    #[TestDox('Fluxo do gestor: criar, pautas, unidades, publicar, abrir, votar, encerrar, resultado por fração e ata')]
    public function testFluxoDoGestor(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());

        // Painel vazio e criação
        $painel = $this->client->request('GET', '/voto?aba=ges');
        self::assertResponseIsSuccessful();
        self::assertSame('Nenhuma votação ainda. Use Nova assembleia.', trim($painel->filter('.voto-tela > .voto-painel[data-aba="ges"] .voto-vazio')->text()));
        self::assertCount(0, $painel->filter('.voto-demonstracao'), 'a assembleia é votação real: sem a faixa de demonstração');
        $form = $this->client->request('GET', '/voto/assembleias/nova')->selectButton('Continuar')->form(['titulo' => 'AGO Residencial Jardim 2026']);
        $this->client->submit($form);
        self::assertResponseRedirects();
        self::assertSame(1, preg_match('#/voto/assembleias/(\d+)/passo/2$#', (string) $this->client->getResponse()->headers->get('Location'), $m), 'Continuar leva à etapa 2 (Regras e prazo)');
        $id = (int) $m[1];
        $this->client->submit($this->client->followRedirect()->selectButton('Continuar')->form(['peso' => 'fracao']));
        self::assertResponseRedirects('/voto/assembleias/' . $id . '/pautas');

        // Pautas pelos atalhos (pauta padrão 1 Sim, 2 Não, mais a abstenção)
        $pautas = $this->client->request('GET', '/voto/assembleias/' . $id . '/pautas');
        $this->client->submit($pautas->filter('.voto-atalhos button[value="Aprovação de contas"]')->form());
        $pautas = $this->client->followRedirect();
        $this->client->submit($pautas->filter('.voto-atalhos button[value="Obra ou benfeitoria"]')->form());
        $pautas = $this->client->followRedirect();
        self::assertSame(['Aprovação de contas', 'Obra ou benfeitoria'], $pautas->filter('.voto-pauta-bloco input[name="titulo"]')->each(static fn (Crawler $c): string => (string) $c->attr('value')));

        // Unidades: 3 aptas, 1 não apta, 1 inválida, 1 duplicada
        $unidades = $this->client->request('GET', '/voto/assembleias/' . $id . '/unidades');
        self::assertSame('Lista obrigatória nesta votação.', trim($unidades->filter('.voto-estado')->text()));
        $this->client->submit($unidades->selectButton('Importar lista')->form(['lista' => implode("\n", [
            'unidade;bloco;situacao;fracao;responsavel;email',
            '101;A;;0,50;Ana Souza;ana@exemplo.com',
            '102;A;quite;0,20;Bruno Lima;',
            '103;B;;0,20;;',
            '104;B;inadimplente;0,10;;',
            ';C;;0,1;;',
            '101;A;;0,5;;',
        ])]));
        $unidades = $this->client->followRedirect();
        self::assertSame('4 registros importados. Inválidas: 1. Duplicadas: 1.', trim($unidades->filter('.voto-toast')->text()));
        self::assertSame(['Linha 6: Linha sem a unidade.', 'Duplicadas: linhas 7.'], $unidades->filter('.voto-relatorio > div')->each(static fn (Crawler $c): string => trim($c->text())));
        self::assertSame('3 aptos e 1 não aptos importados.', trim($unidades->filter('.voto-estado')->text()));
        self::assertCount(0, $unidades->filter('[data-voto-copiar]'), 'os links só aparecem depois de publicar');

        // Publicar
        $painel = $this->publicarPelaConferencia($unidades, $id);
        $cartao = $painel->filter('#assembleia-' . $id);
        self::assertSame('Publicada, aguardando abertura', trim($cartao->filter('.vEvH .vChip')->text()));
        self::assertCount(2, $cartao->filter('.voto-pauta[data-situacao="publicada"] form[data-mesa="abrir"]'));
        $this->conferirCartaoEnxutoEJanelaDeAbrir($cartao, $id);
        $links = $this->client->request('GET', '/voto/assembleias/' . $id . '/unidades');
        self::assertCount(3 * 2, $links->filter('[data-voto-copiar]'), 'Copiar link e Copiar mensagem por unidade apta');
        self::assertStringContainsString('/votar/', (string) $links->filter('[data-voto-copiar]')->first()->attr('data-voto-copiar'));

        // Abrir a 1ª pauta por 5 minutos e votar: unidades 2 x 1 para o Não, fração 0,5 x 0,4 para o Sim
        [$contas, $obra] = $this->pautasDa($id);
        $painel = $this->client->request('GET', '/voto?aba=ges');
        $this->client->submit($painel->filter('#pauta-' . $contas . ' form[data-mesa="abrir"]')->form(['convocacao' => '1', 'duracao' => 'min', 'minutos' => '5']));
        $painel = $this->client->followRedirect();
        self::assertSame('Votação aberta pela mesa.', trim($painel->filter('.voto-toast')->text()));
        self::assertSame('Votação aberta', trim($painel->filter('#assembleia-' . $id . ' > .vEvH .vChip')->text()));
        $cron = $painel->filter('#pauta-' . $contas . ' .voto-cron');
        self::assertGreaterThan(290, (int) $cron->attr('data-voto-prazo'));
        self::assertStringStartsWith('Encerra em 0', trim($cron->text()));
        $this->votar($contas, ['101' => 1, '102' => 2, '103' => 2]);

        // Pauta aberta: participação sim, parcial de votos nunca (painel, resultados, acompanhar e assistir)
        $painel = $this->client->request('GET', '/voto?aba=ges');
        self::assertSame('Participação 3 de 3 aptos (100%). Conduzida pela mesa.', trim($painel->filter('#pauta-' . $contas . ' .voto-participacao')->text()));
        self::assertSame('3 de 3', $painel->filter('#pauta-' . $contas . ' .voto-participacao > strong.voto-n-de-n')->text(), 'só o "n de N" em destaque');
        self::assertCount(0, $painel->filter('.voto-decisao'));
        $resultados = $this->client->request('GET', '/voto?aba=tra');
        self::assertCount(0, $resultados->filter('.voto-resultado'));
        self::assertSame('Nenhuma votação encerrada ainda. Os resultados aparecem aqui quando a primeira terminar.', trim($resultados->filter('.voto-painel[data-aba="tra"] > .vC > .voto-vazio')->text()));
        $acompanhar = $this->client->request('GET', '/voto?aba=aco');
        self::assertSame(['Aprovação de contas', 'Obra ou benfeitoria'], $acompanhar->filter('.voto-aco-linha .voto-aco-nome > b')->each(static fn (Crawler $c): string => $c->text()), 'abertas primeiro');
        self::assertSame('AGO Residencial Jardim 2026 · 3 de 3 votaram', trim($acompanhar->filter('.voto-aco-linha .voto-aco-det')->first()->text()));
        self::assertSame('3 de 3', $acompanhar->filter('.voto-aco-linha .voto-aco-det > strong.voto-n-de-n')->first()->text());
        // Menu de três pontos da linha, que também abre no clique direito (data-voto-menu-linha): Assistir ao vivo em nova janela.
        $assistirNoMenu = $acompanhar->filter('.voto-aco-linha[data-voto-menu-linha][data-pauta="' . $contas . '"] > .vKw[data-voto-menu] > .vKm > a[role="menuitem"]')->first();
        self::assertSame('Assistir ao vivo', trim($assistirNoMenu->text()));
        self::assertStringEndsWith('/voto/assembleias/' . $id . '/pautas/' . $contas . '/assistir', (string) $assistirNoMenu->attr('href'));
        self::assertSame('_blank', $assistirNoMenu->attr('target'));
        self::assertNotNull($assistirNoMenu->attr('data-voto-assistir'), 'abre na mesma janela própria do botão Assistir');
        self::assertCount(1, $assistirNoMenu->filter('i.bi-box-arrow-up-right'));
        // Clique direito também na aba Votar e na linha da pauta na gestão: a linha leva o menu como filho direto.
        self::assertGreaterThan(0, $this->client->request('GET', '/voto?aba=ele')->filter('.voto-votar-faixa[data-voto-menu-linha] > .vKw[data-voto-menu]')->count());
        self::assertCount(1, $painel->filter('#pauta-' . $contas . ' > .voto-pauta-topo[data-voto-menu-linha] > .vKw[data-voto-menu]'));
        $assistir = $this->client->request('GET', '/voto/assembleias/' . $id . '/pautas/' . $contas . '/assistir');
        self::assertResponseIsSuccessful();
        self::assertSame(['3', '3', '100%'], $assistir->filter('.g strong')->each(static fn (Crawler $c): string => $c->text()));
        self::assertSame('Quórum atingido: 50%', $assistir->filter('p.ok')->first()->text());
        self::assertStringNotContainsString('Sim', $assistir->filter('body')->text());
        self::assertStringNotContainsString('Não', $assistir->filter('body')->text());

        // Encerrar sem motivo: "Determinação da mesa"; resultado por fração ideal
        $this->client->submit($painel->filter('#pauta-' . $contas . ' form[data-mesa="encerrar"]')->form());
        $painel = $this->client->followRedirect();
        self::assertSame('Votação encerrada.', trim($painel->filter('.voto-toast')->text()));
        self::assertSame('Publicada, aguardando abertura', trim($painel->filter('#assembleia-' . $id . ' > .vEvH .vChip')->text()));
        self::assertSame('Aprovada', trim($painel->filter('#pauta-' . $contas . ' .voto-decisao.voto-decisao-ok')->text()));
        $resultados = $this->client->request('GET', '/voto?aba=tra');
        $cartao = $resultados->filter('.voto-tela > .voto-painel[data-aba="tra"] > #assembleia-' . $id);
        self::assertSame('Aprovação de contas: Aprovada', trim($cartao->filter('.voto-resultado-faixa')->text()));
        self::assertSame(['1 un · 0,5', '2 un · 0,4'], $cartao->filter('.voto-resultado-valor')->each(static fn (Crawler $c): string => trim($c->text())));
        self::assertSame('Abstenções 0 · Nulos 0', trim($cartao->filter('.voto-resultado-abst')->text()));

        // 2ª pauta sem prazo: só uma unidade vota (0,2 de 0,9) e o quórum de 50% não é atingido
        $this->client->submit($painel->filter('#pauta-' . $obra . ' form[data-mesa="abrir"]')->form(['convocacao' => '1', 'duracao' => 'sem']));
        $painel = $this->client->followRedirect();
        self::assertSame('Aberta, sem prazo definido', trim($painel->filter('#pauta-' . $obra . ' .voto-cron')->text()));
        $this->votar($obra, ['102' => 1]);
        $this->client->submit($painel->filter('#pauta-' . $obra . ' form[data-mesa="encerrar"]')->form(['motivo' => 'Pauta esgotada pela mesa']));
        $painel = $this->client->followRedirect();
        self::assertSame('Não deliberada: quórum não atingido', trim($painel->filter('#pauta-' . $obra . ' .voto-decisao')->text()));

        self::assertSame('Encerrada', trim($painel->filter('#assembleia-' . $id . ' > .vEvH .vChip')->text()));

        // Ata
        $ata = $this->client->request('GET', '/voto/assembleias/' . $id . '/ata');
        self::assertResponseIsSuccessful();
        self::assertSame('RELATÓRIO CONSOLIDADO DA VOTAÇÃO', $ata->filter('h1')->text());
        $texto = $ata->filter('body')->text();
        self::assertStringContainsString('Aprovação de contas: 3 de 3 aptos votaram (100%).', $texto);
        self::assertStringContainsString('Resultado de Aprovação de contas: Aprovada. Quórum: atingido.', $texto);
        self::assertStringContainsString('Resultado de Obra ou benfeitoria: Não deliberada: quórum não atingido. Quórum: não atingido.', $texto);
        self::assertStringContainsString('Pela mesa, 1ª convocação', $texto);
        self::assertStringContainsString('Determinação da mesa', $texto);
        self::assertStringContainsString('Pauta esgotada pela mesa', $texto);
        self::assertStringContainsString('Quórum: 100,00% (exigido 50%)', $texto);
        self::assertStringContainsString('Não indica em quem cada pessoa votou.', $texto);
        $campos = $this->camposDaAta($ata, $contas);
        self::assertSame('Síndica Teste', $campos['Aberta por'] ?? null);
        self::assertSame('Síndica Teste', $campos['Encerrada por'] ?? null);
        self::assertSame('Determinação da mesa', $campos['Motivo registrado'] ?? null);
        $relacao = $ata->filter('#pauta-' . $contas . ' table[data-voto-relacao] tbody tr')->each(static fn (Crawler $c): array => array_map(static fn (string $t): string => preg_replace('/ \d{2}h às \d{2}h$/', ' HHh às HHh', $t) ?? $t, $c->filter('td')->each(static fn (Crawler $d): string => trim($d->text()))));
        self::assertSame([
            ['Ana Souza', '101', 'Votou HHh às HHh'],
            ['Bruno Lima', '102', 'Votou HHh às HHh'],
            ['Não informado', '103', 'Votou HHh às HHh'],
            ['Não informado', '104', 'Inapto'],
        ], $relacao);
        self::assertSame(['Presidência da assembleia', 'Secretaria da assembleia'], $ata->filter('.voto-ata-assinaturas > div')->each(static fn (Crawler $c): string => trim($c->text())));
    }

    #[TestDox('Um voto por unidade: empate é empate (sem decisão), e a abstenção conta para o quórum, não para as opções')]
    public function testEmpateEAbstencaoPorUnidade(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'AGE Bloco Sul'])->publicada()->create()->_real();
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $assembleia, 'titulo' => 'Pintura da fachada'])->encerrada()->create()->_real();
        OpcaoDaPautaFactory::new(['pauta' => $pauta, 'numero' => 1, 'rotulo' => 'Sim'])->comVotos(2, '2.000000')->create();
        OpcaoDaPautaFactory::new(['pauta' => $pauta, 'numero' => 2, 'rotulo' => 'Não'])->comVotos(2, '2.000000')->create();
        OpcaoDaPautaFactory::new(['pauta' => $pauta])->abstencao()->comVotos(1, '1.000000')->create();
        foreach (range(1, 6) as $n) {
            $unidade = UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia, 'identificacao' => '20' . $n])->_real();
            if ($n <= 5) {
                $this->em->persist(new ParticipacaoNaPauta($unidade, $pauta));
            }
        }
        $this->em->flush();

        $resultados = $this->client->request('GET', '/voto?aba=tra');

        $cartao = $resultados->filter('#assembleia-' . $assembleia->getId());
        self::assertSame('Pintura da fachada: Empate', trim($cartao->filter('.voto-resultado-faixa')->text()));
        self::assertSame(['2', '2'], $cartao->filter('.voto-resultado-valor')->each(static fn (Crawler $c): string => trim($c->text())), 'sem peso: só as unidades');
        self::assertSame('Abstenções 1 · Nulos 0', trim($cartao->filter('.voto-resultado-abst')->text()));
        self::assertSame('Empate', trim($cartao->filter('.voto-decisao')->text()));
        self::assertCount(0, $cartao->filter('.voto-decisao-ok'));
        self::assertSame(['5', '5'], $cartao->filter('.vKpi b')->each(static fn (Crawler $c): string => $c->text()));
    }

    #[TestDox('Prazo vencido: a leitura do painel encerra a pauta com o motivo "Prazo definido pela mesa"')]
    public function testPrazoVencidoEncerraNaLeitura(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::new(['tenant' => $this->escritorio])->publicada()->create()->_real();
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->aberta(1, new \DateTimeImmutable('-1 minute'))->create()->_real();
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia]);

        $painel = $this->client->request('GET', '/voto?aba=ges');

        self::assertSame('encerrada', $painel->filter('#pauta-' . $pauta->getId())->attr('data-situacao'));
        $this->em->clear();
        $depois = $this->em->find(PautaDaAssembleia::class, $pauta->getId());
        self::assertSame(EstadoDaPauta::Encerrada, $depois?->getEstado());
        self::assertSame(PautaDaAssembleia::MOTIVO_DO_PRAZO, $depois->getMotivoEncerramento());

        $campos = $this->camposDaAta($this->client->request('GET', '/voto/assembleias/' . $assembleia->getId() . '/ata'), (int) $pauta->getId());
        self::assertSame('Mesa', $campos['Aberta por'] ?? null);
        self::assertArrayNotHasKey('Encerrada por', $campos, 'encerrada pelo prazo: ninguém encerrou');
        self::assertSame('Prazo definido pela mesa', $campos['Motivo registrado'] ?? null);
    }

    #[TestDox('Definir prazo com o prazo já vencido: o encerramento pelo prazo fica gravado e a mesa vê a recusa em vermelho')]
    public function testDefinirPrazoComPrazoVencidoRecusa(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::new(['tenant' => $this->escritorio])->publicada()->create()->_real();
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->aberta(1, new \DateTimeImmutable('-1 minute'))->create()->_real();
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia]);
        $a = (int) $assembleia->getId();
        $p = (int) $pauta->getId();
        $token = $this->tokenValido('voto_assembleia_' . $a);

        $this->client->request('POST', '/voto/assembleias/' . $a . '/pautas/' . $p . '/prazo', ['_token' => $token, 'minutos' => '10', 'voltar' => 'pautas']);

        self::assertResponseRedirects('/voto/assembleias/' . $a . '/pautas#pauta-' . $p);
        // Antes de seguir o redirecionamento: a leitura da tela também encerraria pelo prazo.
        $noBanco = $this->em->getConnection()->fetchAssociative('SELECT estado, motivo_encerramento, encerrada_por_nome FROM voto.assembleia_pauta WHERE id = ?', [$p]);
        self::assertSame(['estado' => 'encerrada', 'motivo_encerramento' => PautaDaAssembleia::MOTIVO_DO_PRAZO, 'encerrada_por_nome' => null], $noBanco);
        $tela = $this->client->followRedirect();
        self::assertSame('O prazo desta votação já terminou e ela foi encerrada.', trim($tela->filter('.voto-toast.voto-toast-erro')->text()));
    }

    #[TestDox('Pauta aberta: botões prontos de 30, 60 e 120 minutos e campo "Outro, em minutos" com rótulo')]
    public function testPrazoComBotoesProntos(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::new(['tenant' => $this->escritorio])->publicada()->create()->_real();
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->aberta(1, new \DateTimeImmutable('+2 hours'))->create()->_real();
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia]);
        $a = (int) $assembleia->getId();
        $p = (int) $pauta->getId();

        $tela = $this->client->request('GET', '/voto/assembleias/' . $a . '/pautas');
        $form = $tela->filter('#pauta-' . $p . ' form[data-mesa="prazo"]');
        self::assertSame(['30', '60', '120'], $form->filter('.voto-mesa-prontos button[name="prazo_pronto"]')->each(static fn ($b) => (string) $b->attr('value')));
        self::assertSame(['30 min', '60 min', '120 min'], $form->filter('.voto-mesa-prontos button')->each(static fn ($b) => trim($b->text())));
        self::assertSame('Outro, em minutos', trim($form->filter('label.voto-mesa-rotulo')->text()));
        self::assertSame('', (string) $form->filter('input[name="minutos"]')->attr('value'), 'sem o "5" solto de antes');

        $this->client->request('POST', '/voto/assembleias/' . $a . '/pautas/' . $p . '/prazo', ['_token' => $this->tokenValido('voto_assembleia_' . $a), 'prazo_pronto' => '60', 'minutos' => '', 'voltar' => 'pautas']);
        self::assertResponseRedirects();
        $restante = (new \DateTimeImmutable((string) $this->em->getConnection()->fetchOne('SELECT prazo_ate FROM voto.assembleia_pauta WHERE id = ?', [$p])))->getTimestamp() - time();
        self::assertGreaterThan(59 * 60, $restante);
        self::assertLessThanOrEqual(60 * 60, $restante);
    }

    #[TestDox('Prazo pronto com valor fora de 30, 60 e 120 não vale: cai na regra de sempre (minutos vazios recusam)')]
    public function testPrazoProntoForaDaListaNaoVale(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::new(['tenant' => $this->escritorio])->publicada()->create()->_real();
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->aberta(1, new \DateTimeImmutable('+2 hours'))->create()->_real();
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia]);
        $a = (int) $assembleia->getId();
        $p = (int) $pauta->getId();

        $this->client->request('POST', '/voto/assembleias/' . $a . '/pautas/' . $p . '/prazo', ['_token' => $this->tokenValido('voto_assembleia_' . $a), 'prazo_pronto' => '77', 'minutos' => '', 'voltar' => 'pautas']);

        self::assertResponseRedirects('/voto/assembleias/' . $a . '/pautas#pauta-' . $p);
        $restante = (new \DateTimeImmutable((string) $this->em->getConnection()->fetchOne('SELECT prazo_ate FROM voto.assembleia_pauta WHERE id = ?', [$p])))->getTimestamp() - time();
        self::assertGreaterThan(100 * 60, $restante, 'o prazo de 2 horas ficou como estava');
        $tela = $this->client->followRedirect();
        self::assertSame('Informe os minutos, de 1 a ' . AbrirPautaUseCase::MINUTOS_MAXIMOS . '.', trim($tela->filter('.voto-toast.voto-toast-erro')->text()));
    }

    #[TestDox('Enviar links: a janela de confirmação mostra quantas pessoas e a prévia do e-mail; GET direto no envio não dispara nada')]
    public function testJanelaDeConfirmacaoDoEnvio(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'AGO Torre Norte'])->publicada()->create()->_real();
        PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->create();
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia, 'identificacao' => '301', 'email' => 'ana.voto@exemplo.com']);
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia, 'identificacao' => '302', 'email' => 'bruno.voto@exemplo.com']);
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia, 'identificacao' => '303', 'email' => null]);
        $a = (int) $assembleia->getId();

        $tela = $this->client->request('GET', '/voto/assembleias/' . $a . '/unidades');
        $botao = $tela->filter('.voto-links .voto-acoes > button[data-voto-janela="#janela-enviar-links"]');
        self::assertCount(1, $botao, 'o botão da página só abre a janela, não envia');
        self::assertSame('button', $botao->attr('type'));
        $janela = $tela->filter('#janela-enviar-links');
        self::assertSame('Enviar para 2 pessoas?', trim($janela->filter('.vModCorpo > b')->text()));
        self::assertStringContainsString('AGO Torre Norte', $janela->filter('.voto-enviar-assunto')->text());
        $previa = (string) $janela->filter('iframe.voto-enviar-previa')->attr('srcdoc');
        self::assertStringContainsString('link individual de cada pessoa', $previa);
        self::assertStringContainsString('href="#"', $previa, 'o botão da prévia não leva a lugar nenhum');
        self::assertStringContainsString('pointer-events:none', $previa);
        self::assertStringNotContainsString('/votar/', $previa, 'nenhum link real na prévia');
        self::assertStringContainsString('AGO Torre Norte', $previa);
        self::assertSame(['Cancelar', 'Enviar'], $janela->filter('.vModRodape button')->each(static fn ($b) => trim($b->text())));

        $this->client->request('GET', '/voto/assembleias/' . $a . '/unidades/enviar-links');
        self::assertResponseStatusCodeSame(405);
        self::assertEmailCount(0);
    }

    #[TestDox('Enviar links: com 30 pendentes a janela diz 30 pessoas (todas de uma vez), sem "25" nem "Restam"')]
    public function testJanelaDeConfirmacaoDizOTotal(): void
    {
        // Antes: "25 pessoas" e "Restam 5 para o próximo envio" (lote de 25 por clique). Agora um clique enfileira todas.
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::new(['tenant' => $this->escritorio])->publicada()->create()->_real();
        PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->create();
        for ($i = 1; $i <= 30; ++$i) {
            UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia, 'identificacao' => 'U' . $i, 'email' => 'u' . $i . '.voto@exemplo.com']);
        }

        $tela = $this->client->request('GET', '/voto/assembleias/' . $assembleia->getId() . '/unidades');

        $janela = $tela->filter('#janela-enviar-links');
        self::assertSame('Enviar para 30 pessoas?', trim($janela->filter('.vModCorpo > b')->text()));
        self::assertStringNotContainsString('Restam', $janela->text());
        self::assertStringNotContainsString('25', $janela->filter('.vModCorpo > b')->text());
    }

    #[TestDox('Enviar links: sem ninguém para enviar, a janela diz isso e não tem o botão Enviar')]
    public function testJanelaDeConfirmacaoSemNinguem(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::new(['tenant' => $this->escritorio])->publicada()->create()->_real();
        PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->create();
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia, 'identificacao' => '303', 'email' => null]);

        $tela = $this->client->request('GET', '/voto/assembleias/' . $assembleia->getId() . '/unidades');

        $janela = $tela->filter('#janela-enviar-links');
        self::assertStringContainsString('Não há ninguém para enviar', $janela->text());
        self::assertCount(0, $janela->filter('button[type=submit]'));
        self::assertCount(0, $janela->filter('iframe'));
    }

    #[TestDox('Acompanhar: Assistir e Unidades de pauta ainda não aberta viram o aviso "Ainda não liberado" em vez de link')]
    public function testAcompanharPautaNaoAbertaAvisa(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::new(['tenant' => $this->escritorio])->publicada()->create()->_real();
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->create()->_real();
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia]);

        $tela = $this->client->request('GET', '/voto?aba=aco');

        $linha = $tela->filter('[data-pauta="' . $pauta->getId() . '"]');
        self::assertCount(0, $linha->filter('a[data-voto-assistir]'));
        self::assertCount(0, $linha->filter('.vKm a'), 'o menu da linha também não leva a uma pauta que espera a mesa');
        self::assertSame('Assistir ao vivo', trim($linha->filter('.vKm > button[role="menuitem"][data-voto-indisponivel]')->first()->text()));
        $avisos = $linha->filter('button[data-voto-indisponivel]');
        self::assertGreaterThanOrEqual(1, $avisos->count());
        self::assertSame('Esta pauta ainda não foi aberta para votação. Abra a pauta em Gestão eleitoral.', $avisos->first()->attr('data-voto-indisponivel'));
        self::assertSame('Ainda não liberado', trim($tela->filter('[data-voto-indisponivel-janela] .vH')->text()));
    }

    #[TestDox('Unidade inapta com e-mail: não recebe o envio a todos, não entra no "faltam" e o Reenviar direto por POST é recusado')]
    public function testInaptaNaoRecebeOLink(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::new(['tenant' => $this->escritorio])->publicada()->create()->_real();
        PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->create();
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia, 'identificacao' => '301', 'email' => 'apta.voto@exemplo.com']);
        $inapta = UnidadeDaAssembleiaFactory::new()->inapta()->create(['assembleia' => $assembleia, 'identificacao' => '302', 'email' => 'inapta.voto@exemplo.com'])->_real();
        $a = (int) $assembleia->getId();

        $tela = $this->client->request('GET', '/voto/assembleias/' . $a . '/unidades');
        self::assertSame('Faltam 1.', trim($tela->filter('.voto-links .voto-acoes .voto-participacao')->text()));
        $this->client->submit($tela->filter('#janela-enviar-links button[type=submit]')->form());
        $this->processarFilaDosLinks();
        self::assertEmailCount(1);
        $email = self::getMailerMessage(0);
        self::assertNotNull($email);
        self::assertEmailHeaderSame($email, 'To', 'apta.voto@exemplo.com');
        $tela = $this->client->followRedirect();
        self::assertSame('Faltam 0.', trim($tela->filter('.voto-links .voto-acoes .voto-participacao')->text()));

        $this->client->request('POST', '/voto/assembleias/' . $a . '/unidades/' . $inapta->getId() . '/reenviar', ['_token' => $this->tokenValido('voto_assembleia_' . $a)]);
        self::assertResponseRedirects();
        self::assertEmailCount(0);
        $tela = $this->client->followRedirect();
        self::assertSame('Unidade inapta não vota e não recebe o link.', trim($tela->filter('.voto-toast.voto-toast-erro')->text()));
        self::assertNull($this->em->getConnection()->fetchOne('SELECT link_enviado_em FROM voto.assembleia_unidade WHERE id = ?', [$inapta->getId()]));
    }

    #[TestDox('Envio a todos: endereço fora da RFC conta como falha daquela unidade, a fila segue e as marcas de quem recebeu ficam gravadas')]
    public function testFilaSegueComEnderecoForaDaRfc(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::new(['tenant' => $this->escritorio])->publicada()->create()->_real();
        PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->create();
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia, 'identificacao' => '401', 'email' => 'primeira.voto@exemplo.com']);
        $invalida = UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia, 'identificacao' => '402', 'email' => 'segunda@@exemplo.com'])->_real();
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia, 'identificacao' => '403', 'email' => 'terceira.voto@exemplo.com']);
        $a = (int) $assembleia->getId();

        $tela = $this->client->request('GET', '/voto/assembleias/' . $a . '/unidades');
        $this->client->submit($tela->filter('#janela-enviar-links button[type=submit]')->form());
        self::assertEmailCount(0, 'a requisição só enfileira: nenhum e-mail sai nela');
        $this->processarFilaDosLinks();

        self::assertEmailCount(2);
        $this->client->request('GET', '/voto/assembleias/' . $a . '/unidades/andamento-do-envio');
        self::assertSame(['existe' => true, 'total' => 3, 'enviados' => 2, 'falhas' => 1, 'concluido' => true, 'faltam' => 1, 'parado' => false, 'restantes' => 0], json_decode((string) $this->client->getResponse()->getContent(), true));
        $enviadas = $this->em->getConnection()->fetchFirstColumn(
            'SELECT identificacao FROM voto.assembleia_unidade WHERE assembleia_id = ? AND link_enviado_em IS NOT NULL ORDER BY identificacao',
            [$a],
        );
        self::assertSame(['401', '403'], $enviadas);
        self::assertNull($this->em->getConnection()->fetchOne('SELECT link_enviado_em FROM voto.assembleia_unidade WHERE id = ?', [$invalida->getId()]));
    }

    #[TestDox('Enviar links por e-mail: só publicada; cada unidade com e-mail recebe o link /votar/{token} e sai do "faltam"')]
    public function testEnviaOsLinksPorEmail(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::new(['tenant' => $this->escritorio, 'titulo' => 'AGO Torre Norte'])->publicada()->create()->_real();
        PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->create();
        $ana = UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia, 'identificacao' => '301', 'responsavel' => 'Ana', 'email' => 'ana.voto@exemplo.com'])->_real();
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia, 'identificacao' => '302', 'email' => 'bruno.voto@exemplo.com']);
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia, 'identificacao' => '303', 'email' => null]);
        $token = UnidadeDaAssembleiaFactory::tokenDe($ana);

        $tela = $this->client->request('GET', '/voto/assembleias/' . $assembleia->getId() . '/unidades');
        self::assertSame('Faltam 2.', trim($tela->filter('.voto-links .voto-acoes .voto-participacao')->text()));
        $this->client->submit($tela->filter('#janela-enviar-links button[type=submit]')->form());
        $this->processarFilaDosLinks();

        self::assertEmailCount(2);
        $email = self::getMailerMessage(0);
        self::assertNotNull($email);
        self::assertEmailHeaderSame($email, 'To', 'ana.voto@exemplo.com');
        self::assertEmailHtmlBodyContains($email, '/votar/' . $token);
        self::assertEmailHtmlBodyContains($email, 'Olá, Ana.');
        self::assertEmailAttachmentCount($email, 0, 'assembleia sem eleição não leva o guia');
        self::assertEmailHtmlBodyNotContains($email, 'Como votar');
        $tela = $this->client->followRedirect();
        self::assertSame('Faltam 0.', trim($tela->filter('.voto-links .voto-acoes .voto-participacao')->text()));
    }

    #[TestDox('Guia do eleitor: com eleição, a prévia avisa e todo e-mail do envio a todos leva "Como votar.pdf"; o Reenviar leva também, na versão de várias vagas')]
    public function testGuiaDoEleitorVaiAnexo(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        [$a, $ana] = $this->assembleiaComEleicao(1);

        $tela = $this->client->request('GET', '/voto/assembleias/' . $a . '/unidades');
        self::assertStringContainsString('anexo a este e-mail', (string) $tela->filter('iframe.voto-enviar-previa')->attr('srcdoc'));
        $this->client->submit($tela->filter('#janela-enviar-links button[type=submit]')->form());
        $this->processarFilaDosLinks();
        self::assertEmailCount(2);
        $this->exigirGuia(0, GuiaDoEleitor::UM_NOME);
        $this->exigirGuia(1, GuiaDoEleitor::UM_NOME);

        $this->em->getConnection()->executeStatement('UPDATE voto.assembleia_pauta SET vagas = 3 WHERE assembleia_id = ?', [$a]);
        $this->em->clear();
        $this->client->request('POST', '/voto/assembleias/' . $a . '/unidades/' . $ana . '/reenviar', ['_token' => $this->tokenValido('voto_assembleia_' . $a)]);
        self::assertEmailCount(1);
        $this->exigirGuia(0, GuiaDoEleitor::VARIOS_NOMES);
    }

    #[TestDox('Guia do eleitor ilegível: o link sai do mesmo jeito, sem anexo e sem prometer o anexo')]
    public function testGuiaIlegivelNaoImpedeOLink(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        static::getContainer()->set(GuiaDoEleitor::class, new GuiaDoEleitor(new NullLogger(), '/pasta/que/nao/existe'));
        [$a] = $this->assembleiaComEleicao(1);

        $tela = $this->client->request('GET', '/voto/assembleias/' . $a . '/unidades');
        self::assertStringNotContainsString('anexo a este e-mail', (string) $tela->filter('iframe.voto-enviar-previa')->attr('srcdoc'));
        $this->client->submit($tela->filter('#janela-enviar-links button[type=submit]')->form());
        $this->processarFilaDosLinks();

        self::assertEmailCount(2);
        $email = self::getMailerMessage(0);
        self::assertNotNull($email);
        self::assertEmailAttachmentCount($email, 0);
        self::assertEmailHtmlBodyContains($email, '/votar/');
        self::assertEmailHtmlBodyNotContains($email, 'anexo a este e-mail');
    }

    /** Faz o papel do worker: entrega à unidade cada mensagem de envio de link que a requisição deixou na fila `comercial`. */
    private function processarFilaDosLinks(): void
    {
        $fila = static::getContainer()->get('messenger.transport.comercial');
        $barramento = static::getContainer()->get('messenger.default_bus');
        foreach ($fila->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof EnviarLinkDaUnidade) {
                $barramento->dispatch($envelope->with(new ReceivedStamp('comercial')));
            }
        }
        $fila->reset();
    }

    private function exigirGuia(int $indice, string $arquivo): void
    {
        $email = self::getMailerMessage($indice);
        self::assertInstanceOf(Email::class, $email);
        self::assertCount(1, $email->getAttachments());
        $anexo = $email->getAttachments()[0];
        self::assertSame('Como votar.pdf', $anexo->getFilename());
        self::assertSame('application/pdf', $anexo->getContentType());
        self::assertSame(file_get_contents(__DIR__ . '/../../../resources/voto/' . $arquivo), $anexo->getBody());
        self::assertEmailHtmlBodyContains($email, 'anexo a este e-mail');
    }

    /** @return array{int, int} id da assembleia publicada (duas unidades com e-mail) e o da primeira unidade */
    private function assembleiaComEleicao(int $vagas): array
    {
        $assembleia = AssembleiaFactory::new(['tenant' => $this->escritorio])->publicada()->create()->_real();
        PautaDaAssembleiaFactory::new(['assembleia' => $assembleia, 'tipo' => TipoDaPauta::EleicaoDeCargo, 'vagas' => $vagas])->comOpcoesPadrao()->create();
        $ana = UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia, 'identificacao' => '301', 'email' => 'ana.voto@exemplo.com'])->_real();
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia, 'identificacao' => '302', 'email' => 'bruno.voto@exemplo.com']);

        return [(int) $assembleia->getId(), (int) $ana->getId()];
    }

    #[TestDox('Publicar sem unidade apta é recusado com a mensagem e a assembleia segue em rascunho')]
    public function testPublicarSemUnidadeRecusa(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::createOne(['tenant' => $this->escritorio])->_real();
        PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->create();

        $painel = $this->client->request('GET', '/voto?aba=ges');
        // Rascunho: Publicar fica visível; Editar configuração, Pautas e Unidades e links moram só no menu (A2)
        $linha = $painel->filter('#assembleia-' . $assembleia->getId() . ' .voto-acoes');
        self::assertCount(1, $linha->filter('button.vB.vP'));
        self::assertSame(['Editar configuração', 'Pautas', 'Unidades e links'], $painel->filter('#assembleia-' . $assembleia->getId() . ' > .vEvH .vKw > .vKm > a')->each(static fn (Crawler $c): string => trim($c->text())));
        self::assertCount(0, $linha->filter('a.vB'), 'nenhum link de navegação fora do menu');
        $revisao = $this->client->submit($painel->filter('#assembleia-' . $assembleia->getId())->selectButton('Publicar')->form());
        self::assertResponseIsSuccessful();
        self::assertSame('Inclua ao menos uma unidade apta a votar.', trim($revisao->filter('[data-voto-pendencia]')->text()));
        self::assertCount(1, $revisao->filter('form[data-voto-confirmar-publicacao] button[disabled]'));
        $this->em->clear();
        self::assertSame(EstadoDaAssembleia::Rascunho, $this->em->find(Assembleia::class, $assembleia->getId())?->getEstado());
    }

    #[TestDox('Tela das pautas: Nº só com algarismo, cada caixa marcada para o salvar sem recarregar e o texto de falha')]
    public function testTelaDasPautasPreparaOSalvarSemRecarregar(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::createOne(['tenant' => $this->escritorio])->_real();
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->create()->_real();

        $tela = $this->client->request('GET', '/voto/assembleias/' . $assembleia->getId() . '/pautas');

        self::assertResponseIsSuccessful();
        $caixa = $tela->filter('.voto-tela .voto-assistente[data-voto-pautas]');
        self::assertCount(1, $caixa);
        self::assertSame('Não foi possível salvar. Confira a conexão e tente de novo.', $caixa->attr('data-voto-falha'));
        self::assertSame('Corrija a pauta ou repita o clique para seguir sem salvá-la.', $caixa->attr('data-voto-repetir'));
        self::assertSame('Pauta incluída.', $caixa->attr('data-voto-incluida'));
        $erro = $caixa->filter('.voto-assistente-corpo > .voto-erro[data-voto-erro][role="alert"]');
        self::assertCount(1, $erro, 'o erro da etapa (edErro do desenho) mora no corpo do assistente');
        self::assertNotNull($erro->attr('hidden'), 'começa escondido');
        self::assertCount(1, $caixa->filter('.voto-assistente-corpo > .voto-erro[data-voto-erro] + .voto-rodape'), 'logo acima do rodapé, como no desenho');
        self::assertCount(1, $caixa->filter('.voto-assistente-corpo > .voto-pauta-bloco > form#pauta-' . $pauta->getId() . '[data-voto-pauta-form="existente"]'), 'a pauta que já existe grava por fetch');
        self::assertCount(1, $caixa->filter('.voto-assistente-corpo > form#pauta-nova[data-voto-pauta-form="nova"]'), 'a pauta nova é gravada antes de sair');
        $numeros = $caixa->filter('form[data-voto-pauta-form] .voto-opcao > .vCandF > input[name="opcao_numero[]"]');
        self::assertCount(4, $numeros, '1 Sim e 2 Não na pauta e na pauta nova');
        self::assertSame(4, $caixa->filter('input[name="opcao_numero[]"][data-voto-numero][inputmode="numeric"][maxlength="1"]')->count(), 'todo Nº só aceita um algarismo');
    }

    #[TestDox('Controles da pauta ficam na mesma linha flex e retornam os valores gravados')]
    public function testControlesDaPautaNaRecarga(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::createOne(['tenant' => $this->escritorio])->_real();
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->create()->_real();
        $url = '/voto/assembleias/' . $assembleia->getId() . '/pautas';
        $tela = $this->client->request('GET', $url);
        $form = $tela->filter('#pauta-' . $pauta->getId())->form();
        self::assertSame('1', $form['vagas']->getValue());
        self::assertSame('50', $form['quorum_primeira']->getValue());
        self::assertSame('0', $form['quorum_segunda']->getValue());
        $this->client->submit($form, ['digitos' => '3', 'vagas' => '2', 'criterio' => 'dois', 'base' => 'aptos', 'quorum_primeira' => '60', 'quorum_segunda' => '', 'opcao_numero' => ['001', '002']]);
        self::assertResponseRedirects($url . '#pauta-' . $pauta->getId());
        $tela = $this->client->followRedirect();
        self::assertSame('Pauta salva.', $tela->filter('.voto-toast')->text());
        $linha = $tela->filter('#pauta-' . $pauta->getId() . ' > .voto-pauta-campos');
        foreach (['tipo', 'titulo', 'regra_pronta', 'vagas'] as $nome) {
            self::assertCount(1, $linha->filter('.voto-pauta-campos > label > [name="' . $nome . '"]'));
        }
        // Dígitos, critério, base e quóruns moram na regra detalhada recolhida (desenho L263).
        $detalhe = $tela->filter('#pauta-' . $pauta->getId() . ' > details.vDet > .voto-pauta-detalhe');
        foreach (['digitos', 'criterio', 'base', 'quorum_primeira', 'quorum_segunda'] as $nome) {
            self::assertCount(1, $detalhe->filter('label > [name="' . $nome . '"]'), $nome);
        }
        self::assertCount(0, $tela->filter('#pauta-' . $pauta->getId() . ' > details.vDet[open]'), 'a regra detalhada vem recolhida');
        self::assertSame('Regra detalhada: dois terços sobre total de aptos, quórum 60%, 3 dígito(s)', trim($tela->filter('#pauta-' . $pauta->getId() . ' > details.vDet > summary')->text()));
        self::assertCount(1, $linha->filter('.voto-pauta-campos > .vKw > .vKm > button[data-voto-numerar][title="Numerar as opções em sequência"] > .bi-123'));
        $form = $tela->filter('#pauta-' . $pauta->getId())->form();
        foreach (['digitos' => '3', 'vagas' => '2', 'criterio' => 'dois', 'base' => 'aptos', 'quorum_primeira' => '60', 'quorum_segunda' => ''] as $nome => $valor) {
            self::assertSame($valor, $form[$nome]->getValue(), $nome);
        }
        self::assertSame('001', $tela->filter('#pauta-' . $pauta->getId() . ' [data-voto-numero]')->first()->attr('value'));
        self::assertSame('3', $tela->filter('#pauta-' . $pauta->getId() . ' [data-voto-numero]')->first()->attr('maxlength'));
    }

    #[TestDox('Campos vazios usam uma vaga, primeiro quórum zero e segunda convocação herdada')]
    public function testCriarPautaComLimitesVazios(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::createOne(['tenant' => $this->escritorio])->_real();
        $url = '/voto/assembleias/' . $assembleia->getId() . '/pautas';
        $tela = $this->client->request('GET', $url);
        $this->client->submit($tela->filter('#pauta-nova')->form(), [
            'titulo' => 'Conselho', 'vagas' => '', 'quorum_primeira' => '', 'quorum_segunda' => '',
        ]);
        self::assertResponseRedirects($url);
        $id = $this->pautasDa((int) $assembleia->getId())[0];
        self::assertSame(
            ['vagas' => 1, 'quorum_primeira' => '0.00', 'quorum_segunda' => null],
            $this->em->getConnection()->fetchAssociative('SELECT vagas, quorum_primeira, quorum_segunda FROM voto.assembleia_pauta WHERE id = ?', [$id]),
        );
        $tela = $this->client->followRedirect();
        self::assertSame('', $tela->filter('#pauta-' . $id)->form()['quorum_segunda']->getValue());
    }

    #[TestDox('Atalho de cargo cria pauta eleitoral; salvar com os números sugeridos e sem nomes grava o rascunho, e a conferência barra a publicação')]
    public function testPautaEleitoralSalvaRascunhoSemNomesEBarraAPublicacao(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::createOne(['tenant' => $this->escritorio])->_real();
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia]);
        $url = '/voto/assembleias/' . $assembleia->getId() . '/pautas';
        $this->client->submit($this->client->request('GET', $url)->filter('.voto-atalhos button[value="Síndico(a)"]')->form());
        $tela = $this->client->followRedirect();
        $id = (int) $this->em->getConnection()->fetchOne('SELECT id FROM voto.assembleia_pauta WHERE assembleia_id = ?', [$assembleia->getId()]);
        self::assertSame('eleicao_cargo', $this->em->getConnection()->fetchOne('SELECT tipo FROM voto.assembleia_pauta WHERE id = ?', [$id]));
        $form = $tela->filter('#pauta-' . $id)->form();
        self::assertSame('eleicao_cargo', $form['tipo']->getValue());

        $valores = $form->getPhpValues();
        self::assertSame(['01', '02'], $valores['opcao_numero'], 'a tela sugere os números 01 e 02 (eleição de pessoas tem 2 dígitos)');
        self::assertSame('2', $form['digitos']->getValue());
        self::assertSame(['', ''], $valores['opcao_rotulo'], 'sem nomes fictícios');
        $this->client->xmlHttpRequest('POST', $form->getUri(), $valores);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['ok' => true, 'mensagem' => 'Pauta salva.'], json_decode((string) $this->client->getResponse()->getContent(), true));
        self::assertSame([[0, 'Abstenção']], $this->opcoesNoBanco($id));
        $conferencia = $this->client->request('GET', '/voto/assembleias/' . $assembleia->getId() . '/publicar');
        self::assertSame('Inclua ao menos duas candidaturas em Síndico(a).', trim($conferencia->filter('[data-voto-pendencia]')->text()));
        self::assertNotNull($conferencia->filter('form[data-voto-confirmar-publicacao] button[type="submit"]')->attr('disabled'), 'o botão de publicar fica desligado');
    }

    #[TestDox('Salvar a pauta por fetch responde JSON, grava e não deixa toast para a próxima tela')]
    public function testSalvarPautaPorFetchRespondeJson(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::createOne(['tenant' => $this->escritorio])->_real();
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->create()->_real();
        $url = '/voto/assembleias/' . $assembleia->getId() . '/pautas';
        $token = (string) $this->client->request('GET', $url)->filter('#pauta-' . $pauta->getId() . ' input[name="_token"]')->attr('value');

        $this->client->xmlHttpRequest('POST', $url . '/' . $pauta->getId() . '/editar', [
            '_token' => $token, 'titulo' => 'Pintura da fachada', 'descricao' => '',
            'opcao_numero' => ['2', '1', '3'], 'opcao_rotulo' => ['Não', 'Sim', 'Adiar'],
        ]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['ok' => true, 'mensagem' => 'Pauta salva.'], json_decode((string) $this->client->getResponse()->getContent(), true));
        self::assertSame('Pintura da fachada', $this->em->getConnection()->fetchOne('SELECT titulo FROM voto.assembleia_pauta WHERE id = ?', [$pauta->getId()]));
        self::assertSame([[0, 'Abstenção'], [1, 'Sim'], [2, 'Não'], [3, 'Adiar']], $this->opcoesNoBanco((int) $pauta->getId()));
        $tela = $this->client->request('GET', $url);
        self::assertCount(0, $tela->filter('.voto-toast'), 'o aviso foi no JSON, não na sessão');
    }

    #[TestDox('Salvar a pauta com as regras grava critério, base, dígitos, vagas e quórum; sem mandar o critério, as regras ficam')]
    public function testSalvarPautaComRegras(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::createOne(['tenant' => $this->escritorio])->_real();
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->create()->_real();
        $url = '/voto/assembleias/' . $assembleia->getId() . '/pautas';
        $token = (string) $this->client->request('GET', $url)->filter('#pauta-' . $pauta->getId() . ' input[name="_token"]')->attr('value');
        $consulta = 'SELECT criterio, base, digitos, vagas, quorum_primeira, quorum_segunda FROM voto.assembleia_pauta WHERE id = ?';

        $this->client->xmlHttpRequest('POST', $url . '/' . $pauta->getId() . '/editar', [
            '_token' => $token, 'titulo' => 'Conselho fiscal', 'descricao' => '',
            'opcao_numero' => ['01', '02', '03'], 'opcao_rotulo' => ['Ana', 'Bia', 'Caio'],
            'criterio' => 'mais', 'base' => 'presentes', 'digitos' => '2', 'vagas' => '2', 'quorum_primeira' => '40', 'quorum_segunda' => '',
        ]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            ['criterio' => 'mais', 'base' => 'presentes', 'digitos' => 2, 'vagas' => 2, 'quorum_primeira' => '40.00', 'quorum_segunda' => null],
            $this->em->getConnection()->fetchAssociative($consulta, [$pauta->getId()]),
        );
        self::assertSame([[0, 'Abstenção'], [1, 'Ana'], [2, 'Bia'], [3, 'Caio']], $this->opcoesNoBanco((int) $pauta->getId()));

        $this->client->xmlHttpRequest('POST', $url . '/' . $pauta->getId() . '/editar', [
            '_token' => $token, 'titulo' => 'Conselho fiscal', 'descricao' => '',
            'opcao_numero' => ['01', '02', '03'], 'opcao_rotulo' => ['Ana', 'Bia', 'Caio'],
        ]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne('SELECT digitos FROM voto.assembleia_pauta WHERE id = ?', [$pauta->getId()]), 'sem o critério no envio, as regras ficam');
    }

    #[TestDox('Regra fora do limite por fetch: 422 com a mensagem e as regras não mudam')]
    public function testRegraForaDoLimiteERecusada(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::createOne(['tenant' => $this->escritorio])->_real();
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->create()->_real();
        $url = '/voto/assembleias/' . $assembleia->getId() . '/pautas';
        $token = (string) $this->client->request('GET', $url)->filter('#pauta-' . $pauta->getId() . ' input[name="_token"]')->attr('value');

        $this->client->xmlHttpRequest('POST', $url . '/' . $pauta->getId() . '/editar', [
            '_token' => $token, 'titulo' => 'Obra', 'descricao' => '',
            'opcao_numero' => ['1', '2'], 'opcao_rotulo' => ['Sim', 'Não'],
            'criterio' => 'unanime', 'base' => 'aptos', 'digitos' => '1', 'vagas' => '10', 'quorum_primeira' => '50', 'quorum_segunda' => '0',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['ok' => false, 'mensagem' => 'As vagas vão de 1 a 9.'], json_decode((string) $this->client->getResponse()->getContent(), true));
        self::assertSame('mais', $this->em->getConnection()->fetchOne('SELECT criterio FROM voto.assembleia_pauta WHERE id = ?', [$pauta->getId()]));

        $this->client->xmlHttpRequest('POST', $url . '/' . $pauta->getId() . '/editar', [
            '_token' => $token, 'titulo' => 'Obra', 'descricao' => '',
            'opcao_numero' => ['1', '2'], 'opcao_rotulo' => ['Sim', 'Não'],
            'criterio' => 'mais', 'base' => 'validos', 'digitos' => '1', 'vagas' => '1', 'quorum_primeira' => '50', 'quorum_segunda' => 'abc',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['ok' => false, 'mensagem' => 'O quórum vai de 0 a 100%.'], json_decode((string) $this->client->getResponse()->getContent(), true), 'lixo no quórum não vira 0%');
    }

    #[TestDox('Nº com letra é recusado: por fetch, 422 com a mensagem; no envio comum, toast de erro; nada muda')]
    public function testNumeroComLetraERecusado(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::createOne(['tenant' => $this->escritorio])->_real();
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->create()->_real();
        $url = '/voto/assembleias/' . $assembleia->getId() . '/pautas';
        $token = (string) $this->client->request('GET', $url)->filter('#pauta-' . $pauta->getId() . ' input[name="_token"]')->attr('value');
        $dados = ['_token' => $token, 'titulo' => 'Pintura da fachada', 'opcao_numero' => ['a', '2'], 'opcao_rotulo' => ['Sim', 'Não']];

        $this->client->xmlHttpRequest('POST', $url . '/' . $pauta->getId() . '/editar', $dados);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['ok' => false, 'mensagem' => 'Número a deve ter 1 dígito(s).'], json_decode((string) $this->client->getResponse()->getContent(), true));

        $this->client->request('POST', $url . '/' . $pauta->getId() . '/editar', $dados);
        self::assertResponseRedirects($url . '#pauta-' . $pauta->getId());
        $tela = $this->client->followRedirect();
        self::assertSame('Número a deve ter 1 dígito(s).', trim($tela->filter('.voto-toast.voto-toast-erro')->text()));

        $this->client->xmlHttpRequest('POST', $url, ['_token' => $token, 'titulo' => 'Obra', 'opcao_numero' => ['x'], 'opcao_rotulo' => ['Sim']]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Aprovação das contas', $this->em->getConnection()->fetchOne('SELECT titulo FROM voto.assembleia_pauta WHERE id = ?', [$pauta->getId()]));
        self::assertSame([[0, 'Abstenção'], [1, 'Sim'], [2, 'Não']], $this->opcoesNoBanco((int) $pauta->getId()));
        self::assertSame([(int) $pauta->getId()], $this->pautasDa((int) $assembleia->getId()), 'a pauta com letra não foi criada');
    }

    #[TestDox('Incluir a pauta por fetch (gravada antes de sair da tela) responde JSON e cria a pauta')]
    public function testIncluirPautaPorFetchRespondeJson(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::createOne(['tenant' => $this->escritorio])->_real();
        $url = '/voto/assembleias/' . $assembleia->getId() . '/pautas';
        $token = (string) $this->client->request('GET', $url)->filter('#pauta-nova input[name="_token"]')->attr('value');

        $this->client->xmlHttpRequest('POST', $url, ['_token' => $token, 'titulo' => 'Obra na garagem', 'opcao_numero' => ['1', '2'], 'opcao_rotulo' => ['Sim', 'Não']]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['ok' => true, 'mensagem' => 'Pauta incluída.'], json_decode((string) $this->client->getResponse()->getContent(), true));
        $pautas = $this->pautasDa((int) $assembleia->getId());
        self::assertCount(1, $pautas);
        self::assertSame([[0, 'Abstenção'], [1, 'Sim'], [2, 'Não']], $this->opcoesNoBanco($pautas[0]));
    }

    #[TestDox('Remover a pauta por fetch responde JSON e remove só ela')]
    public function testRemoverPautaPorFetchRespondeJson(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::createOne(['tenant' => $this->escritorio])->_real();
        $fica = PautaDaAssembleiaFactory::new(['assembleia' => $assembleia, 'ordem' => 1])->comOpcoesPadrao()->create()->_real();
        $sai = PautaDaAssembleiaFactory::new(['assembleia' => $assembleia, 'ordem' => 2, 'titulo' => 'Obra'])->comOpcoesPadrao()->create()->_real();
        $url = '/voto/assembleias/' . $assembleia->getId() . '/pautas';
        $token = (string) $this->client->request('GET', $url)->filter('#pauta-nova input[name="_token"]')->attr('value');

        $this->client->xmlHttpRequest('POST', $url . '/' . $sai->getId() . '/remover', ['_token' => $token]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['ok' => true, 'mensagem' => 'Pauta removida.'], json_decode((string) $this->client->getResponse()->getContent(), true));
        self::assertSame([(int) $fica->getId()], $this->pautasDa((int) $assembleia->getId()));
    }

    #[TestDox('Pauta que não existe mais (ou de outro escritório) no salvar por fetch: 404 em JSON, sem mexer na alheia')]
    public function testSalvarPorFetchPautaInexistenteDa404EmJson(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::createOne(['tenant' => $this->escritorio])->_real();
        $alheia = PautaDaAssembleiaFactory::new()->comOpcoesPadrao()->create()->_real();
        $url = '/voto/assembleias/' . $assembleia->getId() . '/pautas';
        $token = (string) $this->client->request('GET', $url)->filter('#pauta-nova input[name="_token"]')->attr('value');
        $dados = ['_token' => $token, 'titulo' => 'Invasora', 'opcao_numero' => ['1'], 'opcao_rotulo' => ['Sim']];
        $esperado = ['ok' => false, 'mensagem' => 'Esta pauta não existe mais. Recarregue a página.'];

        foreach ([999999999, (int) $alheia->getId()] as $pautaId) {
            $this->client->xmlHttpRequest('POST', $url . '/' . $pautaId . '/editar', $dados);
            self::assertResponseStatusCodeSame(404);
            self::assertSame($esperado, json_decode((string) $this->client->getResponse()->getContent(), true));
        }
        self::assertSame('Aprovação das contas', $this->em->getConnection()->fetchOne('SELECT titulo FROM voto.assembleia_pauta WHERE id = ?', [$alheia->getId()]));
    }

    #[TestDox('Sessão expirada no salvar por fetch: 403 com o aviso (a tela tenta de novo, não descarta), e a pauta não muda')]
    public function testSalvarPorFetchComTokenVencido(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::createOne(['tenant' => $this->escritorio])->_real();
        $pauta = PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->create()->_real();

        $this->client->xmlHttpRequest('POST', '/voto/assembleias/' . $assembleia->getId() . '/pautas/' . $pauta->getId() . '/editar', [
            '_token' => 'vencido', 'titulo' => 'Outra', 'opcao_numero' => ['1'], 'opcao_rotulo' => ['Sim'],
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(['ok' => false, 'mensagem' => 'A sessão expirou. Recarregue a página e tente de novo.'], json_decode((string) $this->client->getResponse()->getContent(), true));
        self::assertSame('Aprovação das contas', $this->em->getConnection()->fetchOne('SELECT titulo FROM voto.assembleia_pauta WHERE id = ?', [$pauta->getId()]));
    }

    #[TestDox('Duas vagas: resultados e ata mostram todos os eleitos e distinguem escolhas de participantes')]
    public function testResultadosEAtaComTodosOsEleitos(): void
    {
        [$assembleia, $pauta] = $this->cenarioDeVariasVagas();
        $cartao = $this->client->request('GET', '/voto?aba=tra')->filter('#assembleia-' . $assembleia->getId());
        self::assertResponseIsSuccessful();
        self::assertSame('Conselho: Eleitos: 1 Ana & <Cia>, 2 Bia', $cartao->filter('.voto-resultado-corpo > .voto-resultado-faixa')->text());
        self::assertSame('Eleitos: 1 Ana & <Cia>, 2 Bia', $cartao->filter('.voto-resultado-grupo > .voto-decisao-ok')->text());
        self::assertSame(['3', '3'], $cartao->filter('.vKpis > .vKpi > b')->each(static fn (Crawler $c): string => $c->text()));
        $painel = $this->client->request('GET', '/voto?aba=ges');
        self::assertSame('Eleitos: 1 Ana & <Cia>, 2 Bia', $painel->filter('#pauta-' . $pauta->getId() . ' .voto-decisao-ok')->text());
        $ata = $this->client->request('GET', '/voto/assembleias/' . $assembleia->getId() . '/ata');
        self::assertStringContainsString('Resultado de Conselho: Eleitos: 1 Ana & <Cia>, 2 Bia.', $ata->filter('body')->text());
        $secao = $ata->filter('#pauta-' . $pauta->getId());
        self::assertStringContainsString('Mais votos sobre votos válidos, quórum 50%', $secao->text());
        self::assertStringContainsString('Eleitos: 1 Ana & <Cia>, 2 Bia', $secao->text());
        $total = $secao->filter('table tbody > tr')->reduce(static fn (Crawler $c): bool => 'Total' === $c->filter('td')->first()->text());
        self::assertSame(['Total', '5', '1,7'], $total->filter('td')->each(static fn (Crawler $c): string => $c->text()));
        self::assertSame('3', $this->camposDaAta($ata, (int) $pauta->getId())['Comparecimento']);
    }

    #[TestDox('Empate na última vaga: resultados e ata não proclamam eleitos')]
    public function testResultadosEAtaComEmpateNaUltimaVaga(): void
    {
        [$assembleia, $pauta] = $this->cenarioDeVariasVagas(true);
        $cartao = $this->client->request('GET', '/voto?aba=tra')->filter('#assembleia-' . $assembleia->getId());
        self::assertSame('Conselho: Empate na última vaga', $cartao->filter('.voto-resultado-faixa')->text());
        self::assertSame('Empate na última vaga', $cartao->filter('.voto-decisao')->text());
        self::assertCount(0, $cartao->filter('.voto-decisao-ok'));
        $ata = $this->client->request('GET', '/voto/assembleias/' . $assembleia->getId() . '/ata');
        self::assertStringContainsString('Resultado de Conselho: Empate na última vaga.', $ata->filter('body')->text());
        self::assertStringNotContainsString('Eleitos:', $ata->filter('body')->text());
        self::assertStringContainsString('Empate na última vaga', $ata->filter('#pauta-' . $pauta->getId())->text());
    }

    #[TestDox('Ata de pauta aberta informa o critério e a base configurados sem antecipar o resultado')]
    public function testAtaAbertaMostraOCriterioDaPauta(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::new()->publicada()->create(['tenant' => $this->escritorio]);
        PautaDaAssembleiaFactory::new()->comOpcoesPadrao()->aberta()->create([
            'assembleia' => $assembleia, 'criterio' => RegraDeDecisao::DoisTercos, 'base' => BaseDaDecisao::Aptos,
        ]);
        $ata = $this->client->request('GET', '/voto/assembleias/' . $assembleia->getId() . '/ata');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Dois terços sobre total de aptos, quórum 50%', $ata->filter('body')->text());
        self::assertStringContainsString('Votação ainda não apurada', $ata->filter('body')->text());
    }

    #[TestDox('Resultados e ata mostram nulos com seu peso sem multiplicar cédulas ou comparecimento')]
    public function testResultadosEAtaMostramNulos(): void
    {
        [$assembleia, $pauta] = $this->cenarioDeVariasVagas();
        (new \ReflectionProperty($pauta, 'nulosUnidades'))->setValue($pauta, 2);
        (new \ReflectionProperty($pauta, 'nulosPeso'))->setValue($pauta, '0.700000');
        $this->em->flush();
        $tela = $this->client->request('GET', '/voto?aba=tra');
        self::assertSame('Abstenções 1 · Nulos 2', $tela->filter('#assembleia-' . $assembleia->getId() . ' .voto-resultado-abst')->text());
        $ata = $this->client->request('GET', '/voto/assembleias/' . $assembleia->getId() . '/ata');
        $secao = $ata->filter('#pauta-' . $pauta->getId());
        $linha = $secao->filter('table tbody > tr')->reduce(static fn (Crawler $c): bool => 'Nulos' === $c->filter('td')->first()->text());
        self::assertSame(['Nulos', '2', '0,7'], $linha->filter('td')->each(static fn (Crawler $c): string => $c->text()));
        $total = $secao->filter('table tbody > tr')->reduce(static fn (Crawler $c): bool => 'Total' === $c->filter('td')->first()->text());
        self::assertSame(['Total', '7', '2,4'], $total->filter('td')->each(static fn (Crawler $c): string => $c->text()));
        self::assertSame('3', $this->camposDaAta($ata, (int) $pauta->getId())['Comparecimento']);
    }

    #[TestDox('Modelos prontos (os do cenário da assembleia, condomínio no padrão): o botão cria as pautas do modelo em rascunho, com regras do desenho, e avisa o que aplicou')]
    public function testModeloProntoCriaAsPautas(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::createOne(['tenant' => $this->escritorio])->_real();
        $url = '/voto/assembleias/' . $assembleia->getId() . '/pautas';
        $tela = $this->client->request('GET', $url);
        self::assertSame('Modelos prontos:', trim($tela->filter('.voto-atalhos')->first()->filter('span')->first()->text()));
        self::assertSame(
            ['AGO completa', 'Eleição de síndico e conselho', 'AGE: alteração da convenção', 'AGE: obra ou benfeitoria'],
            $tela->filter('.voto-atalhos button.vP[name="modelo"]')->each(static fn (Crawler $c): string => trim($c->text())),
        );
        self::assertCount(4, $tela->filter('.voto-atalhos button.vP[name="modelo"] > .bi-magic'));
        self::assertCount(7, $tela->filter('.voto-atalhos button[name="atalho"]'), 'os atalhos de cargos frequentes continuam');

        $this->client->submit($tela->filter('.voto-atalhos button[value="condominio_ago"]')->form());

        self::assertResponseRedirects($url);
        $tela = $this->client->followRedirect();
        self::assertSame('Modelo aplicado: Aprovação de contas, Previsão orçamentária, Síndico(a), Conselho fiscal. Ajuste o que precisar.', trim($tela->filter('.voto-toast')->text()));
        $linhas = $this->em->getConnection()->fetchAllAssociative('SELECT titulo, tipo, digitos, ordem FROM voto.assembleia_pauta WHERE assembleia_id = ? ORDER BY ordem', [$assembleia->getId()]);
        self::assertSame(
            [['Aprovação de contas', 'deliberacao', 1], ['Previsão orçamentária', 'deliberacao', 1], ['Síndico(a)', 'eleicao_cargo', 2], ['Conselho fiscal', 'eleicao_cargo', 2]],
            array_map(static fn (array $l): array => [$l['titulo'], $l['tipo'], (int) $l['digitos']], $linhas),
        );
        self::assertSame(
            ['Texto da opção (ex.: Sim)', 'Nome da candidatura ou chapa'],
            [$tela->filter('.voto-pauta-bloco')->eq(0)->filter('[data-voto-nome-candidatura]')->first()->attr('placeholder'), $tela->filter('.voto-pauta-bloco')->eq(2)->filter('[data-voto-nome-candidatura]')->first()->attr('placeholder')],
        );
    }

    #[TestDox('Modelo de convenção grava dois terços sobre o total de aptos e a pauta mostra a regra detalhada recolhida')]
    public function testModeloDeConvencaoGravaDoisTercos(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::createOne(['tenant' => $this->escritorio])->_real();
        $url = '/voto/assembleias/' . $assembleia->getId() . '/pautas';

        $this->client->submit($this->client->request('GET', $url)->filter('.voto-atalhos button[value="condominio_age_convencao"]')->form());
        $tela = $this->client->followRedirect();

        self::assertSame('Modelo aplicado: Alteração da convenção. Ajuste o que precisar.', trim($tela->filter('.voto-toast')->text()));
        $id = (int) $this->em->getConnection()->fetchOne('SELECT id FROM voto.assembleia_pauta WHERE assembleia_id = ?', [$assembleia->getId()]);
        self::assertSame(['dois', 'aptos', '0.00', null], array_values($this->em->getConnection()->fetchAssociative('SELECT criterio, base, quorum_primeira, quorum_segunda FROM voto.assembleia_pauta WHERE id = ?', [$id])));
        $detalhe = $tela->filter('#pauta-' . $id . ' > details.vDet:not(.voto-pauta-participacao)');
        self::assertCount(1, $detalhe);
        self::assertNull($detalhe->attr('open'));
        self::assertSame('Regra detalhada: dois terços sobre total de aptos, 1 dígito(s)', trim($detalhe->filter('summary')->text()));
        self::assertSame('dois', $tela->filter('#pauta-' . $id)->form()['regra_pronta']->getValue(), 'a regra pronta continua visível fora do recolhido');
    }

    #[TestDox('Atalho Alteração da convenção usa dois terços; atalhos de cargo usam 2 dígitos')]
    public function testAtalhosComAsRegrasDoDesenho(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::createOne(['tenant' => $this->escritorio])->_real();
        $url = '/voto/assembleias/' . $assembleia->getId() . '/pautas';
        foreach (['Alteração da convenção', 'Subsíndico(a)'] as $atalho) {
            $this->client->submit($this->client->request('GET', $url)->filter('.voto-atalhos button[value="' . $atalho . '"]')->form());
        }

        $linhas = $this->em->getConnection()->fetchAllAssociative('SELECT titulo, criterio, base, digitos FROM voto.assembleia_pauta WHERE assembleia_id = ? ORDER BY ordem', [$assembleia->getId()]);
        self::assertSame([['Alteração da convenção', 'dois', 'aptos', 1], ['Subsíndico(a)', 'mais', 'validos', 2]], array_map(static fn (array $l): array => [$l['titulo'], $l['criterio'], $l['base'], (int) $l['digitos']], $linhas));
    }

    #[TestDox('Modelo desconhecido é recusado com aviso e não cria pauta')]
    public function testModeloDesconhecidoRecusado(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::createOne(['tenant' => $this->escritorio])->_real();
        $url = '/voto/assembleias/' . $assembleia->getId() . '/pautas';
        $token = (string) $this->client->request('GET', $url)->filter('input[name="_token"]')->attr('value');

        $this->client->xmlHttpRequest('POST', $url . '/modelo', ['_token' => $token, 'modelo' => 'inventado']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['ok' => false, 'mensagem' => 'Modelo de pautas desconhecido.'], json_decode((string) $this->client->getResponse()->getContent(), true));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM voto.assembleia_pauta WHERE assembleia_id = ?', [$assembleia->getId()]));
    }

    #[TestDox('Tipo da pauta usa os rótulos do desenho e o botão e o campo de nome acompanham o tipo')]
    public function testTipoDaPautaComRotulosDoDesenho(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::createOne(['tenant' => $this->escritorio])->_real();
        $comum = PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->create()->_real();
        $url = '/voto/assembleias/' . $assembleia->getId() . '/pautas';
        $this->client->submit($this->client->request('GET', $url)->filter('.voto-atalhos button[value="Síndico(a)"]')->form());
        $tela = $this->client->followRedirect();
        $eleicao = (int) $this->em->getConnection()->fetchOne("SELECT id FROM voto.assembleia_pauta WHERE assembleia_id = ? AND tipo = 'eleicao_cargo'", [$assembleia->getId()]);

        $opcoes = $tela->filter('#pauta-' . $comum->getId() . ' select[name="tipo"] option');
        self::assertSame(['Eleição de pessoas (com foto)', 'Pauta ou pergunta (Sim / Não)'], $opcoes->each(static fn (Crawler $c): string => $c->text()));
        self::assertStringStartsWith('Tipo', trim($tela->filter('#pauta-' . $comum->getId() . ' .voto-pauta-tipo')->first()->text()));
        self::assertSame('Adicionar opção', trim($tela->filter('#pauta-' . $comum->getId() . ' [data-voto-opcao-nova]')->text()));
        self::assertSame('Texto da opção (ex.: Sim)', $tela->filter('#pauta-' . $comum->getId() . ' [data-voto-nome-candidatura]')->first()->attr('placeholder'));
        self::assertSame('Adicionar candidatura', trim($tela->filter('#pauta-' . $eleicao . ' [data-voto-opcao-nova]')->text()));
        self::assertSame('Nome da candidatura ou chapa', $tela->filter('#pauta-' . $eleicao . ' [data-voto-nome-candidatura]')->first()->attr('placeholder'));
        self::assertStringNotContainsString('Candidato 1', $tela->html());
    }

    #[TestDox('Deliberação mostra Abstenções; eleição de cargo mostra Brancos nos resultados e Votos em branco na ata')]
    public function testAbstencoesNaDeliberacaoEBrancosNaEleicao(): void
    {
        [$assembleia, $pauta] = $this->cenarioDeVariasVagas(false, TipoDaPauta::EleicaoDeCargo);

        $tela = $this->client->request('GET', '/voto?aba=tra');
        self::assertSame('Brancos 1 · Nulos 0', $tela->filter('#assembleia-' . $assembleia->getId() . ' .voto-resultado-abst')->text());
        $ata = $this->client->request('GET', '/voto/assembleias/' . $assembleia->getId() . '/ata');
        $primeiras = $ata->filter('#pauta-' . $pauta->getId() . ' table tbody > tr > td:first-child')->each(static fn (Crawler $c): string => $c->text());
        self::assertContains('Votos em branco', $primeiras);
        self::assertNotContains('Abstenções', $primeiras);
        self::assertStringContainsString('Eleitos: 1 Ana & <Cia>, 2 Bia', $ata->filter('body')->text());
    }

    #[TestDox('Deliberação com vencedor Sim ou Não vira Aprovada ou Rejeitada na faixa, na decisão e na ata; a ata diz Abstenções')]
    public function testAprovadaERejeitadaNaDeliberacao(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::new()->publicada()->create(['tenant' => $this->escritorio])->_real();
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia, 'identificacao' => '101']);
        $pauta = PautaDaAssembleiaFactory::new()->encerrada()->comOpcoesPadrao()->create(['assembleia' => $assembleia, 'titulo' => 'Pintura'])->_real();
        $this->votar((int) $pauta->getId(), ['101' => 2]);

        $cartao = $this->client->request('GET', '/voto?aba=tra')->filter('#assembleia-' . $assembleia->getId());
        self::assertSame('Pintura: Rejeitada', trim($cartao->filter('.voto-resultado-faixa')->text()));
        self::assertSame('Rejeitada', trim($cartao->filter('.voto-decisao-ok')->text()));
        self::assertSame('Abstenções 0 · Nulos 0', trim($cartao->filter('.voto-resultado-abst')->text()));
        $ata = $this->client->request('GET', '/voto/assembleias/' . $assembleia->getId() . '/ata');
        self::assertStringContainsString('Resultado de Pintura: Rejeitada.', $ata->filter('body')->text());
        self::assertContains('Abstenções', $ata->filter('#pauta-' . $pauta->getId() . ' table tbody > tr > td:first-child')->each(static fn (Crawler $c): string => $c->text()));
    }

    /** @return array{Assembleia, PautaDaAssembleia} */
    private function cenarioDeVariasVagas(bool $empate = false, TipoDaPauta $tipo = TipoDaPauta::Deliberacao): array
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::new()->porFracao()->publicada()->create(['tenant' => $this->escritorio])->_real();
        $pauta = PautaDaAssembleiaFactory::new()->encerrada()->create([
            'assembleia' => $assembleia, 'titulo' => 'Conselho', 'vagas' => 2, 'tipo' => $tipo,
        ])->_real();
        foreach ([1 => 'Ana & <Cia>', 2 => 'Bia', 3 => 'Caio'] as $numero => $nome) {
            OpcaoDaPautaFactory::createOne(['pauta' => $pauta, 'numero' => $numero, 'rotulo' => $nome]);
        }
        OpcaoDaPautaFactory::new()->abstencao()->create(['pauta' => $pauta]);
        foreach (['101' => '0.400000', '102' => $empate ? '0.400000' : '0.300000', '103' => '0.300000'] as $id => $fracao) {
            UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia, 'identificacao' => (string) $id, 'fracao' => $fracao]);
        }
        $this->votar((int) $pauta->getId(), ['101' => [1, 2], '102' => [1, 3], '103' => 0]);

        return [$assembleia, $pauta];
    }

    /** @return list<array{int, string}> número e nome de cada opção da pauta, pelo número */
    private function opcoesNoBanco(int $pautaId): array
    {
        return array_map(
            static fn (array $l): array => [(int) $l['numero'], (string) $l['rotulo']],
            $this->em->getConnection()->fetchAllAssociative('SELECT numero, rotulo FROM voto.assembleia_opcao WHERE pauta_id = ? ORDER BY numero', [$pautaId]),
        );
    }

    /**
     * Grava os votos como a cédula grava: a participação da unidade e a soma no contador da opção.
     *
     * @param array<string, int|list<int>> $votos identificação da unidade => número da opção
     */
    private function votar(int $pautaId, array $votos): void
    {
        $pauta = $this->em->find(PautaDaAssembleia::class, $pautaId);
        self::assertNotNull($pauta);
        $opcoes = static::getContainer()->get(OpcaoDaPautaRepository::class);
        foreach ($votos as $identificacao => $numero) {
            $unidade = $this->em->getRepository(UnidadeDaAssembleia::class)->findOneBy(['assembleia' => $pauta->getAssembleia(), 'identificacao' => (string) $identificacao]);
            self::assertNotNull($unidade);
            $numeros = is_array($numero) ? $numero : [$numero];
            $escolhidas = array_values(array_filter($pauta->getOpcoes()->toArray(), static fn (OpcaoDaPauta $o): bool => in_array($o->getNumero(), $numeros, true)));
            $this->em->persist(new ParticipacaoNaPauta($unidade, $pauta));
            $opcoes->somarVotos($escolhidas, $unidade->pesoDoVoto());
        }
        $this->em->flush();
    }

    /**
     * Os campos "rótulo: valor" da seção da pauta na ata.
     *
     * @return array<string, string>
     */
    private function camposDaAta(Crawler $ata, int $pautaId): array
    {
        $campos = [];
        $ata->filter('#pauta-' . $pautaId . ' dl.voto-ata-campos > div')->each(static function (Crawler $c) use (&$campos): void {
            $campos[trim($c->filter('dt')->text())] = trim($c->filter('dd')->text());
        });

        return $campos;
    }

    /** @return list<int> ids das pautas pela ordem */
    private function pautasDa(int $assembleiaId): array
    {
        return array_map('intval', $this->em->getConnection()->fetchFirstColumn(
            'SELECT id FROM voto.assembleia_pauta WHERE assembleia_id = ? ORDER BY ordem',
            [$assembleiaId],
        ));
    }

    private function contarAssembleias(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM voto.assembleia WHERE tenant_id = ?', [$this->escritorio->getId()]);
    }

    /**
     * Um token CSRF válido para o id pedido, gravado na sessão do navegador como o SessionTokenStorage grava: a tela
     * nunca entrega o token de uma assembleia alheia, e sem ele a ação pararia no CSRF antes da guarda de posse.
     * Abre a página de nova assembleia, que não lê as assembleias (a leitura encerraria antes da ação a pauta de prazo vencido).
     */
    private function tokenValido(string $id): string
    {
        $this->client->request('GET', '/voto/assembleias/nova');
        $sessao = $this->client->getRequest()->getSession();
        $sessao->set('_csrf/' . $id, 'token-de-teste-' . $id);
        $sessao->save();

        return 'token-de-teste-' . $id;
    }

    public function testConferenciaDeOutroEscritorioDa404(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $outra = AssembleiaFactory::createOne()->_real();
        $this->client->request('GET', '/voto/assembleias/' . $outra->getId() . '/publicar');
        self::assertResponseStatusCodeSame(404);
    }

    public function testPostSemConferenciaNaoPublica(): void
    {
        $this->liberar();
        $this->entrar($this->usuario());
        $assembleia = AssembleiaFactory::createOne(['tenant' => $this->escritorio])->_real();
        PautaDaAssembleiaFactory::new(['assembleia' => $assembleia])->comOpcoesPadrao()->create();
        UnidadeDaAssembleiaFactory::createOne(['assembleia' => $assembleia]);
        $revisao = $this->client->request('GET', '/voto/assembleias/' . $assembleia->getId() . '/publicar');
        $form = $revisao->filter('form[data-voto-confirmar-publicacao]')->form();
        $valores = $form->getPhpValues();
        unset($valores['conferencia']);
        $this->client->request('POST', $form->getUri(), $valores);
        self::assertResponseRedirects('/voto/assembleias/' . $assembleia->getId() . '/publicar');
        $this->em->clear();
        self::assertSame(EstadoDaAssembleia::Rascunho, $this->em->find(Assembleia::class, $assembleia->getId())->getEstado());
    }

    private function publicarPelaConferencia(Crawler $unidades, int $id): Crawler
    {
        self::assertSame('/voto/assembleias/' . $id . '/publicar', $unidades->selectLink('Continuar')->attr('href'), 'a lista leva à revisão, com a equipe na mesma etapa');
        $revisao = $this->client->request('GET', '/voto/assembleias/' . $id . '/publicar');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('0,900000', $revisao->filter('[data-voto-conferencia]')->text());
        self::assertCount(2, $revisao->filter('[data-voto-revisao-pauta]'));
        $this->client->submit($revisao->filter('form[data-voto-confirmar-publicacao]')->form());
        self::assertResponseRedirects('/voto/assembleias/' . $id . '/pautas?publicada=1');
        $oferta = $this->client->followRedirect();
        self::assertStringContainsString('Deseja abrir a votação agora?', $oferta->filter('[data-voto-oferta-abertura]')->text());
        self::assertSame('2 pautas publicadas nesta assembleia. Na hora, a mesa libera todas de uma vez ou uma de cada vez.', trim($oferta->filter('[data-voto-varias-publicadas]')->text()));
        $painel = $this->client->request('GET', '/voto?aba=ges');
        return $painel;
    }

    private function liberar(): void
    {
        $liberacao = new LiberacaoDoVoto($this->escritorio);
        $liberacao->liberar();
        $this->em->persist($liberacao);
        $this->em->flush();
    }

    private function ligar(): void
    {
        $estado = $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'voto']);
        if (null !== $estado) {
            $estado->reativar(null, new \DateTimeImmutable());
            $this->em->flush();
        }
    }

    /** Perfil de sistema do escritório (passa pelo bypass do PermissionChecker, como em VotoTelaTest). */
    private function usuario(): User
    {
        $user = UserFactory::createOne(['fullName' => 'Síndica Teste', 'roles' => ['ROLE_USER']])->_real();
        $papel = (new TenantRole())->setTenant($this->escritorio)->setName('Perfil do Voto ' . uniqid())->setIsSystem(true);
        $this->em->persist($papel);
        $this->em->persist((new UserTenant($user, $this->escritorio))->setTenantRole($papel));
        $this->em->flush();

        return $user;
    }

    private function entrar(User $user): void
    {
        $this->logarComTenant($this->client, $user, $this->escritorio);
    }
}
