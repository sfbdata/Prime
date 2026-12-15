<?php

declare(strict_types=1);

namespace App\Tests\Master\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Master\Controller\PainelMasterMedController;
use App\Master\Twig\MasterMedExtension;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Support\PaginaContraACsp;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Casca da central do Med, `/master/med` (spec docs/specs/master-med-perfil-e-casca.md §4; docs/specs/master-med.md §3 a
 * §6; desenho docs/design/master-med-07-12-26/21 - Master MED - VS 07.12.26.html): topo, aviso fixo, as 17 abas na
 * ordem do desenho, o cartão de cada aba com os textos fixos e o estado vazio, os 8 indicadores em zero e nenhuma
 * ação que grave. As entradas pelo menu de cima (só para quem administra o Med) e pelo painel `/master`.
 */
#[CoversClass(PainelMasterMedController::class)]
#[CoversClass(MasterMedExtension::class)]
final class CascaDoMasterMedTest extends JusPrimeWebTestCase
{
    /** SECOES do desenho (L229-247): chave, rótulo e ícone, nesta ordem. */
    private const ABAS = [
        ['visao', 'Visão geral', 'bi-speedometer2'],
        ['contas', 'Contas e consultórios', 'bi-hospital'],
        ['crm', 'Usuários e CRMs', 'bi-person-vcard'],
        ['planos', 'Planos e armazenamento', 'bi-sliders'],
        ['fin', 'Financeiro', 'bi-cash-coin'],
        ['desemp', 'Desempenho dos sites', 'bi-activity'],
        ['audit', 'Segurança e auditoria', 'bi-journal-check'],
        ['config', 'Configurações globais', 'bi-gear'],
        ['com', 'Comercial e e-mails', 'bi-megaphone'],
        ['ind', 'Indicações do Med', 'bi-share'],
        ['sd', 'Chamados e orçamentos', 'bi-headset'],
        ['recomp', 'Recompensas', 'bi-gift'],
        ['notif', 'Central de Notificações', 'bi-bell'],
        ['metr', 'Métricas e cookies', 'bi-bar-chart-line'],
        ['blog', 'Artigos e conteúdo', 'bi-journal-text'],
        ['rcrm', 'Revisão de CRM', 'bi-patch-check'],
        ['pub', 'Patrocínio e publicidade', 'bi-badge-ad'],
    ];

    /** Subtítulo de cada aba, literal do `tit()` de cada V.<aba> do desenho (L360 a L561). */
    private const SUBTITULOS = [
        'contas' => 'Cada conta é um médico com seu site e seu painel. O Master vê metadados: quantidade, consumo e situação, nunca o conteúdo clínico.',
        'crm' => 'O equivalente à OAB no Med. A diferença: o CRM é por estado, o médico pode ter inscrição secundária em outro CRM, e a especialidade só pode ser anunciada com RQE registrado.',
        'planos' => 'O plano do médico é gratuito. O que se controla aqui é o consumo: espaço de fotos e documentos, número de usuários e as travas de modalidade e de agenda que a conta escolheu.',
        'fin' => 'O médico não paga nada pelo sistema. A receita vem do patrocínio e dos ajustes personalizados; o custo é o de manter cada site no ar, que será fechado quando o time de T.I. definir servidor e hospedagem.',
        'desemp' => 'Cada conta publica um site. Aqui se vê se ele está no ar, quanto demora para abrir no celular do paciente e se registrou erro nas últimas 24 horas.',
        'audit' => 'Toda ação do Master fica registrada, com data, responsável e conta atingida.',
        'config' => 'Valem para todas as contas do Med. Ajuste aqui só o que é padrão da plataforma; o que é de um médico só se muda na conta dele, pelo chamado.',
        'com' => 'Captação de médicos para a plataforma. O envio mostra a dor e a solução, não só o convite: quem não tem site perde o paciente que pesquisa antes de marcar.',
        'ind' => 'Médico indica médico. Como o sistema é gratuito, o prêmio não é desconto: é posição na vitrine e prioridade de atendimento nos chamados.',
        'sd' => 'O sistema é gratuito; o ajuste sob medida é pago. O médico abre o chamado, o técnico avalia, devolve o orçamento em horas e o ajuste entra só naquela conta, sem alterar o sistema dos demais.',
        'recomp' => 'O que o médico ganha ao trazer outro médico. Nada em dinheiro e nada que mexa em preço, porque não há preço a descontar.',
        'notif' => 'Avisos que aparecem dentro do painel do médico. Nunca chegam ao paciente e nunca saem daqui com conteúdo clínico.',
        'metr' => 'Quanto o site do médico está sendo visto e de onde vem a visita.',
        'blog' => 'O médico escreve para o próprio site. Antes de publicar, o texto passa pela conferência de publicidade médica.',
        'rcrm' => 'O mesmo papel da Revisão de OAB no BlueJus, com as regras da medicina: inscrição principal, inscrição secundária em outro estado e RQE por especialidade.',
        'pub' => 'Farmácias, hospitais e laboratórios patrocinam o espaço. A receita é 100% do BlueJus; o médico não recebe e não precisa fazer nada.',
    ];

