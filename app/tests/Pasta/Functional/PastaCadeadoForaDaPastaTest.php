<?php

declare(strict_types=1);

namespace App\Tests\Pasta\Functional;

use App\Djen\Entity\PublicacaoDjen;
use App\Entity\Audit\AuditLog;
use App\Entity\Tarefa\TarefaMensagem;
use App\Cliente\Entity\ClientePF;
use App\Expediente\Entity\Marcador;
use App\Pasta\Entity\PastaPrazo;
use App\Pasta\Entity\PrioridadePasta;
use App\Inteligencia\Entity\AnaliseDeInteligencia;
use App\Entity\Tarefa\Tarefa;
use App\Pasta\Armazenamento\ChavesDePasta;
use App\Pasta\Entity\NivelDeAcesso;
use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\PastaDocumento;
use App\Pasta\Repository\PastaRepository;
use App\Pasta\Service\AcessoAPasta;
use App\Processo\Entity\Processo;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Shared\Armazenamento\FonteDeConteudo;
use App\Tests\Functional\JusPrimeWebTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * O cadeado fora da tela da pasta (spec pasta-cadeado §5): D1 (Lista, busca, CSV, processo), D3 (Push
 * global e Minhas Metas), D4 (auditoria), D5 (imagem embutida na peça) e o critério de DQL do
 * `AcessoAPasta` (`restringirAoVisivel` e `criterioDeVisivel`). D2 está no
 * `BuscarPastasDoAgenteUseCaseTest`; D6 no `ReconciliadorDePasta` (pasta com cadeado sai do sync).
 */
