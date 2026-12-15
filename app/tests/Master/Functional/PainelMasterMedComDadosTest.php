<?php

declare(strict_types=1);

namespace App\Tests\Master\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Master\Controller\PainelMasterMedController;
use App\MasterMed\DTO\RetratoDaConta;
use App\MasterMed\Entity\MedConsumoDoMes;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedInscricao;
use App\MasterMed\Entity\MedUsuario;
use App\MasterMed\Enum\ModalidadeDoAtendimento;
use App\MasterMed\Enum\PapelDoUsuario;
use App\MasterMed\Enum\SituacaoDaAgenda;
use App\MasterMed\Enum\SituacaoDaConta;
use App\MasterMed\Enum\SituacaoDoSite;
use App\MasterMed\Enum\SituacaoDoUsuario;
use App\MasterMed\Enum\TipoDaInscricao;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Support\PaginaContraACsp;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * P5a: as abas Visão geral, Contas, Usuários e CRMs e Revisão de CRM com dado do espelho (desenho 21). A casca sem
 * dado continua coberta por `CascaDoMasterMedTest`. Arranjo por filho direto, textos e selos do desenho.
 */
#[CoversClass(PainelMasterMedController::class)]
final class PainelMasterMedComDadosTest extends JusPrimeWebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $tenant;
    private \DateTimeImmutable $agora;
    private int $proximoId = 500;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->agora = new \DateTimeImmutable();

        $this->tenant = new Tenant();
        $this->tenant->setName('Escritório Painel Med ' . uniqid());
        $this->em->persist($this->tenant);
        $perfil = new TenantRole();
        $perfil->setTenant($this->tenant);
        $perfil->setName('Advogado (a)');
        $perfil->setIsSystem(false);
        $this->em->persist($perfil);

        $user = new User();
        $user->setEmail(uniqid('painel_med_') . '@test.com');
        $user->setFullName('Master Med Teste');
        $user->setRoles(['ROLE_MASTER_MED']);
        $user->setIsActive(true);
        $user->setPassword('x');
        $this->em->persist($user);
        $vinculo = new UserTenant($user, $this->tenant);
        $vinculo->setTenantRole($perfil);
        $this->em->persist($vinculo);
        $this->em->flush();
        $this->logarComTenant($this->client, $user, $this->tenant);
    }

    /** @param list<string> $motivos */
    private function conta(string $nome, SituacaoDaConta $situacao, SituacaoDoSite $site = SituacaoDoSite::Publicado, ?int $questionario = 100, array $motivos = [], string $criadaEm = '2026-10-10', ?string $especialidade = 'Cardiologia'): MedConta
    {
        $id = ++$this->proximoId;
        $conta = MedConta::doRetrato(new RetratoDaConta(
            $id,
            $nome,
            $especialidade,
            'Brasília',
            'DF',
            ModalidadeDoAtendimento::AsDuas,
            SituacaoDaAgenda::Aberta,
            'medico' . $id . '.bluejus.com.br',
            $site,
            $motivos,
            $situacao,
            $questionario,
            new \DateTimeImmutable($criadaEm),
            new \DateTimeImmutable('2026-12-01'),
        ), $this->agora, $this->agora);
        $this->em->persist($conta);

        return $conta;
    }

    private function inscricao(MedConta $conta, string $uf, string $numero, ?string $rqe = null, TipoDaInscricao $tipo = TipoDaInscricao::Principal): void
    {
        $this->em->persist(new MedInscricao($conta, $uf, $numero, $tipo, $this->agora, $this->agora, $this->agora, rqe: $rqe, especialidade: $rqe === null ? null : 'Cardiologia'));
    }

    private function usuario(MedConta $conta, string $nome, PapelDoUsuario $papel = PapelDoUsuario::Titular, SituacaoDoUsuario $situacao = SituacaoDoUsuario::Ativo): void
    {
        $this->em->persist(new MedUsuario($conta, ++$this->proximoId, $nome, $papel, $situacao, $this->agora, $this->agora, $this->agora));
    }

    /** Dois médicos vivos (um com tudo em ordem, um retido), uma suspensa, uma excluída e dados de consumo. */
    private function cenario(): void
    {
        $ana = $this->conta('Ana Lima', SituacaoDaConta::Ativa);
        $this->inscricao($ana, 'DF', '1234', '55');
        $this->usuario($ana, 'Ana Lima');
        $this->usuario($ana, 'Bia Secretaria', PapelDoUsuario::Secretaria);
        $this->usuario($ana, 'Removida', PapelDoUsuario::Secretaria, SituacaoDoUsuario::Removido);
        $this->em->persist(new MedConsumoDoMes($ana, '2026-12', $this->agora, $this->agora, $this->agora, 12, 3, 1_610_612_736));

        $caio = $this->conta('Caio Prado', SituacaoDaConta::EmTeste, SituacaoDoSite::Retido, 40, ['questionario_incompleto', 'xyz_desconhecido']);
        $this->inscricao($caio, 'GO', '999');
        $this->inscricao($caio, 'DF', '1234', null, TipoDaInscricao::Secundaria);
        $this->usuario($caio, 'Caio Prado');

        $this->conta('Dora Suspensa', SituacaoDaConta::Suspensa, SituacaoDoSite::Retido, 10, ['conta_suspensa']);
        $excluida = $this->conta('Zeca Excluido', SituacaoDaConta::ExcluidaEmQuarentena, SituacaoDoSite::Retido, 5);
        $this->usuario($excluida, 'Usuario do Zeca');
        $this->em->flush();
    }

    private function abrir(): Crawler
    {
        $tela = $this->client->request('GET', '/master/med');
        self::assertResponseIsSuccessful();

        return $tela;
    }

    private static function semNbsp(string $texto): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace(["\u{00A0}", "\u{202F}"], ' ', $texto)));
    }

    #[TestDox('Visão geral: indicadores com dado, gráfico em SVG e alertas na ordem A1, A2, A3, cada um levando à aba certa')]
    public function testVisaoGeral(): void
    {
        $this->cenario();
        $tela = $this->abrir();
        $visao = $tela->filter('section[data-mmed-secao="visao"]');

        $kpis = $visao->filter(':scope > .mmed-kp > div[data-mmed-ir]');
        $valores = $kpis->each(fn (Crawler $k): array => [trim($k->filter(':scope > small')->text()), self::semNbsp($k->filter(':scope > b')->text()), trim($k->filter(':scope > span')->text()), $k->attr('data-mmed-ir')]);
        // P8b: a linha da receita traz o mês corrente escrito (muda com o relógio); o resto é fixo.
        self::assertMatchesRegularExpression('/^patrocínio · 100% BlueJus · \p{L}+ de \d{4}$/u', $valores[7][2]);
        $valores[7][2] = 'patrocínio · 100% BlueJus';
        self::assertSame([
            ['MÉDICOS', '3', '1 ativos · 1 em teste · 1 suspensa', 'contas'],
            ['SITES PUBLICADOS', '1', 'em bluejus.com.br', 'contas'],
            ['SECRETÁRIAS', '1', 'usuários sem acesso clínico', 'crm'],
            ['CRMs ÚNICOS', '2', '1 com inscrição secundária', 'crm'],
            ['ATENDIMENTOS', '12', 'registrados pelas contas', 'contas'],
            ['DOCUMENTOS', '3', 'receitas, atestados e relatórios', 'contas'],
            ['ARMAZENAMENTO', '1,5 GB', 'sem limite definido', 'planos'],
            ['RECEITA MENSAL', 'R$ 0,00', 'patrocínio · 100% BlueJus', 'pub'],
        ], $valores);

        $crescimento = $visao->filter(':scope > .mmed-card[data-mmed-crescimento]');
        $svg = $crescimento->filter(':scope > .mmed-sc > svg.mmed-grafico[role="img"]');
        self::assertCount(1, $svg);
        self::assertSame('Crescimento de contas e atendimentos', $svg->attr('aria-label'));
        self::assertStringContainsString('0 0 1200 190', (string) $svg->getNode(0)?->ownerDocument?->saveHTML($svg->getNode(0)));
        self::assertCount(2, $crescimento->filter('svg > polyline'));
        self::assertCount(0, $crescimento->filter(':scope .mmed-vz'));
        self::assertCount(2, $crescimento->filter(':scope > .mmed-sc > .mmed-legenda > span'));

        $itens = $visao->filter(':scope > .mmed-card[data-mmed-atencao] > .mmed-sc > .mmed-lst > .mmed-li');
        $textos = $itens->each(fn (Crawler $i): array => [$i->attr('data-mmed-ir'), $i->filter(':scope > i:first-child')->attr('class'), trim($i->filter(':scope > span > b')->text()), trim($i->filter(':scope > span > span')->text())]);
        self::assertSame([
            ['contas', 'bi bi-clipboard-check', 'Caio Prado · questionário em 40%', 'O site publica com lacunas enquanto o questionário não é concluído.'],
            ['rcrm', 'bi bi-patch-exclamation', 'Caio Prado · anuncia especialidade sem RQE', 'A Resolução CFM nº 2.336/2023 só permite anunciar especialidade com o RQE registrado no CRM.'],
            ['contas', 'bi bi-globe2', 'Caio Prado · site retido', 'Falta: questionário em 40%; outro motivo.'],
        ], $textos);
        self::assertCount(0, $visao->filter('.mmed-vz'), 'com alerta não há "Nada pendente."');
    }

    #[TestDox('contadores das abas: Contas = vivas, Usuários e CRMs = listados, Revisão = pendentes, Auditoria = linhas da trilha; na lista suspensa vai " (N)"')]
    public function testContadoresDasAbas(): void
    {
        $this->cenario();
        // A trilha só conta contas criadas nos últimos 12 meses: data relativa, para o teste não vencer com o tempo.
        $this->em->getConnection()->executeStatement('UPDATE med_conta SET criada_em = ?', [$this->agora->modify('-2 months')->format('Y-m-d')]);
        $this->em->clear();
        $tela = $this->abrir();

        $qt = fn (string $chave): string => trim($tela->filter(sprintf('.mmed-secs > button[data-mmed-sec="%s"] > .mmed-qt', $chave))->text());
        self::assertSame('3', $qt('contas'));
        self::assertSame('3', $qt('crm'), 'Ana, Bia e Caio; a removida e o usuário da conta excluída ficam fora');
        self::assertSame('1', $qt('rcrm'), 'só Caio: sem RQE, secundária e em teste');
        self::assertSame('4', $qt('audit'), 'a trilha: uma linha "Conta criada" por conta, a excluída também');
        foreach (['visao', 'planos', 'fin', 'pub'] as $semContador) {
            self::assertCount(0, $tela->filter(sprintf('.mmed-secs > button[data-mmed-sec="%s"] > .mmed-qt', $semContador)), $semContador);
        }
        self::assertStringContainsString('Contas e consultórios (3)', self::semNbsp($tela->filter('select[data-mmed-secs-pq] > option[value="contas"]')->text()));
        self::assertSame('Visão geral', self::semNbsp($tela->filter('select[data-mmed-secs-pq] > option[value="visao"]')->text()));
    }

    #[TestDox('Contas: uma linha por conta viva com as 6 células do desenho, selos de situação e chip do site; a excluída não aparece')]
    public function testContas(): void
    {
        $this->cenario();
        $tela = $this->abrir();
        $cartao = $tela->filter('section[data-mmed-secao="contas"] > .mmed-card');

        self::assertCount(1, $cartao->filter(':scope > .mmed-th.mmed-gc'));
        $linhas = $cartao->filter(':scope > .mmed-tr.mmed-gc');
        self::assertCount(3, $linhas);
        self::assertStringNotContainsString('Zeca', $cartao->text());

        $ana = $linhas->eq(0);
        self::assertSame(6, $ana->filter(':scope > span')->count());
        self::assertSame('Ana Lima', trim($ana->filter(':scope > span:nth-child(1) > .mmed-nm > .mmed-nm-txt > b')->text()));
        self::assertSame('AL', trim($ana->filter(':scope > span:nth-child(1) > .mmed-nm > .mmed-av.mmed-av-med')->text()));
        self::assertSame('CRM/DF 1234 · RQE 55', trim($ana->filter(':scope > span:nth-child(1) .mmed-sub')->text()));
        self::assertSame('Cardiologia', trim($ana->filter(':scope > span:nth-child(2) > b')->text()));
        self::assertSame('Brasília · Presencial e telemedicina', trim($ana->filter(':scope > span:nth-child(2) > .mmed-sub')->text()));
        self::assertMatchesRegularExpression('/^medico\d+$/', trim($ana->filter(':scope > span:nth-child(3) > .mmed-pfc')->text()), 'a coluna mostra só o nome curto (desenho 05, L349)');
        self::assertMatchesRegularExpression('/^medico\d+\.bluejus\.com\.br$/', (string) $ana->filter(':scope > span:nth-child(3) > .mmed-pfc')->attr('title'), 'o endereço completo fica no title');
        self::assertCount(1, $ana->filter(':scope > span:nth-child(3) > .mmed-pfc > i.bi-globe2'));
        self::assertSame('12', trim($ana->filter(':scope > span:nth-child(4) > b')->text()));
        self::assertSame('3 documentos', trim($ana->filter(':scope > span:nth-child(4) > .mmed-sub')->text()));
        self::assertSame(['Ativa'], $ana->filter(':scope > span:nth-child(5) > .mmed-et.mmed-et-ok')->each(fn (Crawler $e): string => trim($e->text())));

        $caio = $linhas->eq(1);
        $chip = $caio->filter(':scope > span:nth-child(3) > .mmed-pfc.mmed-pfc-retido');
        self::assertSame('retido', trim($chip->text()));
        self::assertSame('questionário em 40%; outro motivo', $chip->attr('title'), 'motivos traduzidos, nunca o código');
        self::assertCount(1, $chip->filter('i.bi-hourglass-split'));
        self::assertSame('Teste', trim($caio->filter(':scope > span:nth-child(5) > .mmed-et.mmed-et-az')->text()));
        self::assertSame('Médico', $caio->filter(':scope > span:nth-child(1)')->attr('data-r'), 'rótulo da célula no celular');

        $dora = $linhas->eq(2);
        self::assertSame('Suspensa', trim($dora->filter(':scope > span:nth-child(5) > .mmed-et.mmed-et-no')->text()));
        self::assertCount(0, $dora->filter('.mmed-pfc-retido'), 'suspensa não aparece como retida');
        self::assertCount(1, $dora->filter('button.mmed-ic i.bi-play-circle'), 'suspensa mostra o ícone de reativar');
        self::assertCount(0, $dora->filter('button.mmed-ic i.bi-pause-circle'));
    }

    #[TestDox('Contas: busca e filtros ligados, "Sites retidos (N)", contagem "N de TOTAL", fila de publicação e ações desativadas')]
    public function testBarraEAcoesDeContas(): void
    {
        $this->cenario();
        $cartao = $this->abrir()->filter('section[data-mmed-secao="contas"] > .mmed-card');

        $busca = $cartao->filter(':scope > .mmed-bar > .mmed-bs > input[data-mmed-busca-campo]');
        self::assertNull($busca->attr('disabled'));
        $filtros = $cartao->filter(':scope > .mmed-bar > button.mmed-b.mmed-b-pq[data-mmed-filtro]');
        self::assertSame(['Todas', 'Ativas', 'Em teste', 'Suspensas', 'Sites retidos (1)'], $filtros->each(fn (Crawler $b): string => trim($b->text())));
        self::assertSame(['', 'ativa', 'em_teste', 'suspensa', 'retidas'], $filtros->each(fn (Crawler $b): string => (string) $b->attr('data-mmed-filtro')));
        self::assertSame(['true', 'false', 'false', 'false', 'false'], $filtros->each(fn (Crawler $b): string => (string) $b->attr('aria-pressed')));
        self::assertSame('3 de 3', trim($cartao->filter(':scope > .mmed-bar > .mmed-m[data-mmed-contagem]')->text()));
        self::assertSame('{n} de {total}', $cartao->filter('[data-mmed-contagem]')->attr('data-mmed-modelo'));

        $linhas = $cartao->filter(':scope > .mmed-tr');
        self::assertSame(['0', '1', '0'], $linhas->each(fn (Crawler $l): string => (string) $l->attr('data-mmed-retida')), 'só a retida não suspensa');
        self::assertSame(['ativa', 'em_teste', 'suspensa'], $linhas->each(fn (Crawler $l): string => (string) $l->attr('data-mmed-situacao')));
        self::assertStringContainsString('ana lima', (string) $linhas->eq(0)->attr('data-mmed-busca'));

        $vazio = $cartao->filter(':scope > .mmed-vz[data-mmed-vazio-filtro]');
        self::assertNotNull($vazio->attr('hidden'));
        self::assertSame('Nada para mostrar aqui ainda.', trim($vazio->text()));

        $fila = $cartao->filter(':scope > .mmed-sc > .mmed-alerta[data-mmed-fila]');
        self::assertCount(1, $fila->filter(':scope > i.bi-hourglass-split'));
        self::assertSame('Fila de publicação. 1 site(s) prontos, mas retidos pelas travas definidas em Configurações globais: Caio Prado (questionário em 40%; outro motivo).', trim($fila->filter(':scope > span')->text()));

        foreach ($linhas as $i => $linha) {
            $acoes = (new Crawler($linha))->filter(':scope > span:nth-child(6) > .mmed-ac > button.mmed-ic');
            self::assertCount(4, $acoes, 'linha ' . $i . ' (o exportar é um link, não um botão)');
            self::assertSame('Ver detalhes', $acoes->eq(0)->attr('title'));
            self::assertNotNull($acoes->eq(0)->attr('data-mmed-ver'));
            self::assertNull($acoes->eq(0)->attr('disabled'));
            // Simular segue desligado (D5); suspender/reativar e excluir também, porque na suíte o Med não está conectado
            // (R13): o title diz o motivo. O exportar da conta (PR 10) é um link ligado, com o texto do desenho.
            self::assertNotNull($acoes->eq(1)->attr('disabled'));
            self::assertSame('Disponível quando o Med BlueJus enviar os dados.', $acoes->eq(1)->attr('title'));
            self::assertSame('mmed-aguardando-motivo', $acoes->eq(1)->attr('aria-describedby'));
            $exportar = (new Crawler($linha))->filter(':scope > span:nth-child(6) > .mmed-ac > a.mmed-ic');
            self::assertCount(1, $exportar, 'linha ' . $i);
            self::assertSame('/master/med/contas/' . (new Crawler($linha))->attr('data-mmed-conta') . '/dados.csv', $exportar->attr('href'));
            self::assertSame('Exportar os dados desta conta (portabilidade)', $exportar->attr('title'));
            self::assertSame('Exportar os dados desta conta (portabilidade)', $exportar->attr('aria-label'));
            self::assertCount(1, $exportar->filter('i.bi-download'));
            foreach ([2, 3] as $k) {
                self::assertNotNull($acoes->eq($k)->attr('disabled'), 'ação ' . $k);
                self::assertSame('O Med ainda não está conectado.', $acoes->eq($k)->attr('title'));
            }
        }
        self::assertSame(
            ['bi-box-arrow-up-right', 'bi-pause-circle', 'bi-trash3'],
            $linhas->eq(0)->filter('button.mmed-ic[disabled] > i')->each(fn (Crawler $i): string => str_replace('bi ', '', (string) $i->attr('class'))),
        );

        // Nova conta segue desligada (D6); Exportar CSV (PR 10) liga como link quando há conta.
        $rodape = $cartao->filter(':scope > .mmed-rod > button.mmed-b');
        self::assertSame(['Nova conta'], $rodape->each(fn (Crawler $b): string => trim($b->text())));
        $rodape->each(fn (Crawler $b) => self::assertNotNull($b->attr('disabled')));
        $csv = $cartao->filter(':scope > .mmed-rod > a.mmed-b[data-mmed-csv-contas]');
        self::assertCount(1, $csv);
        self::assertSame('Exportar CSV', trim($csv->text()));
        self::assertSame('/master/med/contas.csv', $csv->attr('href'));
        self::assertCount(1, $csv->filter('i.bi-filetype-csv'));
        self::assertSame('A exclusão guarda os dados por 365 dias antes de eliminar.', trim($cartao->filter(':scope > .mmed-rod > .mmed-m')->text()));
    }

    #[TestDox('Ver detalhes: janela com cabeçalho azul e um corpo por conta com os campos da spec, "não informado" para o que falta')]
    public function testJanelaDeDetalhes(): void
    {
        $this->cenario();
        $this->conta('Sem dados', SituacaoDaConta::EmTeste, SituacaoDoSite::ForaDoAr, null, [], '2026-11-03', null);
        $this->em->flush();
        $tela = $this->abrir();

        $janela = $tela->filter('.mmed-page > .mmed-jan-fundo[data-mmed-jan][hidden]');
        self::assertCount(1, $janela);
        self::assertSame('Detalhes da conta', trim($janela->filter('.mmed-jan > .mmed-jan-topo > b')->text()));
        self::assertCount(1, $janela->filter('.mmed-jan[role="dialog"][aria-modal="true"]'));
        self::assertCount(3, $janela->filter('[data-mmed-jan-fechar]'));

        $modelos = $tela->filter('section[data-mmed-secao="contas"] > template[data-mmed-detalhes]');
        self::assertCount(4, $modelos);
        $ana = $this->corpoDoModelo($modelos->eq(0));
        self::assertSame('Ana Lima', trim($ana->filter('.mmed-jan-id > b')->text()));
        $campos = $ana->filter('.mmed-jan-campo')->each(fn (Crawler $c): array => [trim(str_replace($c->filter('span')->text(), '', $c->text())), trim($c->filter('span')->text())]);
        self::assertCount(9, $campos);
        self::assertMatchesRegularExpression('/^medico\d+\.bluejus\.com\.br$/', $campos[5][1]);
        $campos[5][1] = 'site';
        self::assertSame([
            ['CRM e RQE', 'CRM/DF 1234 · RQE 55'],
            ['Especialidade', 'Cardiologia'],
            ['Cidade', 'Brasília'],
            ['Modalidade', 'Presencial e telemedicina'],
            ['Agenda', 'agenda aberta'],
            ['Endereço do site', 'site'],
            ['Questionário', '100%'],
            ['Criada em', '10/10/2026'],
            ['Último acesso', '01/12/2026'],
        ], $campos);
        self::assertSame('O painel do Master não abre conteúdo clínico desta conta.', trim($ana->filter('.mmed-jan-frase')->text()));

        $vazia = $this->corpoDoModelo($modelos->eq(3));
        $semDados = $vazia->filter('.mmed-jan-campo')->each(fn (Crawler $c): string => self::semNbsp($c->text()));
        self::assertContains('CRM e RQEnão informado', $semDados);
        self::assertContains('Especialidadenão informado', $semDados);
        self::assertContains('Questionárionão informado', $semDados);
    }

    private function corpoDoModelo(Crawler $modelo): Crawler
    {
        return new Crawler('<div>' . $modelo->html() . '</div>');
    }

    #[TestDox('Usuários e CRMs: 6 células, avatar verde só do titular com inscrição, papel, inscrição e selos derivados; removido e conta excluída fora')]
    public function testUsuarios(): void
    {
        $this->cenario();
        $cartao = $this->abrir()->filter('section[data-mmed-secao="crm"] > .mmed-card');

        self::assertCount(1, $cartao->filter(':scope > .mmed-bar > .mmed-bs > input[data-mmed-busca-campo]:not([disabled])'));
        self::assertCount(1, $cartao->filter(':scope > .mmed-th.mmed-gcrm'));
        $linhas = $cartao->filter(':scope > .mmed-tr.mmed-gcrm');
        self::assertCount(3, $linhas);
        self::assertStringNotContainsString('Removida', $cartao->text());
        self::assertStringNotContainsString('Usuario do Zeca', $cartao->text());

        $ana = $linhas->eq(0);
        self::assertSame('Ana Lima', trim($ana->filter(':scope > span:nth-child(1) b')->text()));
        self::assertCount(1, $ana->filter(':scope > span:nth-child(1) .mmed-av.mmed-av-med'));
        self::assertMatchesRegularExpression('/^medico\d+\.bluejus\.com\.br$/', trim($ana->filter(':scope > span:nth-child(1) .mmed-sub')->text()));
        self::assertSame('Médico (titular)', trim($ana->filter(':scope > span:nth-child(2) > .mmed-pfc')->text()));
        self::assertSame('CRM/DF 1234', trim($ana->filter(':scope > span:nth-child(3) > b')->text()));
        self::assertSame('RQE 55 · Cardiologia', trim($ana->filter(':scope > span:nth-child(3) > .mmed-sub')->text()));
        self::assertSame('Pode anunciar', trim($ana->filter(':scope > span:nth-child(4) > .mmed-et.mmed-et-ok')->text()));
        self::assertSame('Regular', trim($ana->filter(':scope > span:nth-child(5) > .mmed-et.mmed-et-ok')->text()));
        self::assertSame('rcrm', $ana->filter(':scope > span:nth-child(6) > .mmed-ac > button.mmed-ic')->attr('data-mmed-ir'));
        self::assertSame('Mandar para a revisão de CRM', $ana->filter('button.mmed-ic')->attr('title'));

        $bia = $linhas->eq(1);
        self::assertSame('Bia Secretaria', trim($bia->filter(':scope > span:nth-child(1) b')->text()));
        self::assertCount(1, $bia->filter(':scope > span:nth-child(1) .mmed-av:not(.mmed-av-med)'));
        self::assertSame('apoio de Ana Lima', trim($bia->filter(':scope > span:nth-child(1) .mmed-sub')->text()));
        self::assertSame('Secretária', trim($bia->filter(':scope > span:nth-child(2) > .mmed-pfc')->text()));
        self::assertSame('não é médico', trim($bia->filter(':scope > span:nth-child(3) > .mmed-m')->text()));
        self::assertSame('Acesso de apoio', trim($bia->filter(':scope > span:nth-child(4) > .mmed-et.mmed-et-ci')->text()));
        self::assertSame('Regular', trim($bia->filter(':scope > span:nth-child(5) > .mmed-et.mmed-et-ok')->text()));

        $caio = $linhas->eq(2);
        self::assertSame('CRM/GO 999 · secundária CRM/DF 1234', trim($caio->filter(':scope > span:nth-child(3) > b')->text()));
        self::assertSame('sem RQE registrado', trim($caio->filter(':scope > span:nth-child(3) > .mmed-sub')->text()));
        self::assertSame('Sem RQE', trim($caio->filter(':scope > span:nth-child(4) > .mmed-et.mmed-et-al')->text()));
        self::assertSame('Sem RQE', trim($caio->filter(':scope > span:nth-child(5) > .mmed-et.mmed-et-al')->text()));
    }

    #[TestDox('Usuários: titular sem inscrição fica "A conferir" (azul) com "inscrição não informada" e avatar azul')]
    public function testTitularSemInscricao(): void
    {
        $this->usuario($this->conta('Eva Sem Crm', SituacaoDaConta::Ativa), 'Eva Sem Crm');
        $this->em->flush();
        $linha = $this->abrir()->filter('section[data-mmed-secao="crm"] > .mmed-card > .mmed-tr');

        self::assertCount(1, $linha->filter(':scope > span:nth-child(1) .mmed-av:not(.mmed-av-med)'));
        self::assertSame('inscrição não informada', trim($linha->filter(':scope > span:nth-child(3) > .mmed-m')->text()));
        self::assertSame('A conferir', trim($linha->filter(':scope > span:nth-child(4) > .mmed-et.mmed-et-az')->text()));
        self::assertSame('A conferir', trim($linha->filter(':scope > span:nth-child(5) > .mmed-et.mmed-et-az')->text()));
    }

    #[TestDox('Usuários: CRM repetido entre contas troca o aviso azul pelo âmbar; sem repetição vale o "Nenhum CRM duplicado"')]
    public function testCrmRepetido(): void
    {
        $a = $this->conta('Um', SituacaoDaConta::Ativa);
        $this->usuario($a, 'Um');
        $this->inscricao($a, 'DF', '10', '1');
        $this->em->flush();
        $sem = $this->abrir()->filter('section[data-mmed-secao="crm"] > .mmed-card');
        self::assertSame('Nenhum CRM duplicado entre as contas.', trim($sem->filter(':scope > .mmed-sc > .mmed-info')->text()));
        self::assertCount(0, $sem->filter('.mmed-alerta'));

        $b = $this->conta('Dois', SituacaoDaConta::Ativa);
        $this->inscricao($b, 'DF', '10', '2');
        $this->em->flush();
        $com = $this->abrir()->filter('section[data-mmed-secao="crm"] > .mmed-card');
        self::assertSame('Há CRM repetido entre contas. Confira antes de publicar os sites.', trim($com->filter(':scope > .mmed-sc > .mmed-alerta')->text()));
        self::assertCount(1, $com->filter(':scope > .mmed-sc > .mmed-alerta > i.bi-exclamation-triangle'));
        self::assertCount(0, $com->filter(':scope > .mmed-sc > .mmed-info'));
    }

    #[TestDox('Revisão de CRM: uma linha por conta com inscrição, publicidade e selo "A conferir" ou "Conta suspensa", ação desativada')]
    public function testRevisaoDeCrm(): void
    {
        $ana = $this->conta('Ana Lima', SituacaoDaConta::Ativa);
        $this->inscricao($ana, 'DF', '1234', '55');
        $caio = $this->conta('Caio Prado', SituacaoDaConta::EmTeste);
        $this->inscricao($caio, 'GO', '999');
        $this->inscricao($caio, 'DF', '77', null, TipoDaInscricao::Secundaria);
        $dora = $this->conta('Dora Suspensa', SituacaoDaConta::Suspensa);
        $this->inscricao($dora, 'SP', '5', '8');
        $this->conta('Sem Inscricao', SituacaoDaConta::Ativa);
        $this->em->flush();

        $cartao = $this->abrir()->filter('section[data-mmed-secao="rcrm"] > .mmed-card');
        self::assertCount(0, $cartao->filter(':scope > .mmed-vz'));
        self::assertCount(1, $cartao->filter(':scope > .mmed-th.mmed-gcrm'));
        $linhas = $cartao->filter(':scope > .mmed-tr.mmed-gcrm');
        self::assertCount(3, $linhas);

        $a = $linhas->eq(0);
        self::assertSame('CRM/DF 1234', trim($a->filter(':scope > span:nth-child(2) > b')->text()));
        self::assertSame('inscrição única', trim($a->filter(':scope > span:nth-child(2) > .mmed-sub')->text()));
        self::assertSame('RQE 55', trim($a->filter(':scope > span:nth-child(3) > b')->text()));
        self::assertSame('Cardiologia', trim($a->filter(':scope > span:nth-child(3) > .mmed-sub')->text()));
        self::assertSame('Pode anunciar', trim($a->filter(':scope > span:nth-child(4) > .mmed-et.mmed-et-ok')->text()));
        self::assertSame('A conferir', trim($a->filter(':scope > span:nth-child(5) > .mmed-et.mmed-et-rx')->text()));
        // P5b: com RQE e sem conferir, a ação é um formulário de verdade (a conferência é do AcoesDoPainelMasterMedTest).
        $acao = $a->filter(':scope > span:nth-child(6) > .mmed-ac > form[data-mmed-envio] > button.mmed-ic');
        self::assertNull($acao->attr('disabled'));
        self::assertSame('Marcar como conferido', $acao->attr('title'));
        self::assertCount(1, $acao->filter('i.bi-check2-circle'));

        $c = $linhas->eq(1);
        self::assertSame('secundária: CRM/DF 77', trim($c->filter(':scope > span:nth-child(2) > .mmed-sub')->text()));
        self::assertSame('sem RQE · não pode anunciar a especialidade', trim($c->filter(':scope > span:nth-child(3) > .mmed-m')->text()));
        self::assertSame('Bloquear anúncio', trim($c->filter(':scope > span:nth-child(4) > .mmed-et.mmed-et-al')->text()));

        self::assertSame('Conta suspensa', trim($linhas->eq(2)->filter(':scope > span:nth-child(5) > .mmed-et.mmed-et-no')->text()));
    }

    #[TestDox('Revisão de CRM sem nenhuma inscrição: estado vazio sem cabeçalho; Usuários sem usuário: busca desativada')]
    public function testSemInscricaoNemUsuario(): void
    {
        $this->conta('Ana Lima', SituacaoDaConta::Ativa);
        $this->em->flush();
        $tela = $this->abrir();

        $rcrm = $tela->filter('section[data-mmed-secao="rcrm"] > .mmed-card');
        self::assertCount(1, $rcrm->filter(':scope > .mmed-vz[data-mmed-vazio]'));
        self::assertCount(0, $rcrm->filter('.mmed-th'));
        $crm = $tela->filter('section[data-mmed-secao="crm"] > .mmed-card');
        self::assertNotNull($crm->filter(':scope > .mmed-bar > .mmed-bs > input')->attr('disabled'));
        self::assertCount(0, $crm->filter('.mmed-tr'));
    }

    #[TestDox('conta sem nome: "Médico sem nome" na linha e no alerta, sem travessão nem dado de demonstração')]
    public function testSemNomeESemDemonstracao(): void
    {
        $semNome = new MedConta(990, new \DateTimeImmutable('2026-12-01'), $this->agora, $this->agora, $this->agora, nomeDoMedico: null, situacao: SituacaoDaConta::EmTeste);
        $this->em->persist($semNome);
        $this->cenario();
        $tela = $this->abrir();
        $html = (string) $this->client->getResponse()->getContent();

        self::assertCount(1, $tela->filter('section[data-mmed-secao="contas"] > .mmed-card > .mmed-tr')->reduce(fn (Crawler $l): bool => str_contains($l->text(), 'Médico sem nome')));

        // "Geovanna" só aparece no rótulo do modelo de fábrica, texto do desenho 21 (aba Configurações).
        $html = str_replace('Modelo de fábrica (site da Dra. Geovanna)', '', $html);
        foreach (['Geovanna', 'Ricardo Teles Monteiro', 'Rede Drogaria Vida', 'Hospital Santa Clara', 'Farlei Assis da Rocha', 'Luana Freire'] as $demonstracao) {
            self::assertStringNotContainsString($demonstracao, $html);
        }
        $pagina = $tela->filter('.mmed-page')->outerHtml();
        self::assertStringNotContainsString('—', $pagina);
        self::assertStringNotContainsString('–', $pagina);
    }

    #[TestDox('CSP: com dado a página continua sem script inline nem handler on*; só o med-painel.js')]
    public function testCspComDado(): void
    {
        $this->cenario();
        $tela = $this->abrir();
        $html = (string) $this->client->getResponse()->getContent();
        $csp = (string) $this->client->getResponse()->headers->get('Content-Security-Policy');

        self::assertSame([], PaginaContraACsp::violacoes($html, $csp));
        self::assertSame(1, substr_count($html, '/js/master/med-painel.js'));
        preg_match_all('/<script(?![^>]*\bsrc=)(?![^>]*\bnonce=)(?![^>]*type="application\/json")[^>]*>/i', $html, $soltos);
        self::assertSame([], $soltos[0]);
        $casca = $tela->filter('.mmed-page');
        self::assertCount(0, $casca->filter('script'));
        self::assertSame(0, preg_match('/\son[a-z]+="/i', $casca->outerHtml()));
    }
}