    private const AVISO = 'Painel exclusivo do Master do Med. Mostra metadados das contas dos médicos (quantidade, consumo, situação, publicidade), nunca prontuário, receita ou dado de paciente.';
    private const AGUARDANDO = 'Disponível quando o Med BlueJus enviar os dados.';
    private const VAZIO = 'Nada para mostrar aqui ainda.';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $tenant;
    private TenantRole $perfilSecundario;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $this->tenant = new Tenant();
        $this->tenant->setName('Escritório Casca Med ' . uniqid());
        $this->em->persist($this->tenant);

        $this->perfilSecundario = new TenantRole();
        $this->perfilSecundario->setTenant($this->tenant);
        $this->perfilSecundario->setName('Advogado (a)');
        $this->perfilSecundario->setIsSystem(false);
        $this->em->persist($this->perfilSecundario);
        $this->em->flush();
    }

    #[TestDox('topo do desenho: título com bi-heart-pulse, "Perfis" volta à lista de perfis do escritório e "Relatório" ligado como link para outra aba; aviso fixo literal')]
    public function testTopoEAviso(): void
    {
        $tela = $this->abrirCentral(['ROLE_MASTER_MED']);

        self::assertSame('Master do Sistema Med BlueJus', trim($tela->filter('.mmed-page > .mmed-topo > h1.mmed-titulo')->text()));
        self::assertCount(1, $tela->filter('.mmed-page > .mmed-topo > h1.mmed-titulo > i.bi.bi-heart-pulse:first-child'));

        $perfis = $tela->filter('.mmed-page > .mmed-topo > a.mmed-b[data-mmed-perfis]');
        self::assertSame('Perfis', trim($perfis->text()));
        self::assertSame('/tenant/' . $this->tenant->getId() . '/roles', $perfis->attr('href'));
        self::assertCount(1, $perfis->filter('i.bi-arrow-left'));

        $relatorio = $tela->filter('.mmed-page > .mmed-topo > a.mmed-b.mmed-b-p[data-mmed-relatorio]');
        self::assertSame('Relatório', trim($relatorio->text()));
        self::assertCount(1, $relatorio->filter('i.bi-printer'));
        self::assertSame('/master/med/relatorio', $relatorio->attr('href'));
        self::assertSame('_blank', $relatorio->attr('target'));
        self::assertSame('noopener', $relatorio->attr('rel'));
        self::assertCount(0, $tela->filter('.mmed-page > .mmed-topo > button'), 'o Relatório liga sempre, mesmo sem nenhuma conta');

        self::assertSame(self::AVISO, trim($tela->filter('.mmed-page > .mmed-info[data-mmed-aviso] > span')->text()));
        self::assertCount(1, $tela->filter('.mmed-page > .mmed-info[data-mmed-aviso] > i.bi-shield-lock'));
    }

    #[TestDox('barra azul (desenho 21, L135): nome da central no lugar de "Perfis", com a versão curta para tela estreita; o motivo das ações desativadas existe uma vez na página')]
    public function testBarraAzulEMotivo(): void
    {
        $tela = $this->abrirCentral(['ROLE_MASTER_MED']);

        self::assertSame('Master do Sistema Med BlueJus', trim($tela->filter('.navtop-page-title > .navtop-titulo-longo')->text()));
        self::assertSame('Master MED', trim($tela->filter('.navtop-page-title > .navtop-titulo-curto')->text()));
        self::assertSame(self::AGUARDANDO, trim($tela->filter('.mmed-page > #mmed-aguardando-motivo.mmed-so-leitor')->text()));
    }

    #[TestDox('papel sob o nome (desenho 21, L136-139): "MASTER · MED BLUEJUS" dentro da central; fora dela o Master Med leva o papel do Med antes do papel no escritório e o Master do BlueJus continua como era')]
    public function testPapelNaBarra(): void
    {
        $tela = $this->abrirCentral(['ROLE_MASTER_MED']);
        self::assertSame('MASTER · MED BLUEJUS', trim($tela->filter('.navtop-user-info > .navtop-user-papel')->text()));

        $fora = $this->client->request('GET', '/tenant/' . $this->tenant->getId() . '/roles');
        self::assertStringStartsWith('MASTER · MED BLUEJUS · USUÁRIO ', trim($fora->filter('.navtop-user-info > .navtop-user-papel')->text()));
    }

    #[TestDox('papel sob o nome para o Master do BlueJus: "MASTER · MED BLUEJUS" só dentro da central do Med')]
    public function testPapelNaBarraDoMaster(): void
    {
        $tela = $this->abrirCentral(['ROLE_SUPER_ADMIN']);
        self::assertSame('MASTER · MED BLUEJUS', trim($tela->filter('.navtop-user-info > .navtop-user-papel')->text()));

        $fora = $this->client->request('GET', '/master');
        self::assertStringStartsWith('MASTER', trim($fora->filter('.navtop-user-info > .navtop-user-papel')->text()));
        self::assertStringNotContainsString('MED BLUEJUS', $fora->filter('.navtop-user-info > .navtop-user-papel')->text());
    }

    #[TestDox('o modal de Configurações reordena os atalhos no fim da barra, sem procurar o item MASTER MED, que saiu do menu de cima')]
    public function testAtalhosSemOItemDoMasterMed(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__, 3) . '/public/js/configuracoes-usuario.js');

        self::assertStringNotContainsString('data-master-med', $js);
        self::assertStringContainsString('b.appendChild(link);', $js);
    }

    #[TestDox('Master sem escritório: "Perfis" leva ao mesmo destino do "Voltar" do /master (o dashboard)')]
    public function testPerfisSemEscritorio(): void
    {
        $master = $this->usuario(['ROLE_SUPER_ADMIN']);
        $this->client->loginUser($master);
        $this->marcarTermosAceitos($this->client);

        $tela = $this->client->request('GET', '/master/med');

        self::assertResponseIsSuccessful();
        self::assertSame('/dashboard', $tela->filter('a.mmed-b[data-mmed-perfis]')->attr('href'));
    }

    #[TestDox('as 17 abas na ordem do desenho, filhas diretas da faixa, com rótulo e ícone; a lista suspensa tem as mesmas; só a Visão geral abre; nenhum contador')]
    public function testAbas(): void
    {
        $tela = $this->abrirCentral(['ROLE_SUPER_ADMIN']);

        $botoes = $tela->filter('.mmed-page > .mmed-secs > button[data-mmed-sec]');
        self::assertCount(17, $botoes);
        foreach (self::ABAS as $i => [$chave, $rotulo, $icone]) {
            $botao = $botoes->eq($i);
            self::assertSame($chave, $botao->attr('data-mmed-sec'));
            self::assertSame($rotulo, trim($botao->text()), $chave);
            self::assertCount(1, $botao->filter('i.bi.' . $icone . ':first-child'), $chave);
            self::assertSame($i === 0 ? 'true' : 'false', $botao->attr('aria-selected'), $chave);
        }

        $opcoes = $tela->filter('.mmed-page > select.mmed-secs-pq[data-mmed-secs-pq] > option');
        self::assertSame(array_column(self::ABAS, 0), $opcoes->each(static fn (Crawler $o): string => (string) $o->attr('value')));
        self::assertSame(array_column(self::ABAS, 1), $opcoes->each(static fn (Crawler $o): string => trim($o->text())));

        self::assertCount(0, $tela->filter('.mmed-secs .qt, .mmed-secs .mmed-qt'), 'contador zero não aparece');

        $secoes = $tela->filter('.mmed-page > section.mmed-secao[data-mmed-secao]');
        self::assertSame(array_column(self::ABAS, 0), $secoes->each(static fn (Crawler $s): string => (string) $s->attr('data-mmed-secao')));
        self::assertSame(['visao'], $tela->filter('.mmed-page > section.mmed-secao:not([hidden])')->each(static fn (Crawler $s): string => (string) $s->attr('data-mmed-secao')));
    }

    #[TestDox('cada aba (fora a Visão geral) tem o cartão com o título e o subtítulo literais do desenho e o estado vazio, sem cabeçalho de tabela')]
    public function testCartoesDasAbas(): void
    {
        $tela = $this->abrirCentral(['ROLE_MASTER_MED']);

        foreach (self::ABAS as [$chave, $rotulo]) {
            if ($chave === 'visao') {
                continue;
            }
            $cartao = $tela->filter(sprintf('section[data-mmed-secao="%s"] > .mmed-card', $chave));
            self::assertCount(1, $cartao, $chave);
            self::assertSame($rotulo, trim($cartao->filter(':scope > .mmed-tt > h2')->text()), $chave);
            self::assertSame(self::SUBTITULOS[$chave], trim($cartao->filter(':scope > .mmed-tt > p')->text()), $chave);
            $vazios = $cartao->filter(':scope > .mmed-vz[data-mmed-vazio]');
            if ($chave === 'config' || $chave === 'recomp') {
                self::assertCount(0, $vazios, $chave . ': o desenho não tem tabela nesta aba');
                continue;
            }
            self::assertCount(1, $vazios, $chave);
            self::assertSame(self::VAZIO, trim($vazios->text()), $chave);
            self::assertCount(1, $vazios->filter('i.bi-inbox'), $chave);
        }
        self::assertCount(0, $tela->filter('.mmed-page .th, .mmed-page .mmed-th'), 'tabela() sem linhas devolve só o vazio, sem cabeçalho');
    }

    #[TestDox('os avisos fixos de regra de cada aba, como no desenho (sem travessão)')]
    public function testAvisosFixos(): void
    {
        $tela = $this->abrirCentral(['ROLE_MASTER_MED']);

        $avisos = [
            ['crm', 'mmed-trava', 'bi-shield-check', 'Pós-graduação lato sensu sai como "com pós-graduação em [área], NÃO ESPECIALISTA".'],
            ['crm', 'mmed-info', 'bi-check2-circle', 'Nenhum CRM duplicado entre as contas.'],
            ['planos', 'mmed-trava', 'bi-camera-video', 'Contas com telemedicina ativa seguem a Resolução CFM nº 2.314/2022'],
            ['fin', 'mmed-info', 'bi-info-circle', 'Os valores de custo são estimativa de projeto, não contratados.'],
            ['audit', 'mmed-trava', 'bi-lock', 'Limite de projeto, gravado no sistema: o Master do Med não abre prontuário'],
            ['sd', 'mmed-info', 'bi-diagram-3', 'Fluxo: chamado aberto · análise técnica · orçamento (horas × valor da hora)'],
            ['metr', 'mmed-trava', 'bi-shield-lock', 'Regra do produto: nada que indique condição de saúde do visitante é gravado'],
            ['blog', 'mmed-trava', 'bi-journal-check', 'Conferência automática pela Resolução CFM nº 2.336/2023'],
            ['rcrm', 'mmed-info', 'bi-info-circle', 'O que se confere em cada conta: número e UF do CRM'],
            ['pub', 'mmed-trava', 'bi-shield-check', 'Travas do produto: o patrocínio nunca aparece como recomendação do médico'],
        ];
        foreach ($avisos as [$chave, $classe, $icone, $trecho]) {
            $aviso = $tela->filter(sprintf('section[data-mmed-secao="%s"] > .mmed-card > .mmed-sc > .%s', $chave, $classe))
                ->reduce(static fn (Crawler $a): bool => str_contains($a->text(), $trecho));
            self::assertCount(1, $aviso, $chave . ': ' . $trecho);
            self::assertCount(1, $aviso->filter(':scope > i.bi.' . $icone), $chave);
        }

        $exclusao = trim($tela->filter('section[data-mmed-secao="contas"] > .mmed-card > .mmed-rod > .mmed-m')->text());
        self::assertSame('A exclusão guarda os dados por 365 dias antes de eliminar.', $exclusao, 'D4: 365 dias, sem "como prevê a LGPD"');

        $recompensas = $tela->filter('section[data-mmed-secao="recomp"] > .mmed-card > .mmed-sc > .mmed-lst > .mmed-li');
        self::assertSame(['Destaque na vitrine', 'Fila prioritária de chamados', 'Identidade visual revisada'], $recompensas->each(static fn (Crawler $l): string => trim($l->filter('b')->text())));
        self::assertSame(['Indicação que virou conta', 'Três indicações aceitas', 'Cinco indicações aceitas'], $recompensas->each(static fn (Crawler $l): string => trim($l->filter(':scope > .mmed-pfc')->text())));
    }

    #[TestDox('Visão geral: 8 indicadores em zero, cada um com a aba de destino; "Crescimento" vazio, sem gráfico; "Precisa da sua atenção" com "Nada pendente."')]
    public function testVisaoGeral(): void
    {
        $tela = $this->abrirCentral(['ROLE_SUPER_ADMIN']);
        $visao = $tela->filter('section[data-mmed-secao="visao"]');

        $esperados = [
            ['MÉDICOS', '0', '0 ativos · 0 em teste · 0 suspensa', 'contas'],
            ['SITES PUBLICADOS', '0', 'em bluejus.com.br', 'contas'],
            ['SECRETÁRIAS', '0', 'usuários sem acesso clínico', 'crm'],
            ['CRMs ÚNICOS', '0', '0 com inscrição secundária', 'crm'],
            ['ATENDIMENTOS', '0', 'registrados pelas contas', 'contas'],
            ['DOCUMENTOS', '0', 'receitas, atestados e relatórios', 'contas'],
            ['ARMAZENAMENTO', '0,0 GB', 'de 0,0 GB liberados', 'planos'],
            ['RECEITA MENSAL', 'R$ 0,00', 'patrocínio · 100% BlueJus · {mes}', 'pub'],
        ];
        $kpis = $visao->filter(':scope > .mmed-kp > div[data-mmed-ir]');
        self::assertCount(8, $kpis);
        foreach ($esperados as $i => [$rotulo, $valor, $linha, $destino]) {
            $kpi = $kpis->eq($i);
            self::assertSame($rotulo, trim($kpi->filter(':scope > small')->text()));
            self::assertSame($valor, self::semNbsp($kpi->filter(':scope > b')->text()), $rotulo);
            // P8b: a linha da receita traz o mês escrito (o mês corrente, que muda com o relógio).
            $linhaVista = trim($kpi->filter(':scope > span')->text());
            if (str_contains($linha, '{mes}')) {
                self::assertMatchesRegularExpression('/^' . preg_quote(str_replace('{mes}', '', $linha), '/') . '\p{L}+ de \d{4}$/u', $linhaVista, $rotulo);
            } else {
                self::assertSame($linha, $linhaVista, $rotulo);
            }
            self::assertSame($destino, $kpi->attr('data-mmed-ir'), $rotulo);
        }

        $crescimento = $visao->filter(':scope > .mmed-card[data-mmed-crescimento]');
        self::assertSame('Crescimento', trim($crescimento->filter('.mmed-tt > h2')->text()));
        self::assertSame('Contas de médicos e atendimentos registrados, mês a mês.', trim($crescimento->filter('.mmed-tt > p')->text()));
        self::assertSame(self::VAZIO, trim($crescimento->filter(':scope > .mmed-vz')->text()));
        self::assertCount(0, $tela->filter('.mmed-page svg'), 'sem gráfico de exemplo');

        $atencao = $visao->filter(':scope > .mmed-card[data-mmed-atencao]');
        self::assertSame('Precisa da sua atenção', trim($atencao->filter('.mmed-tt > h2')->text()));
        self::assertSame('Itens abertos nas contas do Med. Clique para ir direto à seção responsável.', trim($atencao->filter('.mmed-tt > p')->text()));
        $nada = $atencao->filter(':scope > .mmed-sc > .mmed-lst > .mmed-vz');
        self::assertSame('Nada pendente.', trim($nada->text()));
        self::assertCount(1, $nada->filter('i.bi-check2-circle'));

        $fin = $tela->filter('section[data-mmed-secao="fin"] > .mmed-kp > div');
        self::assertSame(['RECEITA DE PATROCÍNIO', 'AJUSTES APROVADOS', 'CUSTO ESTIMADO', 'RESULTADO'], $fin->each(static fn (Crawler $k): string => trim($k->filter('small')->text())));
        self::assertSame(['R$ 0,00', 'R$ 0,00', 'R$ 0,00', 'R$ 0,00'], $fin->each(static fn (Crawler $k): string => self::semNbsp($k->filter('b')->text())));
        self::assertCount(0, $tela->filter('section[data-mmed-secao="fin"] [data-mmed-ir]'), 'os números do Financeiro não levam a outra aba');
    }

    #[TestDox('as ações que dependem dos dados do Med vêm desativadas, com o motivo; busca e campos também; nada de formulário que grave')]
    public function testAcoesDesativadas(): void
    {
        $tela = $this->abrirCentral(['ROLE_MASTER_MED']);

        $acoes = [
            ['contas', 'Nova conta', 'bi-plus-lg'],
            ['contas', 'Exportar CSV', 'bi-filetype-csv'],
            ['notif', 'Novo aviso', 'bi-plus-lg'],
        ];
        foreach ($acoes as [$chave, $rotulo, $icone]) {
            $botao = $tela->filter(sprintf('section[data-mmed-secao="%s"] > .mmed-card > .mmed-rod > button.mmed-b', $chave))
                ->reduce(static fn (Crawler $b): bool => trim($b->text()) === $rotulo);
            self::assertCount(1, $botao, $rotulo);
            self::assertCount(1, $botao->filter('i.bi.' . $icone), $rotulo);
            $this->assertDesativado($botao);
        }

        // "Nova campanha" (P9c) é do disparo do BlueJus: para quem é só Master Med fica desligada com o motivo próprio (coberta em ComercialDoPainelMasterMedTest).
        $nova = $tela->filter('section[data-mmed-secao="com"] > .mmed-card > .mmed-rod > button.mmed-b[data-mmed-nova-campanha]');
        self::assertCount(1, $nova);
        self::assertNotNull($nova->attr('disabled'));

        $filtros = $tela->filter('section[data-mmed-secao="contas"] > .mmed-card > .mmed-bar > button.mmed-b.mmed-b-pq');
        self::assertSame(['Todas', 'Ativas', 'Em teste', 'Suspensas', 'Sites retidos (0)'], $filtros->each(static fn (Crawler $b): string => trim($b->text())));
        $filtros->each(fn (Crawler $b) => $this->assertDesativado($b));
        self::assertSame('0 de 0', trim($tela->filter('section[data-mmed-secao="contas"] > .mmed-card > .mmed-bar > .mmed-m')->text()));

        $buscas = $tela->filter('.mmed-page .mmed-bar > .mmed-bs > input');
        self::assertSame([
            'Buscar por médico, especialidade, cidade, CRM ou endereço do site',
            'Buscar por nome, papel, CRM ou RQE',
            'Buscar na trilha de auditoria',
            'Buscar por assunto, tipo ou médico',
            'Buscar por patrocinador, segmento ou peça',
        ], $buscas->each(static fn (Crawler $i): string => (string) $i->attr('placeholder')));
        $buscas->each(fn (Crawler $i) => $this->assertDesativado($i));

        // A aba Configurações deixou de ser casca (P7b): campos e botão ativos, cobertos em ConfiguracoesMetricasEFinanceiroDoPainelMasterMedTest.
        // A janela "Novo patrocínio" (P8b) é o segundo formulário e seu botão de abrir é ativo, cobertos em PatrocinioDoPainelMasterMedTest.
        self::assertCount(2, $tela->filter('.mmed-page form'), 'só o formulário da aba Configurações e o da janela Novo patrocínio gravam');
        self::assertCount(1, $tela->filter('.mmed-page form:not([data-mmed-pat-form]) button:not([disabled])'), 'o botão de salvar das configurações');
        self::assertCount(1, $tela->filter('.mmed-page [data-mmed-pat-abrir]:not([disabled])'), 'o botão Novo patrocínio da aba é ativo');
        self::assertCount(1, $tela->filter('.mmed-page button:not([disabled]):not([data-mmed-sec]):not([data-mmed-pat-abrir]):not(.mmed-conf-cancelar):not(.mmed-conf-ok)'), 'fora as abas, o Novo patrocínio, as janelas de confirmação (escondidas) e o salvar das configurações, nenhum botão ativo');
    }

    #[TestDox('nenhum dado de demonstração do protótipo (semente) nem texto de protótipo; sem travessão; sem localStorage, prompt ou alert')]
    public function testSemDemonstracao(): void
    {
        $this->abrirCentral(['ROLE_SUPER_ADMIN']);
        $html = (string) $this->client->getResponse()->getContent();

        // "Geovanna" só aparece no rótulo do modelo de fábrica, texto do desenho 21 (aba Configurações).
        $html = str_replace('Modelo de fábrica (site da Dra. Geovanna)', '', $html);
        foreach (['Geovanna', 'Ricardo Teles Monteiro', 'Rede Drogaria Vida', 'Hospital Santa Clara', 'Farlei Assis da Rocha', '12.345', 'med.bluejus.com.br', 'R$ 1.800', 'Luana Freire', 'Resultados garantidos em 30 dias'] as $demonstracao) {
            self::assertStringNotContainsString($demonstracao, $html, $demonstracao);
        }
        $minusculo = mb_strtolower($html);
        foreach (['wireframe', 'ilustrativo', 'em construção'] as $proibido) {
            self::assertStringNotContainsString($proibido, $minusculo, $proibido);
        }

        $casca = (new Crawler($html))->filter('.mmed-page')->outerHtml();
        self::assertStringNotContainsString('—', $casca);
        self::assertStringNotContainsString('–', $casca);

        $js = (string) file_get_contents(static::getContainer()->getParameter('kernel.project_dir') . '/public/js/master/med-painel.js');
        foreach (['localStorage.', 'prompt(', 'alert(', 'confirm(', 'fetch(', 'innerHTML'] as $proibido) {
            self::assertStringNotContainsString($proibido, $js, $proibido);
        }
    }

    #[TestDox('script: só o med-painel.js por arquivo; nenhum script inline executável sem o nonce; a página cabe na CSP do painel')]
    public function testScriptsNaCsp(): void
    {
        $this->abrirCentral(['ROLE_MASTER_MED']);
        $html = (string) $this->client->getResponse()->getContent();
        $csp = (string) $this->client->getResponse()->headers->get('Content-Security-Policy');

        self::assertSame(1, substr_count($html, '/js/master/med-painel.js'));
        self::assertSame([], PaginaContraACsp::violacoes($html, $csp));
        // Script inline só o do layout, com o nonce; os blocos JSON do catálogo (type="application/json") não executam.
        preg_match_all('/<script(?![^>]*\bsrc=)(?![^>]*\bnonce=)(?![^>]*type="application\/json")[^>]*>/i', $html, $soltos);
        self::assertSame([], $soltos[0], 'script inline sem nonce');
        $casca = (new Crawler($html))->filter('.mmed-page');
        self::assertCount(0, $casca->filter('script'), 'nenhum script dentro da casca');
        self::assertSame(0, preg_match('/\son[a-z]+="/i', $casca->outerHtml()), 'nenhum handler on* na casca');
    }

    /** @return iterable<string, array{list<string>}> */
    public static function quemAdministraOMed(): iterable
    {
        yield 'Master do BlueJus' => [['ROLE_SUPER_ADMIN']];
        yield 'Master Med' => [['ROLE_MASTER_MED']];
    }

    /** @param list<string> $papeis */
    #[DataProvider('quemAdministraOMed')]
    #[TestDox('menu de cima: sem o item "Master Med" para $_dataName, no perfil e na central (pedido do dono, 08/12/2026)')]
    public function testMenuDeCimaSemOItem(array $papeis): void
    {
        $this->entrarComo($papeis);

        foreach (['/perfil', '/master/med'] as $endereco) {
            $tela = $this->client->request('GET', $endereco);

            self::assertResponseIsSuccessful();
            self::assertCount(0, $tela->filter('.navtop-subnav [data-master-med]'), $endereco);
            self::assertCount(0, $tela->filter('.navtop-subnav a[href="/master/med"]'), $endereco);
        }
    }

    #[TestDox('menu de cima: usuário comum não recebe o item "Master Med" nem o link da central')]
    public function testUsuarioComumSemItemNoMenu(): void
    {
        $this->entrarComo(['ROLE_USER']);

        $this->client->request('GET', '/perfil');

        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('href="/master/med"', $html);
        self::assertStringNotContainsString('data-master-med', $html);
    }

    #[TestDox('painel /master: botão "Master Med" no cabeçalho, no padrão dos botões dali, abre a central em outra aba')]
    public function testEntradaPeloPainelDoMaster(): void
    {
        $this->entrarComo(['ROLE_SUPER_ADMIN']);

        $tela = $this->client->request('GET', '/master');

        self::assertResponseIsSuccessful();
        $link = $tela->filter('#master-painel > .mp-topo > a.mp-btn-voltar[data-mp-master-med]');
        self::assertCount(1, $link);
        self::assertSame('/master/med', $link->attr('href'));
        self::assertSame('_blank', $link->attr('target'));
        self::assertSame('noopener', $link->attr('rel'));
        self::assertSame('Master Med', trim($link->text()));
        self::assertCount(1, $link->filter('i.bi-heart-pulse'));
    }

    private function assertDesativado(Crawler $no): void
    {
        self::assertNotNull($no->attr('disabled'), 'disabled');
        self::assertSame('true', $no->attr('aria-disabled'));
        self::assertSame(self::AGUARDANDO, $no->attr('title'));
        self::assertSame('mmed-aguardando-motivo', $no->attr('aria-describedby'), 'o motivo chega a quem não usa o mouse');
    }

    private static function semNbsp(string $texto): string
    {
        return trim(str_replace(["\u{00A0}", "\u{202F}"], ' ', $texto));
    }

    /** @param list<string> $papeis */
    private function abrirCentral(array $papeis): Crawler
    {
        $this->entrarComo($papeis);
        $tela = $this->client->request('GET', '/master/med');
        self::assertResponseIsSuccessful();

        return $tela;
    }

    /** @param list<string> $papeis */
    private function entrarComo(array $papeis): User
    {
        $user = $this->usuario($papeis);
        $vinculo = new UserTenant($user, $this->tenant);
        $vinculo->setTenantRole($this->perfilSecundario);
        $this->em->persist($vinculo);
        $this->em->flush();

        $this->logarComTenant($this->client, $user, $this->tenant);

        return $user;
    }

    /** @param list<string> $papeis */
    private function usuario(array $papeis): User
    {
        $user = new User();
        $user->setEmail(uniqid('casca_med_') . '@test.com');
        $user->setFullName('Usuário Casca Med');
        $user->setRoles($papeis);
        $user->setIsActive(true);
        $user->setPassword('x');
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}