#[CoversNothing]
final class PastaCadeadoForaDaPastaTest extends JusPrimeWebTestCase
{
    use CriaCenarioDoCadeadoFuncionalTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararCliente();
    }

    private function vincularProcesso(Pasta $pasta, string $numero, string $assunto = 'Indenização por dano moral'): Processo
    {
        $processo = new Processo();
        $processo->setTenant($pasta->getTenant());
        $processo->setNumeroProcesso($numero);
        $processo->setAssuntoProcessual($assunto);
        $this->em()->persist($processo);
        $pasta->vincularProcesso($processo);
        $pasta->setNomeAcao('Ação sigilosa');
        $this->em()->flush();

        return $processo;
    }

    // ── D1 ─────────────────────────────────────────────────────────────

    #[TestDox('D1 Lista: a pasta oculta continua listada só com número, cliente e cadeado; a busca não casa por processo nem ação dela')]
    public function testListaEBusca(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $ana    = $this->criarColaborador($tenant);
        $oculta = $this->criarPasta($tenant, 'JOANA SIGILOSA');
        $this->vincularProcesso($oculta, '0700001-11.2026.8.07.0001');
        $this->trancar($oculta, $primario);
        $this->entrar($ana, $tenant);

        $c     = $this->client->xmlHttpRequest('GET', '/expediente/painel/acervo-geral');
        $linha = $c->filter('#tabelaPastas tbody > tr[data-pasta-id="' . $oculta->getId() . '"]');
        self::assertSame('1', $linha->attr('data-oculta'));
        self::assertNotEmpty($linha->attr('data-csrf-pedir'), 'o pedido da Lista leva o token da pasta');
        // A janela de sigilo abre pelos três modos (tabela, linha simples, cartão): todos levam o token.
        foreach (['.exp-simples-linha', '.exp-cartao'] as $modo) {
            $outro = $c->filter($modo . '[data-pasta-id="' . $oculta->getId() . '"]');
            if ($outro->count() > 0) {
                self::assertNotEmpty($outro->attr('data-csrf-pedir'), 'o token do pedido também em ' . $modo);
            }
        }
        self::assertStringContainsString('JOANA SIGILOSA', $linha->filter('td[data-col="cliente"]')->text());
        self::assertCount(1, $linha->filter('td[data-col="nup"] > .exp-nup-cel > i.js-cadeado + span.exp-nup'));
        self::assertSame('', trim($linha->filter('td[data-col="acao"]')->text()), 'sem ação');
        self::assertStringNotContainsString('Ação sigilosa', (string) $this->client->getResponse()->getContent());

        $porProcesso = $this->client->xmlHttpRequest('GET', '/expediente/painel/acervo-geral?busca=0700001');
        self::assertCount(0, $porProcesso->filter('tr[data-pasta-id="' . $oculta->getId() . '"]'), 'não casa pelo número do processo');
        $porAssunto = $this->client->xmlHttpRequest('GET', '/expediente/painel/acervo-geral?busca=dano moral');
        self::assertCount(0, $porAssunto->filter('tr[data-pasta-id="' . $oculta->getId() . '"]'), 'não casa pelo assunto');
        $porCliente = $this->client->xmlHttpRequest('GET', '/expediente/painel/acervo-geral?busca=joana');
        self::assertCount(1, $porCliente->filter('tr[data-pasta-id="' . $oculta->getId() . '"]'), 'casa pelo cliente');
        $porNumero = $this->client->xmlHttpRequest('GET', '/expediente/painel/acervo-geral?busca=' . strtolower((string) $oculta->getNup()));
        self::assertCount(1, $porNumero->filter('tr[data-pasta-id="' . $oculta->getId() . '"]'), 'casa pelo número da pasta');

        $this->entrar($primario, $tenant);
        $doPrimario = $this->client->xmlHttpRequest('GET', '/expediente/painel/acervo-geral?busca=0700001');
        self::assertCount(1, $doPrimario->filter('tr[data-pasta-id="' . $oculta->getId() . '"]'), 'o primário vê tudo');
    }

    #[TestDox('D1 CSV: a pasta oculta sai só com o número e o cliente')]
    public function testCsv(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $ana    = $this->criarColaborador($tenant);
        $oculta = $this->criarPasta($tenant, 'JOANA SIGILOSA');
        $this->vincularProcesso($oculta, '0700002-22.2026.8.07.0001');
        $this->trancar($oculta, $primario);
        $this->entrar($ana, $tenant);

        $this->client->request('GET', '/expediente/exportar.csv?colunas=cliente,acao,resp,sit');

        $csv = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('"' . $oculta->getNup() . '";"JOANA SIGILOSA";"";"";""', $csv);
        self::assertStringNotContainsString('Ação sigilosa', $csv);
    }

    #[TestDox('D1 processo: na tela do processo, a pasta oculta aparece com o número, o cliente e o cadeado, sem a ação')]
    public function testProcesso(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $ana    = $this->criarColaborador($tenant, 'Ana Equipe', ['modules.expediente.view', 'resources.pasta.view', 'resources.processo.view']);
        $oculta = $this->criarPasta($tenant, 'JOANA SIGILOSA');
        $processo = $this->vincularProcesso($oculta, '0700003-33.2026.8.07.0001');
        // Com uma pasta visível, o processo abre (K3 só fecha o processo de pastas todas ocultas).
        $this->criarPasta($tenant, 'PEDRO LIVRE')->vincularProcesso($processo);
        $this->em()->flush();
        $this->trancar($oculta, $primario);
        $this->entrar($ana, $tenant);

        $c = $this->client->request('GET', '/processos/' . $processo->getId());

        self::assertResponseIsSuccessful();
        $item = $c->filter('.pasta-vinculada')->reduce(static fn ($n): bool => str_contains($n->text(), 'JOANA'));
        self::assertCount(1, $item->filter('i.exp-cadeado'));
        self::assertStringContainsString('JOANA SIGILOSA', $item->text());
        self::assertStringNotContainsString('Ação sigilosa', $item->text());
    }

    #[TestDox('D1 processo, aba Tarefas (auditoria 1.03): as metas da pasta oculta não aparecem nem contam; o primário vê as duas')]
    public function testProcessoNaoMostraMetasDaPastaOculta(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $ana      = $this->criarColaborador($tenant, 'Ana Equipe', ['modules.expediente.view', 'resources.pasta.view', 'resources.processo.view']);
        $oculta   = $this->criarPasta($tenant, 'JOANA SIGILOSA');
        $processo = $this->vincularProcesso($oculta, '0700011-11.2026.8.07.0001');
        $livre    = $this->criarPasta($tenant, 'PEDRO LIVRE');
        $livre->vincularProcesso($processo);
        foreach ([[$oculta, 'Meta da pasta trancada', 'Descrição sigilosa da trancada'], [$livre, 'Meta da pasta livre', 'Descrição da livre']] as [$pasta, $titulo, $descricao]) {
            $meta = new Tarefa();
            $meta->setTitulo($titulo);
            $meta->setDescricao($descricao);
            $meta->setPasta($pasta);
            $meta->setTenant($tenant);
            $meta->setCriadoPor($primario);
            $this->em()->persist($meta);
        }
        $this->em()->flush();
        $this->trancar($oculta, $primario);
        $this->entrar($ana, $tenant);

        $c = $this->client->request('GET', '/processos/' . $processo->getId());

        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Meta da pasta trancada', $html);
        self::assertStringNotContainsString('Descrição sigilosa da trancada', $html);
        self::assertStringContainsString('Meta da pasta livre', $html);
        self::assertCount(1, $c->filter('#tarefas .tarefa-card'));
        self::assertSame('1', trim($c->filter('#tarefas-tab .bjp-etiqueta')->text()), 'o badge da aba conta só a meta visível');

        $this->entrar($primario, $tenant);
        $c = $this->client->request('GET', '/processos/' . $processo->getId());
        self::assertResponseIsSuccessful();
        self::assertCount(2, $c->filter('#tarefas .tarefa-card'), 'o primário vê as metas das duas pastas');
        self::assertSame('2', trim($c->filter('#tarefas-tab .bjp-etiqueta')->text()));
    }

    #[TestDox('K3 processo: o processo cujas pastas são todas ocultas não abre (403) e some da lista de processos; sem pasta, abre')]
    public function testProcessoDePastasTodasOcultas(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $ana    = $this->criarColaborador($tenant, 'Ana Equipe', ['modules.expediente.view', 'resources.pasta.view', 'resources.processo.view', 'modules.processos.view']);
        $oculta = $this->criarPasta($tenant);
        $fechado = $this->vincularProcesso($oculta, '0700009-99.2026.8.07.0001');
        $semPasta = new Processo();
        $semPasta->setTenant($tenant);
        $semPasta->setNumeroProcesso('0700010-10.2026.8.07.0001');
        $this->em()->persist($semPasta);
        $this->em()->flush();
        $this->trancar($oculta, $primario);
        $this->entrar($ana, $tenant);

        $this->client->request('GET', '/processos/' . $fechado->getId());
        self::assertResponseStatusCodeSame(403);
        $lista = (string) $this->client->request('GET', '/processos/')->html();
        self::assertStringNotContainsString('0700009-99', $lista);
        self::assertStringContainsString('0700010-10', $lista);
        $this->client->request('GET', '/processos/' . $semPasta->getId());
        self::assertResponseIsSuccessful();

        $this->entrar($primario, $tenant);
        $this->client->request('GET', '/processos/' . $fechado->getId());
        self::assertResponseIsSuccessful();
    }

    #[TestDox('D1 filtros: com qualquer filtro de atributo (responsável, prioridade, ação, painel, marcador) a pasta oculta fica fora; sem filtro, aparece')]
    public function testFiltrosNaoViramOraculo(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $ana = $this->criarColaborador($tenant);
        $marcador = new Marcador('Sigilo ' . uniqid(), $tenant, $primario);
        $this->em()->persist($marcador);
        $pastas = [];
        foreach (['oculta' => 'JOANA SIGILOSA', 'livre' => 'PEDRO LIVRE'] as $chave => $cliente) {
            $p = $this->criarPasta($tenant, $cliente);
            $p->setResponsavel($primario);
            $p->setPrioridade(PrioridadePasta::Urgente);
            $p->setNomeAcao('Ação de família');
            $p->addMarcador($marcador);
            $audiencia = new PastaPrazo($tenant, $p, $primario);
            $audiencia->definir(PastaPrazo::TIPO_AUDIENCIA, 'Audiência', new \DateTimeImmutable('+10 days'), '14:00', null);
            $this->em()->persist($audiencia);
            $pastas[$chave] = $p;
        }
        $this->em()->flush();
        $this->trancar($pastas['oculta'], $primario);
        $this->entrar($ana, $tenant);

        $tem = function (string $url, Pasta $p): bool {
            $c = $this->client->xmlHttpRequest('GET', $url);
            self::assertResponseIsSuccessful($url);

            return $c->filter('#tabelaPastas tbody > tr[data-pasta-id="' . $p->getId() . '"]')->count() === 1;
        };
        self::assertTrue($tem('/expediente/painel/acervo-geral', $pastas['oculta']), 'sem filtro de atributo a oculta aparece');
        foreach ([
            '?responsavel=' . $primario->getId(),
            '?prioridade=urgente',
            '?expediente=aud',
        ] as $filtro) {
            self::assertFalse($tem('/expediente/painel/acervo-geral' . $filtro, $pastas['oculta']), $filtro);
            self::assertTrue($tem('/expediente/painel/acervo-geral' . $filtro, $pastas['livre']), $filtro . ' (a livre aparece)');
        }
        self::assertFalse($tem('/expediente/marcador/' . $marcador->getId() . '/pastas', $pastas['oculta']), 'painel do marcador');
        self::assertTrue($tem('/expediente/marcador/' . $marcador->getId() . '/pastas', $pastas['livre']), 'painel do marcador (a livre)');

        // `acao` não é filtro da tela da Lista; é da consulta, e vale o mesmo.
        $porAcao = static::getContainer()->get(PastaRepository::class)->findByFilters(['acao' => 'fam'], $tenant, 1, 50, '', 'desc', null, $ana);
        self::assertNotContains((int) $pastas['oculta']->getId(), array_map(static fn (Pasta $p): int => (int) $p->getId(), $porAcao), 'filtro acao');

        // A mesma regra no agente de IA (os filtros do agente passam pela mesma consulta).
        $consulta = static::getContainer()->get(\App\Inteligencia\Service\ConsultaDePastasDoAgente::class);
        $ids = array_map(static fn (Pasta $p): int => (int) $p->getId(), $consulta->buscar(\App\Inteligencia\DTO\FiltroDoAgenteInput::daQuery(['prioridade' => 'urgente']), $tenant, 50, $ana));
        self::assertNotContains((int) $pastas['oculta']->getId(), $ids);
        self::assertContains((int) $pastas['livre']->getId(), $ids);
    }

    #[TestDox('Cobrança: a busca de pasta para vincular não oferece a pasta oculta (nem pela ação)')]
    public function testBuscaParaVinculo(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $ana    = $this->criarColaborador($tenant);
        $oculta = $this->criarPasta($tenant, 'JOANA SIGILOSA');
        $oculta->setNomeAcao('Monitória sigilosa');
        $this->em()->flush();
        $this->trancar($oculta, $primario);
        $repo = static::getContainer()->get(PastaRepository::class);

        $soVer = $this->criarPasta($tenant, 'JOSE SO VISUALIZA');
        $soVer->setNomeAcao('Monitória sigilosa');
        $this->em()->flush();
        $this->trancar($soVer, $primario, [[$ana, NivelDeAcesso::Visualizar]]);
        $ids = static fn (array $linhas): array => array_column($linhas, 'id');
        self::assertNotContains((int) $soVer->getId(), $ids($repo->buscarParaVinculo('sigilosa', $tenant, 20, [], $ana)), 'só visualizar: vincular escreveria nela');
        self::assertNotContains((int) $oculta->getId(), $ids($repo->buscarParaVinculo('sigilosa', $tenant, 20, [], $ana)));
        self::assertNotContains((int) $oculta->getId(), $ids($repo->buscarParaVinculo('', $tenant, 20, [], $ana)));
        self::assertContains((int) $oculta->getId(), $ids($repo->buscarParaVinculo('sigilosa', $tenant, 20, [])), 'sem quem busca (uso interno), nada muda');
    }

    #[TestDox('Dashboard: o número de "pastas criadas por X" não conta a pasta oculta para quem olha, como a lista')]
    public function testDashboardPastasCriadas(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $ana    = $this->criarColaborador($tenant);
        $oculta = $this->criarPasta($tenant);
        $livre  = $this->criarPasta($tenant);
        $oculta->setCriadoPor($primario);
        $livre->setCriadoPor($primario);
        $this->em()->flush();
        $this->trancar($oculta, $primario);

        $container = static::getContainer();
        $container->get('security.token_storage')->setToken(new \Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken($ana, 'main', $ana->getRoles()));
        $sessao = new \Symfony\Component\HttpFoundation\Session\Session(new \Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage());
        $sessao->set('current_tenant_id', $tenant->getId());
        $requisicao = new \Symfony\Component\HttpFoundation\Request();
        $requisicao->setSession($sessao);
        $container->get('request_stack')->push($requisicao);

        $contagem = $container->get(PastaRepository::class)->countCriadasPorCriador($tenant);

        self::assertSame(1, $contagem[(int) $primario->getId()] ?? 0);
    }

    #[TestDox('D1 Lista e cliente: a pasta oculta não vaza prioridade nem situação')]
    public function testListaEClienteNaoVazamPrioridadeNemSituacao(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $ana    = $this->criarColaborador($tenant, 'Ana Equipe', ['modules.expediente.view', 'resources.pasta.view', 'resources.cliente.view']);
        $oculta = $this->criarPasta($tenant, 'JOANA SIGILOSA');
        $oculta->setPrioridade(PrioridadePasta::Urgente);
        $oculta->setSituacao(Pasta::SITUACAO_ARQUIVADA);
        $cliente = new ClientePF();
        $cliente->setTenant($tenant);
        $cliente->setNomeCompleto('JOANA SIGILOSA');
        $cliente->setCpf('111.222.333-44');
        $cliente->setRg('');
        $cliente->setRgOrgaoExpedidor('');
        $cliente->setEmail('joana_' . uniqid() . '@test.com');
        $cliente->setCep('')->setEndereco('')->setCidade('')->setEstado('');
        $this->em()->persist($cliente);
        $oculta->addCliente($cliente);
        $this->em()->flush();
        $this->trancar($oculta, $primario);
        $this->entrar($ana, $tenant);

        $c = $this->client->xmlHttpRequest('GET', '/expediente/painel/acervo-geral');
        $linha = $c->filter('#tabelaPastas tbody > tr[data-pasta-id="' . $oculta->getId() . '"]');
        self::assertStringNotContainsString('pasta-row-urgente', (string) $linha->attr('class'));
        $simples = $c->filter('.exp-simples-linha[data-pasta-id="' . $oculta->getId() . '"] .exp-simples-ponto');
        self::assertNull($simples->attr('data-situacao'));
        self::assertNull($simples->attr('data-tip'));

        $c = $this->client->request('GET', '/clientes/' . $cliente->getId());
        self::assertResponseIsSuccessful();
        $vinculo = $c->filter('.vinculo-link')->reduce(static fn ($n): bool => str_contains($n->text(), (string) $oculta->getNup()));
        self::assertCount(1, $vinculo->filter('i.exp-cadeado'));
        self::assertStringNotContainsString('Arquivado', $vinculo->text());
    }

    #[TestDox('Agenda: prazos e audiências da pasta oculta não aparecem para quem não a vê')]
    public function testAgenda(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $ana    = $this->criarColaborador($tenant, 'Ana Equipe', ['modules.expediente.view', 'resources.pasta.view', 'modules.agenda.view', 'modules.pastas.view', 'resources.agenda.ver_prazos']);
        $oculta = $this->criarPasta($tenant);
        $livre  = $this->criarPasta($tenant);
        $data   = new \DateTimeImmutable('+3 days');
        $prazos = [];
        foreach (['oculta' => $oculta, 'livre' => $livre] as $chave => $pasta) {
            $prazo = new PastaPrazo($tenant, $pasta, $primario);
            $prazo->definir(PastaPrazo::TIPO_AUDIENCIA, 'Audiência', $data, '10:00', null);
            $this->em()->persist($prazo);
            $prazos[$chave] = $prazo;
        }
        $this->em()->flush();
        $this->trancar($oculta, $primario);
        $this->entrar($ana, $tenant);

        $this->client->request('GET', '/agenda/compromissos?de=' . $data->format('Y-m-d') . '&ate=' . $data->format('Y-m-d'));

        self::assertResponseIsSuccessful();
        $ids = array_column(json_decode((string) $this->client->getResponse()->getContent(), true)['itens'], 'id');
        self::assertContains('pz-' . $prazos['livre']->getId(), $ids);
        self::assertNotContains('pz-' . $prazos['oculta']->getId(), $ids);
    }

    #[TestDox('Lembretes: o prazo de hoje da pasta oculta não vira lembrete de quem não a vê')]
    public function testLembretes(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $ana    = $this->criarColaborador($tenant, 'Ana Equipe', ['modules.expediente.view', 'resources.pasta.view', 'modules.agenda.view', 'modules.pastas.view', 'resources.agenda.ver_prazos']);
        $oculta = $this->criarPasta($tenant);
        $livre  = $this->criarPasta($tenant);
        $prazos = [];
        foreach (['oculta' => $oculta, 'livre' => $livre] as $chave => $pasta) {
            $prazo = new PastaPrazo($tenant, $pasta, $primario);
            $prazo->definir(PastaPrazo::TIPO_AUDIENCIA, 'Audiência', new \DateTimeImmutable('today'), '23:30', null);
            $this->em()->persist($prazo);
            $prazos[$chave] = $prazo;
        }
        $this->em()->flush();
        $this->trancar($oculta, $primario);
        $this->entrar($ana, $tenant);

        $this->client->request('GET', '/agenda/lembretes');

        self::assertResponseIsSuccessful();
        $chaves = implode(' ', array_column(json_decode((string) $this->client->getResponse()->getContent(), true)['itens'], 'k'));
        self::assertStringContainsString('pz:' . $prazos['livre']->getId() . ':', $chaves);
        self::assertStringNotContainsString('pz:' . $prazos['oculta']->getId() . ':', $chaves);
    }

    #[TestDox('Agenda: "Avisar no Chat" do prazo da pasta oculta dá 404 para quem não a vê; o da livre avisa')]
    public function testAvisarPrazo(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $ana    = $this->criarColaborador($tenant, 'Ana Equipe', ['modules.expediente.view', 'resources.pasta.view', 'modules.agenda.view', 'modules.pastas.view', 'resources.agenda.ver_prazos']);
        $prazos = [];
        foreach (['oculta' => $this->criarPasta($tenant), 'livre' => $this->criarPasta($tenant)] as $chave => $pasta) {
            $prazo = new PastaPrazo($tenant, $pasta, $primario);
            $prazo->definir(PastaPrazo::TIPO_AUDIENCIA, 'Audiência', new \DateTimeImmutable('+3 days'), '10:00', null);
            $this->em()->persist($prazo);
            $prazos[$chave] = $prazo;
        }
        $this->em()->flush();
        $this->trancar($prazos['oculta']->getPasta(), $primario);
        $this->entrar($ana, $tenant);
        $cabecalho = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_X_CSRF_TOKEN' => 'TOKEN_ajax'];
        $corpo = (string) json_encode(['ids' => [$primario->getId()]]);

        $this->client->request('POST', '/agenda/prazos/' . $prazos['oculta']->getId() . '/avisar', [], [], $cabecalho, $corpo);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/agenda/prazos/' . $prazos['livre']->getId() . '/avisar', [], [], $cabecalho, $corpo);
        self::assertResponseIsSuccessful();
    }

    // ── D3 ─────────────────────────────────────────────────────────────

    #[TestDox('D3 Push global: some só o Push do processo cujas pastas são todas ocultas (lista e 404); com uma pasta visível, segue')]
    public function testPushGlobal(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $ana    = $this->criarColaborador($tenant, 'Ana Equipe', ['modules.expediente.view', 'resources.pasta.view', 'modules.djen.view']);
        $oculta = $this->criarPasta($tenant);
        $this->vincularProcesso($oculta, '0700004-44.2026.8.07.0001');
        // Processo em pasta oculta E em pasta visível: o Push dele continua (mesma regra do processo, K3).
        $compartilhado = $this->vincularProcesso($oculta, '0700005-55.2026.8.07.0001');
        $this->criarPasta($tenant, 'PEDRO LIVRE')->vincularProcesso($compartilhado);
        $this->em()->flush();
        $this->trancar($oculta, $primario);
        $visivel = new PublicacaoDjen();
        $visivel->setTenant($tenant);
        $visivel->setDjenId((string) random_int(100000, 999999));
        $visivel->setNumeroProcesso('07000055520268070001');
        $visivel->setSiglaTribunal('TJDFT');
        $visivel->setTipoComunicacao('Intimação compartilhada');
        $visivel->setDataDisponibilizacao(new \DateTimeImmutable('2026-10-10'));
        $this->em()->persist($visivel);
        $publicacao = new PublicacaoDjen();
        $publicacao->setTenant($tenant);
        $publicacao->setDjenId((string) random_int(100000, 999999));
        $publicacao->setNumeroProcesso('07000044420268070001');
        $publicacao->setSiglaTribunal('TJDFT');
        $publicacao->setTipoComunicacao('Intimação sigilosa');
        $publicacao->setDataDisponibilizacao(new \DateTimeImmutable('2026-10-10'));
        $this->em()->persist($publicacao);
        $this->em()->flush();
        $this->entrar($ana, $tenant);

        $this->client->request('GET', '/push-processual');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Intimação sigilosa', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('Intimação compartilhada', (string) $this->client->getResponse()->getContent(), 'o processo com uma pasta visível segue no Push');
        $this->client->request('GET', '/push-processual/' . $publicacao->getId());
        self::assertResponseStatusCodeSame(404);

        $this->entrar($primario, $tenant);
        $this->client->request('GET', '/push-processual');
        self::assertStringContainsString('Intimação sigilosa', (string) $this->client->getResponse()->getContent());
    }

    #[TestDox('D3 Minhas Metas: a meta da pasta oculta some da lista de quem é responsável por ela')]
    public function testMinhasMetas(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $ana    = $this->criarColaborador($tenant, 'Ana Equipe', ['modules.expediente.view', 'resources.pasta.view', 'modules.tarefas.view']);
        $oculta = $this->criarPasta($tenant);
        $livre  = $this->criarPasta($tenant);
        foreach ([[$oculta, 'Meta da pasta trancada'], [$livre, 'Meta da pasta livre']] as [$pasta, $titulo]) {
            $meta = new Tarefa();
            $meta->setTitulo($titulo);
            $meta->setDescricao('Descrição');
            $meta->setPasta($pasta);
            $meta->setTenant($tenant);
            $meta->setCriadoPor($primario);
            $meta->addResponsavel($ana);
            $this->em()->persist($meta);
        }
        $this->em()->flush();
        $this->trancar($oculta, $primario);
        $this->entrar($ana, $tenant);

        $this->client->request('GET', '/tarefas/minhas');

        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Meta da pasta livre', $html);
        self::assertStringNotContainsString('Meta da pasta trancada', $html);

        // As contagens do topo também deixam de contar a meta da pasta oculta.
        $acesso   = static::getContainer()->get(AcessoAPasta::class);
        $ocultas  = $acesso->idsOcultosPara($ana, (int) $tenant->getId());
        $metas    = static::getContainer()->get(\App\Tarefa\Repository\TarefaRepository::class);
        self::assertSame(1, $metas->contarPorAba($ana, $ocultas)[\App\Tarefa\Enum\AbaMetas::RESPONSAVEL->value]);
        self::assertSame(2, $metas->contarPorAba($ana)[\App\Tarefa\Enum\AbaMetas::RESPONSAVEL->value], 'sem o cadeado seriam duas');
        self::assertSame(1, $metas->contarPainelMinhasMetas($ana, $ocultas)['sem_prazo']);
    }

    #[TestDox('D3 metas da equipe: a meta da pasta oculta para quem olha não entra na lista nem no total')]
    public function testMetasDaEquipe(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $gestora = $this->criarColaborador($tenant, 'Gestora', ['modules.expediente.view', 'resources.pasta.view', 'modules.bi.view']);
        $ana     = $this->criarColaborador($tenant, 'Ana Equipe', ['modules.expediente.view', 'resources.pasta.view']);
        $oculta  = $this->criarPasta($tenant);
        $livre   = $this->criarPasta($tenant);
        foreach ([[$oculta, 'Meta equipe trancada'], [$livre, 'Meta equipe livre']] as [$pasta, $titulo]) {
            $meta = new Tarefa();
            $meta->setTitulo($titulo);
            $meta->setDescricao('Descrição');
            $meta->setPasta($pasta);
            $meta->setTenant($tenant);
            $meta->setCriadoPor($primario);
            $meta->addResponsavel($ana);
            $this->em()->persist($meta);
        }
        $this->em()->flush();
        $this->trancar($oculta, $primario);
        $this->entrar($gestora, $tenant);

        $this->client->request('GET', '/tarefas/equipe?status=todas');

        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Meta equipe livre', $html);
        self::assertStringNotContainsString('Meta equipe trancada', $html);
    }

    #[TestDox('sino e Ver todas: aviso ligado a pasta trancada depois (menção, meta) some e não conta; a resposta ao pedido continua')]
    public function testAvisosDaPastaOcultaSomemDoSino(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $ana    = $this->criarColaborador($tenant);
        $oculta = $this->criarPasta($tenant);
        $livre  = $this->criarPasta($tenant);
        $meta = new Tarefa();
        $meta->setTitulo('Meta da pasta trancada');
        $meta->setDescricao('Descrição');
        $meta->setPasta($oculta);
        $meta->setTenant($tenant);
        $meta->setCriadoPor($primario);
        $this->em()->persist($meta);
        $aviso = function (string $titulo, string $tipo, ?string $url, ?Tarefa $tarefa = null) use ($ana, $tenant): void {
            $n = new \App\Entity\Notificacao();
            $n->setUsuario($ana);
            $n->setTenant($tenant);
            $n->setTipo($tipo);
            $n->setTitulo($titulo);
            $n->setMensagem($titulo);
            $n->setUrl($url);
            $n->setTarefa($tarefa);
            $this->em()->persist($n);
        };
        $aviso('MENCAO NA PASTA TRANCADA', \App\Entity\Notificacao::TIPO_PASTA_MENCAO_REGISTRO, '/pasta/' . $oculta->getId() . '#pasta-msg-1');
        $aviso('META DA PASTA TRANCADA', \App\Entity\Notificacao::TIPO_TAREFA_CRIADA, null, $meta);
        $aviso('MENCAO NA PASTA LIVRE', \App\Entity\Notificacao::TIPO_PASTA_MENCAO_REGISTRO, '/pasta/' . $livre->getId() . '#pasta-msg-2');
        $aviso('RESPOSTA AO PEDIDO', \App\Entity\Notificacao::TIPO_PASTA_ACESSO_DECIDIDO, '/pasta/' . $oculta->getId());
        $this->em()->flush();
        // A menção e a meta foram gravadas antes; o cadeado vem depois.
        $this->trancar($oculta, $primario);
        $this->entrar($ana, $tenant);

        $todas = (string) $this->client->request('GET', '/notificacoes')->html();
        $this->client->request('GET', '/notificacoes/lista-dropdown');
        $sino = json_decode((string) $this->client->getResponse()->getContent(), true);

        foreach ([$todas, $sino['html']] as $tela) {
            self::assertStringNotContainsString('MENCAO NA PASTA TRANCADA', $tela);
            self::assertStringNotContainsString('META DA PASTA TRANCADA', $tela);
            self::assertStringContainsString('MENCAO NA PASTA LIVRE', $tela);
            self::assertStringContainsString('RESPOSTA AO PEDIDO', $tela);
        }
        self::assertSame(2, $sino['count'], 'os avisos da pasta oculta não contam como não lidos');
    }

    // ── D4 ─────────────────────────────────────────────────────────────

    #[TestDox('D4 auditoria: a linha da pasta oculta aparece sem o conteúdo e sem desfazer; o primário vê tudo')]
    public function testAuditoria(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $auditora = $this->criarColaborador($tenant, 'Ana Auditora', ['modules.expediente.view', 'admin.audit.view']);
        $oculta = $this->criarPasta($tenant);
        $this->trancar($oculta, $primario);
        // Uma alteração de verdade, numa requisição (a linha da auditoria leva o escritório da sessão).
        $this->entrar($primario, $tenant);
        $this->client->xmlHttpRequest('POST', '/pasta/' . $oculta->getId() . '/prioridade', ['prioridade' => 'urgente', '_token' => 'TOKEN_pasta_prioridade_' . $oculta->getId()]);
        self::assertResponseIsSuccessful();

        $this->entrar($auditora, $tenant);
        $html = (string) $this->client->request('GET', '/auditoria?entity=' . urlencode(Pasta::class))->html();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Pasta trancada pelo usuário primário', $html);
        self::assertStringNotContainsString('<strong>prioridade</strong>', $html);
        self::assertStringNotContainsString('/desfazer', $html);

        $this->entrar($primario, $tenant);
        $html = (string) $this->client->request('GET', '/auditoria?entity=' . urlencode(Pasta::class))->html();
        self::assertStringContainsString('<strong>prioridade</strong>', $html);
    }

    #[TestDox('D4 estendida: linhas da meta, da resposta da meta e da análise da IA de pasta oculta saem sem o conteúdo, e o desfazer é recusado')]
    public function testAuditoriaDasEntidadesLigadasAPasta(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $auditora = $this->criarColaborador($tenant, 'Ana Auditora', ['modules.expediente.view', 'admin.audit.view']);
        $oculta   = $this->criarPasta($tenant);
        $meta = new Tarefa();
        $meta->setTitulo('Meta qualquer');
        $meta->setDescricao('Descrição');
        $meta->setPasta($oculta);
        $meta->setTenant($tenant);
        $meta->setCriadoPor($primario);
        $this->em()->persist($meta);
        $this->em()->flush();
        $this->trancar($oculta, $primario);

        $linhas = [
            'meta'     => $this->linhaDeAuditoria($tenant, Tarefa::class, (string) $meta->getId(), ['changes' => ['titulo' => ['from' => 'Meta qualquer', 'to' => 'CONTEUDO SECRETO DA META']]]),
            'resposta' => $this->linhaDeAuditoria($tenant, TarefaMensagem::class, '999999', ['after' => ['conteudo' => 'CONTEUDO SECRETO DA RESPOSTA', 'tarefa' => ['id' => (string) $meta->getId()]]], 'create'),
            'analise'  => $this->linhaDeAuditoria($tenant, AnaliseDeInteligencia::class, '999998', ['after' => ['resumo' => 'CONTEUDO SECRETO DA ANALISE', 'alvoTipo' => 'pasta', 'alvoId' => $oculta->getId()]], 'create'),
            'proxy'    => $this->linhaDeAuditoria($tenant, 'Proxies\\__CG__\\' . Pasta::class, (string) $oculta->getId(), ['changes' => ['descricao' => ['from' => 'antes', 'to' => 'CONTEUDO SECRETO DA PASTA']]]),
        ];
        $this->entrar($auditora, $tenant);

        $html = (string) $this->client->request('GET', '/auditoria')->html();
        self::assertResponseIsSuccessful();
        foreach (['META', 'RESPOSTA', 'ANALISE', 'PASTA'] as $segredo) {
            self::assertStringNotContainsString('CONTEUDO SECRETO DA ' . $segredo, $html, $segredo);
        }
        self::assertSame(4, substr_count($html, 'Pasta trancada pelo usuário primário'));

        $this->client->request('POST', '/auditoria/' . $linhas['meta']->getId() . '/desfazer', ['_token' => 'TOKEN_audit_desfazer_' . $linhas['meta']->getId()]);
        self::assertResponseStatusCodeSame(403);

        $this->entrar($primario, $tenant);
        $html = (string) $this->client->request('GET', '/auditoria')->html();
        self::assertStringContainsString('CONTEUDO SECRETO DA META', $html, 'o primário vê tudo');
    }

    /** @param array<string, mixed> $diff */
    private function linhaDeAuditoria(\App\Entity\Tenant\Tenant $tenant, string $classe, string $id, array $diff, string $acao = 'update'): AuditLog
    {
        $linha = (new AuditLog())
            ->setAction($acao)
            ->setEntityClass($classe)
            ->setEntityId($id)
            ->setChanges(['diff' => $diff, 'context' => []])
            ->setTenantId($tenant->getId());
        $this->em()->persist($linha);
        $this->em()->flush();

        return $linha;
    }

    // ── D5 ─────────────────────────────────────────────────────────────

    #[TestDox('D5 imagem da peça: imagem citada por peça de pasta oculta é recusada; a de pasta livre é servida')]
    public function testImagemDaPeca(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $ana    = $this->criarColaborador($tenant);
        $oculta = $this->criarPasta($tenant);
        $livre  = $this->criarPasta($tenant);
        $armazenamento = static::getContainer()->get(ArmazenamentoDeArquivos::class);
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==', true);
        $chaves = [];
        foreach ([[$oculta, 'img_oculta_' . uniqid() . '.png'], [$livre, 'img_livre_' . uniqid() . '.png']] as [$pasta, $imagem]) {
            $chaves[] = $chaveImagem = ChavesDePasta::imagemDoEditor($tenant, $imagem);
            $armazenamento->gravar($chaveImagem, FonteDeConteudo::deTexto($png));
            $peca = 'peca_' . uniqid() . '.html';
            $chaves[] = $chavePeca = ChavesDePasta::documentoPorNome((int) $tenant->getId(), $peca);
            $armazenamento->gravar($chavePeca, FonteDeConteudo::deTexto('<p><img src="/uploads/pastas/' . $imagem . '"></p>'));
            $doc = new PastaDocumento();
            $doc->setPasta($pasta);
            $doc->setTenant($tenant);
            $doc->setTitulo('Peça');
            $doc->setCategoria(PastaDocumento::CATEGORIA_PECA);
            $doc->setCaminhoArquivo($peca);
            $doc->setNomeOriginal('Peça.html');
            $doc->setMimeType('text/html');
            $doc->setTamanhoBytes(10);
            $this->em()->persist($doc);
            $imagens[] = $imagem;
        }
        $this->em()->flush();
        $this->trancar($oculta, $primario);
        $this->entrar($ana, $tenant);

        try {
            $this->client->request('GET', '/uploads/pastas/' . $imagens[0]);
            self::assertResponseStatusCodeSame(403);
            $this->client->request('GET', '/uploads/pastas/' . $imagens[1]);
            self::assertResponseIsSuccessful();
        } finally {
            foreach ($chaves as $chave) {
                $armazenamento->excluir($chave);
            }
        }
    }

    // ── O critério de DQL do AcessoAPasta ──────────────────────────────

    #[TestDox('restringirAoVisivel e niveisEmLote: só as pastas que a pessoa vê (sem cadeado, Visualizar ou Editar)')]
    public function testRestringirAoVisivel(): void
    {
        [$primario, $tenant] = $this->criarEscritorio();
        $ana = $this->criarColaborador($tenant);
        $livre = $this->criarPasta($tenant);
        $todos = $this->criarPasta($tenant);
        $verAna = $this->criarPasta($tenant);
        $semAna = $this->criarPasta($tenant);
        $this->trancar($todos, $primario);
        $this->trancar($verAna, $primario, [[$ana, NivelDeAcesso::Visualizar]]);
        $this->trancar($semAna, $primario, [[$this->criarColaborador($tenant, 'Bia'), NivelDeAcesso::Editar]]);
        $acesso = static::getContainer()->get(AcessoAPasta::class);

        $ids = function (\App\Entity\Auth\User $quem) use ($acesso, $tenant): array {
            $qb = static::getContainer()->get(PastaRepository::class)->createQueryBuilder('p')->select('p.id')
                ->andWhere('p.tenant = :t')->setParameter('t', $tenant)->orderBy('p.id');
            $acesso->restringirAoVisivel($qb, 'p', $quem);

            return array_map('intval', $qb->getQuery()->getSingleColumnResult());
        };

        self::assertSame([(int) $livre->getId(), (int) $verAna->getId()], $ids($ana));
        self::assertSame([(int) $todos->getId(), (int) $semAna->getId()], self::ordenados($acesso->idsOcultosPara($ana, (int) $tenant->getId())), 'para SQL nativo');
        self::assertSame([], $acesso->idsOcultosPara($primario, (int) $tenant->getId()), 'o primário não tem pasta oculta');
        $niveis = $acesso->niveisEmLote($ana, [$livre, $todos, $verAna, $semAna]);
        self::assertSame(['editar', 'oculto', 'visualizar', 'oculto'], array_values(array_map(static fn (NivelDeAcesso $n): string => $n->value, $niveis)));
    }

    /** @param list<int> $ids @return list<int> */
    private static function ordenados(array $ids): array
    {
        sort($ids);

        return $ids;
    }
}
