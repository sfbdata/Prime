<?php

declare(strict_types=1);

namespace App\Tests\Master\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Master\Controller\AcoesDoPainelMasterMedController;
use App\Master\Controller\PainelMasterMedController;
use App\MasterMed\DTO\RetratoDaConta;
use App\MasterMed\Entity\MedChamado;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedIndicacao;
use App\MasterMed\Enum\ModalidadeDoAtendimento;
use App\MasterMed\Enum\SituacaoDaAgenda;
use App\MasterMed\Enum\SituacaoDaConta;
use App\MasterMed\Enum\SituacaoDaIndicacao;
use App\MasterMed\Enum\SituacaoDoChamado;
use App\MasterMed\Enum\SituacaoDoSite;
use App\MasterMed\Enum\TipoDoChamado;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * P8a: as abas Chamados e orçamentos (desenho 21, V.sd L481-494, grade .gsd) e Indicações (V.ind L471-479, grade .gh), o
 * alerta A4 da Visão geral (L332), "Ajustes aprovados" do Financeiro e o POST que pede ao Med orçar ou concluir.
 * Arranjo por filho direto; datas sempre relativas a agora.
 */
#[CoversClass(PainelMasterMedController::class)]
#[CoversClass(AcoesDoPainelMasterMedController::class)]
final class ChamadosEIndicacoesDoPainelMasterMedTest extends JusPrimeWebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private \DateTimeImmutable $agora;
    private int $proximoId = 900;

    /** @var array<string, mixed> */
    private array $ambienteAntes = [];

    protected function setUp(): void
    {
        $this->agora = new \DateTimeImmutable();
        $this->ambienteAntes = ['_SERVER' => $_SERVER['MED_API_URL'] ?? null, '_ENV' => $_ENV['MED_API_URL'] ?? null];
    }

    protected function tearDown(): void
    {
        foreach (['_SERVER' => &$_SERVER, '_ENV' => &$_ENV] as $nome => &$tabela) {
            if ($this->ambienteAntes[$nome] === null) {
                unset($tabela['MED_API_URL']);
            } else {
                $tabela['MED_API_URL'] = $this->ambienteAntes[$nome];
            }
        }
        parent::tearDown();
    }

    /** @param list<string> $papeis */
    private function iniciar(bool $medConectado = true, array $papeis = ['ROLE_MASTER_MED']): void
    {
        static::ensureKernelShutdown();
        $_SERVER['MED_API_URL'] = $_ENV['MED_API_URL'] = $medConectado ? 'http://127.0.0.1:9' : '';
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $tenant = new Tenant();
        $tenant->setName('Escritório Chamados Med ' . uniqid());
        $this->em->persist($tenant);
        $perfil = new TenantRole();
        $perfil->setTenant($tenant);
        $perfil->setName('Advogado (a)');
        $perfil->setIsSystem(false);
        $this->em->persist($perfil);
        $user = new User();
        $user->setEmail(uniqid('chamados_med_') . '@test.com');
        $user->setFullName('Master Med Teste');
        $user->setRoles($papeis);
        $user->setIsActive(true);
        $user->setPassword('x');
        $this->em->persist($user);
        $vinculo = new UserTenant($user, $tenant);
        $vinculo->setTenantRole($perfil);
        $this->em->persist($vinculo);
        $this->em->flush();
        $this->logarComTenant($this->client, $user, $tenant);
    }

    private function conta(string $nome, SituacaoDaConta $situacao = SituacaoDaConta::Ativa): MedConta
    {
        $id = ++$this->proximoId;
        $conta = MedConta::doRetrato(new RetratoDaConta($id, $nome, 'Cardiologia', 'Brasília', 'DF', ModalidadeDoAtendimento::AsDuas, SituacaoDaAgenda::Aberta, 'medico' . $id . '.bluejus.com.br', SituacaoDoSite::Publicado, [], $situacao, 100, new \DateTimeImmutable('2026-10-10'), null), $this->agora, $this->agora);
        $this->em->persist($conta);
        $this->em->flush();

        return $conta;
    }

    private function chamado(MedConta $conta, string $assunto, TipoDoChamado $tipo = TipoDoChamado::AjustePersonalizado, SituacaoDoChamado $situacao = SituacaoDoChamado::AguardandoOrcamento, string $abertoEm = '-2 days', ?int $minutos = null, ?int $valorDaHora = null, ?\DateTimeImmutable $aprovadoEm = null): MedChamado
    {
        $chamado = new MedChamado($conta, ++$this->proximoId, $tipo, $assunto, $this->agora->modify($abertoEm), $situacao, $this->agora, $this->agora, $this->agora, $minutos, $valorDaHora, $aprovadoEm);
        $this->em->persist($chamado);
        $this->em->flush();

        return $chamado;
    }

    private function abrir(): Crawler
    {
        $tela = $this->client->request('GET', '/master/med');
        self::assertResponseIsSuccessful();

        return $tela;
    }

    private static function limpo(string $texto): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace(["\u{00A0}", "\u{202F}"], ' ', $texto)));
    }

    private function totalDeOrdens(): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM med_ordem');
    }

    private static function mesCorrenteEscrito(): string
    {
        $meses = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

        return $meses[(int) date('n') - 1] . ' de ' . date('Y');
    }

    #[TestDox('Chamados: grade .gsd com 6 colunas do desenho, uma linha por chamado não concluído de conta viva, do mais novo ao mais antigo; contador na aba; sem coluna de situação')]
    public function testGradeDeChamados(): void
    {
        $this->iniciar();
        $ana = $this->conta('Ana Lima');
        $morta = $this->conta('Zeca Excluído', SituacaoDaConta::ExcluidaEmQuarentena);
        $this->chamado($ana, 'Antigo', abertoEm: '-5 days');
        $this->chamado($ana, 'Recente', TipoDoChamado::Duvida, SituacaoDoChamado::EmAnalise, '-1 days');
        $this->chamado($ana, 'Já concluído', situacao: SituacaoDoChamado::Concluido);
        $this->chamado($morta, 'De conta excluída');

        $tela = $this->abrir();

        $cartao = $tela->filter('section[data-mmed-secao="sd"] > .mmed-card');
        self::assertSame(['CHAMADO', 'TIPO', 'ABERTURA', 'ESFORÇO', 'VALOR', ''], $cartao->filter(':scope > .mmed-th.mmed-gsd > span')->each(fn (Crawler $c): string => trim($c->text())));
        $linhas = $cartao->filter(':scope > .mmed-tr.mmed-gsd');
        self::assertSame(['Recente', 'Antigo'], $linhas->each(fn (Crawler $l): string => trim($l->filter(':scope > span:nth-child(1) > b')->text())));
        self::assertSame('2', trim($tela->filter('#mmed-aba-sd > .mmed-qt')->text()));
        self::assertCount(1, $cartao->filter('[data-mmed-vazio-filtro]'));
    }

    #[TestDox('Chamados: esforço e valor do orçamento (minutos x valor da hora) ou "A avaliar" e "-"; tipo legível; ações por estado')]
    public function testEsforcoValorEAcoes(): void
    {
        $this->iniciar();
        $ana = $this->conta('Ana Lima');
        $this->chamado($ana, 'Com orçamento', situacao: SituacaoDoChamado::OrcamentoEnviado, minutos: 270, valorDaHora: 18000);
        $this->chamado($ana, 'Sem orçamento');
        $this->chamado($ana, 'Só dúvida', TipoDoChamado::Duvida, SituacaoDoChamado::EmAnalise);

        $linhas = $this->abrir()->filter('section[data-mmed-secao="sd"] > .mmed-card > .mmed-tr.mmed-gsd');

        $por = [];
        foreach ($linhas as $no) {
            $linha = new Crawler($no);
            $por[trim($linha->filter(':scope > span:nth-child(1) > b')->text())] = $linha;
        }
        $com = $por['Com orçamento'];
        self::assertStringContainsString('4,5', self::limpo($com->filter(':scope > span:nth-child(4)')->text()));
        self::assertStringContainsString('R$ 810,00', self::limpo($com->filter(':scope > span:nth-child(5)')->text()));
        self::assertStringContainsString('R$ 180,00', self::limpo($com->filter(':scope > span:nth-child(4)')->text()));
        self::assertCount(1, $com->filter(':scope > span:nth-child(6) > .mmed-ac > form[data-mmed-orcamento]'), 'orçar só em ajuste personalizado');
        self::assertSame(['4,5', '180,00'], [$com->filter('form[data-mmed-orcamento]')->attr('data-mmed-orc-horas'), $com->filter('form[data-mmed-orcamento]')->attr('data-mmed-orc-valor')], 'a janela abre com o orçamento que já existe');
        self::assertSame('Sem orçamento', trim($por['Sem orçamento']->filter(':scope > span:nth-child(1) > b')->text()));
        self::assertStringContainsString('a avaliar', self::limpo($por['Sem orçamento']->filter(':scope > span:nth-child(4)')->text()));
        self::assertSame('-', trim($por['Sem orçamento']->filter(':scope > span:nth-child(5)')->text()));
        self::assertSame('4', $por['Sem orçamento']->filter('form[data-mmed-orcamento]')->attr('data-mmed-orc-horas'), 'sem orçamento a janela sugere 4 h');
        self::assertSame('180,00', $por['Sem orçamento']->filter('form[data-mmed-orcamento]')->attr('data-mmed-orc-valor'));
        $duvida = $por['Só dúvida'];
        self::assertCount(0, $duvida->filter('form[data-mmed-orcamento]'), 'dúvida não tem orçamento');
        self::assertCount(1, $duvida->filter(':scope > span:nth-child(6) > .mmed-ac > form[data-mmed-confirmar]'), 'concluir sempre pede a janela');
    }

    #[TestDox('Chamados: o assunto, que vem do Med, é escapado (nada de HTML ou script na tela)')]
    public function testAssuntoEscapado(): void
    {
        $this->iniciar();
        $this->chamado($this->conta('Ana Lima'), '<img src=x onerror=alert(1)>');

        $tela = $this->abrir();

        self::assertCount(0, $tela->filter('img[onerror]'));
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $this->client->getResponse()->getContent() ?: '');
    }

    #[TestDox('Med desconectado: ações desligadas e aviso na aba')]
    public function testMedDesconectado(): void
    {
        $this->iniciar(false);
        $this->chamado($this->conta('Ana Lima'), 'Trocar a foto');

        $tela = $this->abrir();

        $acoes = $tela->filter('section[data-mmed-secao="sd"] .mmed-tr.mmed-gsd .mmed-ac');
        self::assertCount(0, $acoes->filter('form'), 'sem o Med nenhuma ação envia');
        self::assertStringContainsString('O Med ainda não está conectado.', $tela->filter('section[data-mmed-secao="sd"]')->text(), 'aviso na aba');
    }

    #[TestDox('Alerta A4: chamado aguardando orçamento ou com orçamento enviado aparece na Visão geral depois dos outros alertas; dúvida respondida não')]
    public function testAlertaA4(): void
    {
        $this->iniciar();
        $ana = $this->conta('Ana Lima');
        self::assertCount(0, $this->abrir()->filter('[data-mmed-alerta="a4"]'));

        $this->chamado($ana, 'Trocar a foto');
        $this->chamado($ana, 'Já respondida', TipoDoChamado::Duvida, SituacaoDoChamado::Respondido);

        $alertas = $this->abrir()->filter('[data-mmed-alerta="a4"]');
        self::assertCount(1, $alertas);
        self::assertStringContainsString('Trocar a foto', $alertas->text());
        self::assertStringContainsString('Ana Lima', $alertas->text());
        self::assertSame('sd', $alertas->attr('data-mmed-ir'));
    }

    #[TestDox('Financeiro: ajustes aprovados somam os orçamentos aceitos no mês corrente (e só neles), com o mês escrito; resultado desconta o custo')]
    public function testAjustesDoMes(): void
    {
        $this->iniciar();
        $ana = $this->conta('Ana Lima');
        $this->chamado($ana, 'Aceito agora', situacao: SituacaoDoChamado::Concluido, minutos: 120, valorDaHora: 18000, aprovadoEm: $this->agora);
        $this->chamado($ana, 'Aceito mês passado', situacao: SituacaoDoChamado::Concluido, minutos: 600, valorDaHora: 18000, aprovadoEm: $this->agora->modify('first day of this month')->modify('-1 day'));
        $this->chamado($ana, 'Sem aceite', situacao: SituacaoDoChamado::OrcamentoEnviado, minutos: 60, valorDaHora: 18000);

        $tela = $this->abrir();

        self::assertSame('R$ 360,00', self::limpo($tela->filter('section[data-mmed-secao="fin"] > .mmed-kp > [data-mmed-kpi="fin-ajustes"] > b')->text()));
        self::assertStringContainsString(self::mesCorrenteEscrito(), $tela->filter('section[data-mmed-secao="fin"] > .mmed-kp > [data-mmed-kpi="fin-ajustes"] > span')->text());
        self::assertStringContainsString('R$ 360,00', self::limpo($tela->filter('section[data-mmed-secao="fin"] > .mmed-card')->text()));
    }

    #[TestDox('Financeiro: o aceite da meia-noite do dia 1 entra no mês; o do último segundo do mês anterior e o da meia-noite do mês seguinte não')]
    public function testAjustesNaViradaDoMes(): void
    {
        $this->iniciar();
        $ana = $this->conta('Ana Lima');
        $diaUm = $this->agora->modify('first day of this month')->setTime(0, 0);
        foreach (['Dia 1' => [$diaUm, 60], 'Véspera' => [$diaUm->modify('-1 second'), 600], 'Mês seguinte' => [$diaUm->modify('+1 month'), 6000]] as $assunto => [$aceite, $minutos]) {
            $this->chamado($ana, $assunto, situacao: SituacaoDoChamado::Concluido, minutos: $minutos, valorDaHora: 10000, aprovadoEm: $aceite);
        }

        self::assertSame('R$ 100,00', self::limpo($this->abrir()->filter('section[data-mmed-secao="fin"] > .mmed-kp > [data-mmed-kpi="fin-ajustes"] > b')->text()));
    }

    #[TestDox('Indicações: grade .gh com as 6 colunas do desenho; prêmio só para conta criada; sem indicação, a casca')]
    public function testIndicacoes(): void
    {
        $this->iniciar();
        $tela = $this->abrir();
        self::assertCount(0, $tela->filter('section[data-mmed-secao="ind"] .mmed-tr'));
        self::assertCount(1, $tela->filter('section[data-mmed-secao="ind"] .mmed-vz'));

        $ana = $this->conta('Ana Lima');
        $this->em->persist(new MedIndicacao($ana, ++$this->proximoId, '<b>Fulano</b>', $this->agora->modify('-3 days'), SituacaoDaIndicacao::ConviteEnviado, $this->agora, $this->agora, $this->agora));
        $this->em->persist(new MedIndicacao($ana, ++$this->proximoId, 'Beltrana', $this->agora->modify('-1 days'), SituacaoDaIndicacao::ContaCriada, $this->agora, $this->agora, $this->agora));
        $this->em->flush();

        $tela = $this->abrir();

        $cartao = $tela->filter('section[data-mmed-secao="ind"] > .mmed-card');
        self::assertSame(['QUEM INDICOU', 'INDICADO', 'DATA', 'PRÊMIO', '', 'SITUAÇÃO'], $cartao->filter(':scope > .mmed-th.mmed-gh > span')->each(fn (Crawler $c): string => trim($c->text())));
        $linhas = $cartao->filter(':scope > .mmed-tr.mmed-gh');
        self::assertCount(2, $linhas);
        self::assertSame('Beltrana', trim($linhas->eq(0)->filter(':scope > span:nth-child(2) > b')->text()), 'a mais nova primeiro');
        self::assertStringContainsString('Destaque na vitrine', $linhas->eq(0)->filter(':scope > span:nth-child(4)')->text());
        self::assertSame('-', trim($linhas->eq(1)->filter(':scope > span:nth-child(4)')->text()));
        self::assertSame('<b>Fulano</b>', trim($linhas->eq(1)->filter(':scope > span:nth-child(2) > b')->text()), 'o nome do indicado é texto, não HTML');
        self::assertCount(0, $tela->filter('#mmed-aba-ind > .mmed-qt'), 'o desenho não tem contador na aba');
    }

    #[TestDox('Orçar: POST com o token do HTML grava uma ordem ligada ao chamado, 303 para #sec=sd, toast; o chamado não muda; horas ruins recusam sem ordem')]
    public function testOrcarFluxo(): void
    {
        $this->iniciar();
        $chamado = $this->chamado($this->conta('Ana Lima'), 'Trocar a foto');
        $form = $this->abrir()->filter('section[data-mmed-secao="sd"] form[data-mmed-orcamento]')->eq(0);
        self::assertSame('/master/med/chamados/' . $chamado->getIdNoMed() . '/orcar', $form->attr('action'));
        $token = $form->filter('input[name="_token"]')->attr('value');

        $this->client->request('POST', (string) $form->attr('action'), ['_token' => $token, 'horas' => '', 'valor' => '']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(0, $this->totalDeOrdens());
        self::assertStringContainsString('Informe as horas', $this->abrir()->filter('.mmed-toast.mmed-toast-erro')->text());

        $this->client->request('POST', (string) $form->attr('action'), ['_token' => $token, 'horas' => '4,5', 'valor' => '180,00']);

        self::assertResponseStatusCodeSame(303);
        self::assertSame('/master/med#sec=sd', $this->client->getResponse()->headers->get('Location'));
        self::assertSame(1, $this->totalDeOrdens());
        $tela = $this->abrir();
        self::assertStringContainsString('Orçamento enviado ao Med', $tela->filter('.mmed-toast.mmed-toast-ok')->text());
        self::assertSame(SituacaoDoChamado::AguardandoOrcamento, $this->em->find(MedChamado::class, $chamado->getId())?->getSituacao());
        $linha = $tela->filter('[data-mmed-chamado="' . $chamado->getIdNoMed() . '"]');
        self::assertSame('aguardando', $linha->filter('[data-mmed-pedido]')->attr('data-mmed-pedido'));
        self::assertCount(0, $linha->filter('.mmed-ac form'), 'com pedido aguardando as ações do chamado se desligam');
    }

    #[TestDox('Concluir: sem confirmada=1 recusa; guarda por papel (comum 403), CSRF errado recusa, GET é 405, ação inventada é 404')]
    public function testConcluirEGuardas(): void
    {
        $this->iniciar();
        $chamado = $this->chamado($this->conta('Ana Lima'), 'Trocar a foto');
        $caminho = '/master/med/chamados/' . $chamado->getIdNoMed();
        $token = (string) $this->abrir()->filter('section[data-mmed-secao="sd"] form[data-mmed-confirmar] input[name="_token"]')->attr('value');

        $this->client->request('GET', $caminho . '/concluir');
        self::assertResponseStatusCodeSame(405);
        $this->client->request('POST', $caminho . '/apagar', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', $caminho . '/concluir', ['_token' => 'forjado', 'confirmada' => '1']);
        self::assertSame(0, $this->totalDeOrdens(), 'CSRF errado');
        $this->client->request('POST', $caminho . '/concluir', ['_token' => $token]);
        self::assertSame(0, $this->totalDeOrdens(), 'sem a confirmação da janela');
        $this->client->request('POST', $caminho . '/concluir', ['_token' => $token, 'confirmada' => '1']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(1, $this->totalDeOrdens());

        $this->iniciar(true, ['ROLE_USER']);
        $this->client->request('POST', $caminho . '/concluir', ['_token' => 'x', 'confirmada' => '1']);
        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('Sem N+1: mais chamados e indicações não mudam o número de consultas da página')]
    public function testSemConsultaPorLinha(): void
    {
        $this->iniciar();
        $ana = $this->conta('Ana Lima');
        $this->chamado($ana, 'Um');
        $this->abrir();
        $antes = $this->contarConsultas();

        for ($i = 0; $i < 4; ++$i) {
            $conta = $this->conta('Extra ' . $i);
            $this->chamado($conta, 'Extra ' . $i, situacao: SituacaoDoChamado::OrcamentoEnviado, minutos: 60, valorDaHora: 1000, aprovadoEm: $this->agora);
            $this->em->persist(new MedIndicacao($conta, ++$this->proximoId, 'Indicado ' . $i, $this->agora, SituacaoDaIndicacao::ContaCriada, $this->agora, $this->agora, $this->agora));
        }
        $this->em->flush();

        self::assertSame($antes, $this->contarConsultas());
    }

    #[TestDox('Sem travessão (— ou –) em nenhum texto novo da tela com chamados e indicações')]
    public function testSemTravessao(): void
    {
        $this->iniciar();
        $ana = $this->conta('Ana Lima');
        $this->chamado($ana, 'Trocar a foto');
        $this->em->persist(new MedIndicacao($ana, ++$this->proximoId, 'Fulano', $this->agora, SituacaoDaIndicacao::ContaCriada, $this->agora, $this->agora, $this->agora));
        $this->em->flush();

        $this->abrir();

        self::assertDoesNotMatchRegularExpression('/[\x{2013}\x{2014}]/u', (string) $this->client->getResponse()->getContent());
    }

    private function contarConsultas(): int
    {
        $this->em->clear();
        $this->client->enableProfiler();
        $this->client->request('GET', '/master/med');
        self::assertResponseIsSuccessful();
        $perfil = $this->client->getProfile();
        self::assertNotFalse($perfil);
        $db = $perfil->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $db);

        return $db->getQueryCount();
    }
}
