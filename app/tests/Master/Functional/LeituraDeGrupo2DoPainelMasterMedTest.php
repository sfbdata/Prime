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
use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Enum\EstadoDaOrdem;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * P7a: as abas Planos e armazenamento, Financeiro, Desempenho dos sites e Segurança e auditoria com dado do espelho
 * (desenho 21, V.planos L387, V.fin L401, V.desemp L421, V.audit L433). A casca sem dado continua coberta por
 * `CascaDoMasterMedTest`. Arranjo por filho direto, textos e selos do desenho.
 */
#[CoversClass(PainelMasterMedController::class)]
final class LeituraDeGrupo2DoPainelMasterMedTest extends JusPrimeWebTestCase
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

    private function conta(string $nome, SituacaoDaConta $situacao = SituacaoDaConta::Ativa, ?int $limite = null, ?int $limiteDeUsuarios = null, string $criadaEm = '2026-10-10'): MedConta
    {
        $id = ++$this->proximoId;
        $conta = MedConta::doRetrato(new RetratoDaConta(
            $id,
            $nome,
            'Cardiologia',
            'Brasília',
            'DF',
            ModalidadeDoAtendimento::AsDuas,
            SituacaoDaAgenda::Aberta,
            'medico' . $id . '.bluejus.com.br',
            SituacaoDoSite::Publicado,
            [],
            $situacao,
            100,
            new \DateTimeImmutable($criadaEm),
            null,
        ), $this->agora, $this->agora);
        $conta->definirLimites($limite, $limiteDeUsuarios, $this->agora);
        $this->em->persist($conta);

        return $conta;
    }

    private function usuario(MedConta $conta, string $nome, PapelDoUsuario $papel = PapelDoUsuario::Titular, SituacaoDoUsuario $situacao = SituacaoDoUsuario::Ativo): void
    {
        $this->em->persist(new MedUsuario($conta, ++$this->proximoId, $nome, $papel, $situacao, $this->agora, $this->agora, $this->agora));
    }

    /** Ana (1,5 GB de 2 GB, 2 de 3 usuários), Caio (sem limite) e Dora suspensa (acima do limite); Zeca excluído fica fora. */
    private function cenario(): void
    {
        $ana = $this->conta('Ana Lima', SituacaoDaConta::Ativa, 2 * 1073741824, 3);
        $this->em->persist(new MedInscricao($ana, 'DF', '1234', TipoDaInscricao::Principal, $this->agora, $this->agora, $this->agora, rqe: '55', especialidade: 'Cardiologia'));
        $this->usuario($ana, 'Ana Lima');
        $this->usuario($ana, 'Bia Secretaria', PapelDoUsuario::Secretaria);
        $this->usuario($ana, 'Inativa', PapelDoUsuario::Secretaria, SituacaoDoUsuario::Inativo);
        $this->em->persist(new MedConsumoDoMes($ana, '2026-12', $this->agora, $this->agora, $this->agora, 12, 3, 1_610_612_736));

        $caio = $this->conta('Caio Prado', SituacaoDaConta::EmTeste);
        $this->usuario($caio, 'Caio Prado');
        $this->em->persist(new MedConsumoDoMes($caio, '2026-12', $this->agora, $this->agora, $this->agora, 1, 1, 536_870_912));

        $dora = $this->conta('Dora Suspensa', SituacaoDaConta::Suspensa, 1073741824);
        $this->em->persist(new MedConsumoDoMes($dora, '2026-12', $this->agora, $this->agora, $this->agora, 1, 1, 3_221_225_472));

        $this->conta('Zeca Excluido', SituacaoDaConta::ExcluidaEmQuarentena);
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

    /** Texto de cada célula (filho direto da linha), com os blocos de dentro separados por espaço, uma lista por linha. */
    private static function celulas(Crawler $linhas): array
    {
        return $linhas->each(fn (Crawler $l): array => $l->filter(':scope > span')->each(fn (Crawler $c): string => $c->children()->count() === 0 ? self::semNbsp($c->text()) : self::semNbsp(implode(' ', $c->children()->each(fn (Crawler $f): string => $f->text())))));
    }

    #[TestDox('Planos: uma linha por conta viva com as 6 células do desenho; armazenamento "usado de limite" e barra com o percentual; usuários ativos e "de N liberados"')]
    public function testPlanos(): void
    {
        $this->cenario();
        $cartao = $this->abrir()->filter('section[data-mmed-secao="planos"] > .mmed-card');

        self::assertCount(1, $cartao->filter(':scope > .mmed-th.mmed-gh'));
        self::assertSame(['MÉDICO', 'ARMAZENAMENTO', 'USUÁRIOS', 'MODALIDADE', 'AGENDA', ''], $cartao->filter(':scope > .mmed-th.mmed-gh > span')->each(fn (Crawler $c): string => trim($c->text())));
        self::assertCount(1, $cartao->filter(':scope > .mmed-sc > .mmed-trava'), 'o aviso da telemedicina continua');
        $linhas = $cartao->filter(':scope > .mmed-tr.mmed-gh');
        self::assertCount(3, $linhas);
        self::assertCount(0, $cartao->filter(':scope > .mmed-vz'), 'com conta, sem o estado vazio');
        self::assertStringNotContainsString('Zeca', $cartao->text());
        self::assertSame(['', ' mmed-par', ''], $linhas->each(fn (Crawler $l): string => str_contains((string) $l->attr('class'), 'mmed-par') ? ' mmed-par' : ''), 'zebra');

        $ana = $linhas->eq(0);
        self::assertSame(6, $ana->filter(':scope > span')->count());
        self::assertSame('Ana Lima', trim($ana->filter(':scope > span:nth-child(1) .mmed-nm-txt > b')->text()));
        self::assertSame('1,5 GB de 2,0 GB', self::semNbsp($ana->filter(':scope > span:nth-child(2) > span:first-child')->text()));
        self::assertSame('1,5 GB', self::semNbsp($ana->filter(':scope > span:nth-child(2) > span:first-child > b')->text()));
        $barra = $ana->filter(':scope > span:nth-child(2) > .mmed-bq');
        self::assertSame('75%', trim($barra->filter(':scope > .mmed-sub')->text()));
        self::assertStringContainsString('width:75%', (string) $barra->filter(':scope > .mmed-tl > i')->attr('style'));
        self::assertSame('2', trim($ana->filter(':scope > span:nth-child(3) > b')->text()), 'a secretária inativa não conta');
        self::assertSame('de 3 liberados', trim($ana->filter(':scope > span:nth-child(3) > .mmed-sub')->text()));
        self::assertSame('Presencial e telemedicina', trim($ana->filter(':scope > span:nth-child(4) > .mmed-pfc')->text()));
        self::assertSame('Agenda aberta', trim($ana->filter(':scope > span:nth-child(5) > .mmed-pfc')->text()));
        self::assertCount(1, $ana->filter(':scope > span:nth-child(5) > .mmed-pfc > i.bi-calendar-week'));
        self::assertSame('Armazenamento', $ana->filter(':scope > span:nth-child(2)')->attr('data-r'));

        $caio = $linhas->eq(1);
        self::assertSame('0,5 GB', self::semNbsp($caio->filter(':scope > span:nth-child(2) > span:first-child > b')->text()));
        self::assertSame('sem limite informado', trim($caio->filter(':scope > span:nth-child(2) > .mmed-sub')->text()));
        self::assertCount(0, $caio->filter('.mmed-bq'), 'sem limite não há barra');
        self::assertCount(0, $caio->filter(':scope > span:nth-child(3) > .mmed-sub'), 'sem limite de usuários, sem "de N liberados"');

        $dora = $linhas->eq(2);
        self::assertSame('100%', trim($dora->filter('.mmed-bq > .mmed-sub')->text()), 'acima do limite a barra para em 100');
        self::assertStringContainsString('width:100%', (string) $dora->filter('.mmed-bq .mmed-tl > i')->attr('style'));
    }

    #[TestDox('Planos: "Ajustar limite de armazenamento" visível e desligada, com o motivo no title')]
    public function testPlanosAcaoDesligada(): void
    {
        $this->cenario();
        $linhas = $this->abrir()->filter('section[data-mmed-secao="planos"] > .mmed-card > .mmed-tr.mmed-gh');

        foreach ($linhas as $i => $_) {
            $botao = $linhas->eq($i)->filter(':scope > span:nth-child(6) > .mmed-ac > button.mmed-ic');
            self::assertCount(1, $botao);
            self::assertNotNull($botao->attr('disabled'));
            self::assertSame('true', $botao->attr('aria-disabled'));
            self::assertSame('O Med ainda não aceita mudar o limite de armazenamento por aqui.', $botao->attr('title'));
            self::assertSame('Ajustar limite de armazenamento', $botao->attr('aria-label'));
            self::assertCount(1, $botao->filter('i.bi-sliders'));
        }
    }

    #[TestDox('Planos: modalidade e agenda nulas aparecem como "não informado"')]
    public function testPlanosNaoInformado(): void
    {
        $conta = $this->conta('Sem Dados');
        $this->em->flush();
        $this->em->getConnection()->executeStatement('UPDATE med_conta SET modalidade = NULL, agenda = NULL WHERE id = :id', ['id' => $conta->getId()]);
        $this->em->clear();

        $linha = $this->abrir()->filter('section[data-mmed-secao="planos"] > .mmed-card > .mmed-tr.mmed-gh')->eq(0);

        self::assertSame('não informado', trim($linha->filter(':scope > span:nth-child(4) > .mmed-m')->text()));
        self::assertSame('não informado', trim($linha->filter(':scope > span:nth-child(5) > .mmed-m')->text()));
    }

    private static function mesCorrenteEscrito(): string
    {
        $meses = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

        return $meses[(int) date('n') - 1] . ' de ' . date('Y');
    }

    #[TestDox('Financeiro: os 4 números ficam em zero; por conta, mensalidade R$ 0,00, custo "-" (sem fonte) e ajustes R$ 0,00 com o mês, consumo e selo')]
    public function testFinanceiro(): void
    {
        $this->cenario();
        $secao = $this->abrir()->filter('section[data-mmed-secao="fin"]');

        self::assertSame(['R$ 0,00', 'R$ 0,00', 'R$ 0,00', 'R$ 0,00'], $secao->filter(':scope > .mmed-kp > div[data-mmed-kpi] > b')->each(fn (Crawler $b): string => self::semNbsp($b->text())));
        $cartao = $secao->filter(':scope > .mmed-card');
        self::assertSame(['MÉDICO', 'MENSALIDADE', 'CUSTO', 'AJUSTES', 'CONSUMO', 'SITUAÇÃO'], $cartao->filter(':scope > .mmed-th.mmed-gh > span')->each(fn (Crawler $c): string => trim($c->text())));
        $linhas = $cartao->filter(':scope > .mmed-tr.mmed-gh');
        self::assertCount(3, $linhas);

        $celulas = self::celulas($linhas);
        self::assertSame(['R$ 0,00 plano gratuito', '- servidor e hospedagem', 'R$ 0,00 ajustes aprovados em ' . self::mesCorrenteEscrito(), '1,5 GB', 'Em operação'], \array_slice($celulas[0], 1));
        self::assertSame('Em operação', $celulas[1][5]);
        self::assertSame(['R$ 0,00 plano gratuito', '- servidor e hospedagem', 'R$ 0,00 ajustes aprovados em ' . self::mesCorrenteEscrito(), '3,0 GB', 'Sem custo'], \array_slice($celulas[2], 1));
        self::assertCount(1, $linhas->eq(2)->filter(':scope > span:nth-child(6) > .mmed-et.mmed-et-ci'));
        self::assertCount(1, $linhas->eq(0)->filter(':scope > span:nth-child(6) > .mmed-et.mmed-et-ok'));
        self::assertCount(1, $linhas->eq(0)->filter(':scope > span:nth-child(5) > .mmed-pfc'));
        self::assertStringNotContainsString('R$', $linhas->eq(0)->filter(':scope > span:nth-child(3)')->text(), 'sem fonte, o custo é "-"');
    }

    #[TestDox('Desempenho: suspensa "fora do ar" e selo Suspensa; as demais "-" nas três medidas e "Sem medição"; nunca Saudável nem Observar')]
    public function testDesempenho(): void
    {
        $this->cenario();
        $cartao = $this->abrir()->filter('section[data-mmed-secao="desemp"] > .mmed-card');

        self::assertSame(['MÉDICO', 'DISPONIBILIDADE', 'CARREGAMENTO', 'ERROS', 'SITUAÇÃO'], $cartao->filter(':scope > .mmed-th.mmed-gdes > span')->each(fn (Crawler $c): string => trim($c->text())));
        $linhas = $cartao->filter(':scope > .mmed-tr.mmed-gdes');
        self::assertCount(3, $linhas);
        $celulas = self::celulas($linhas);
        self::assertSame(['-', '-', '-', 'Sem medição'], \array_slice($celulas[0], 1));
        self::assertSame(['-', '-', '-', 'Sem medição'], \array_slice($celulas[1], 1));
        self::assertSame(['fora do ar', '-', '-', 'Suspensa'], \array_slice($celulas[2], 1));
        self::assertCount(1, $linhas->eq(0)->filter(':scope > span:nth-child(5) > .mmed-et.mmed-et-ci'));
        self::assertCount(1, $linhas->eq(2)->filter(':scope > span:nth-child(5) > .mmed-et.mmed-et-no'));
        self::assertCount(1, $linhas->eq(2)->filter(':scope > span:nth-child(2) > .mmed-m'));
        self::assertStringNotContainsString('Saudável', $cartao->text());
        self::assertStringNotContainsString('Observar', $cartao->text());
    }

    #[TestDox('Auditoria: trilha com data, responsável, ação, conta e detalhe; busca ligada; contador da aba; vale mesmo sem conta viva')]
    public function testAuditoria(): void
    {
        // Datas relativas: a trilha só mostra os últimos 12 meses.
        $criada = $this->agora->modify('-20 days');
        $pedida = $this->agora->modify('-5 days')->setTime(9, 0);
        $eliminada = $this->conta('Dr. Eliminado', SituacaoDaConta::Eliminada, criadaEm: $criada->format('Y-m-d'));
        $this->em->persist(new MedOrdem('00000000-0000-4000-8000-000000000001', 'conta.excluir', 'Samuel Master', $pedida, $pedida->modify('+1 day'), $eliminada, estado: EstadoDaOrdem::Recusada, respondidaEm: $pedida->modify('+2 minutes'), motivoDaRecusa: 'em_quarentena'));
        $this->em->flush();
        $tela = $this->abrir();
        $cartao = $tela->filter('section[data-mmed-secao="audit"] > .mmed-card');

        self::assertSame('3', trim($tela->filter('.mmed-secs > button[data-mmed-sec="audit"] > .mmed-qt')->text()));
        self::assertNotNull($cartao->attr('data-mmed-filtravel'));
        self::assertCount(1, $cartao->filter(':scope > .mmed-sc > .mmed-trava'));
        $busca = $cartao->filter(':scope > .mmed-bar > .mmed-bs > input[data-mmed-busca-campo]');
        self::assertNull($busca->attr('disabled'));
        self::assertSame('Buscar na trilha de auditoria', $busca->attr('placeholder'));
        self::assertSame(['QUANDO', 'RESPONSÁVEL', 'AÇÃO', 'CONTA', 'DETALHE'], $cartao->filter(':scope > .mmed-th.mmed-gaud > span')->each(fn (Crawler $c): string => trim($c->text())));

        $linhas = $cartao->filter(':scope > .mmed-tr.mmed-gaud');
        $celulas = self::celulas($linhas);
        self::assertCount(3, $linhas);
        self::assertCount(0, $cartao->filter(':scope > .mmed-vz[data-mmed-vazio]:not([hidden])'));
        self::assertSame([$pedida->format('d/m/Y') . ' 09:02', 'Med BlueJus', 'Exclusão recusada pelo Med', 'Dr. Eliminado', 'conta em quarentena'], $celulas[0]);
        self::assertSame([$pedida->format('d/m/Y') . ' 09:00', 'Samuel Master', 'Exclusão pedida', 'Dr. Eliminado', '-'], $celulas[1]);
        self::assertSame([$criada->format('d/m/Y'), 'Sistema', 'Conta criada', 'Dr. Eliminado', '-'], $celulas[2], 'conta criada: só a data');
        self::assertStringContainsString('exclusão pedida', (string) $linhas->eq(1)->attr('data-mmed-busca'));
        self::assertStringContainsString('samuel master', (string) $linhas->eq(1)->attr('data-mmed-busca'));
        self::assertStringContainsString('dr. eliminado', (string) $linhas->eq(1)->attr('data-mmed-busca'));
        self::assertStringContainsString('conta em quarentena', (string) $linhas->eq(0)->attr('data-mmed-busca'));
        self::assertStringNotContainsString('em_quarentena', $cartao->html());
        $vazio = $cartao->filter(':scope > .mmed-vz[data-mmed-vazio-filtro]');
        self::assertCount(1, $vazio);
        self::assertNotNull($vazio->attr('hidden'));
        self::assertSame('Nada para mostrar aqui ainda.', trim($vazio->text()));
        self::assertSame(['', ' mmed-par', ''], $linhas->each(fn (Crawler $l): string => str_contains((string) $l->attr('class'), 'mmed-par') ? ' mmed-par' : ''));
    }

    #[TestDox('Sem conta viva e sem linha na trilha, as quatro abas seguem como a casca (vazio, sem tabela, busca desativada)')]
    public function testSemNada(): void
    {
        $tela = $this->abrir();

        foreach (['planos', 'fin', 'desemp', 'audit'] as $chave) {
            $cartao = $tela->filter(sprintf('section[data-mmed-secao="%s"] > .mmed-card', $chave));
            self::assertCount(1, $cartao->filter(':scope > .mmed-vz[data-mmed-vazio]'), $chave);
            self::assertCount(0, $cartao->filter('.mmed-th, .mmed-tr'), $chave);
        }
        self::assertNotNull($tela->filter('section[data-mmed-secao="audit"] input[type="search"]')->attr('disabled'));
        self::assertCount(0, $tela->filter('.mmed-secs > button[data-mmed-sec="audit"] > .mmed-qt'));
    }

    #[TestDox('As quatro abas não têm travessão e nenhum e-mail')]
    public function testSemTravessaoNemEmail(): void
    {
        $this->cenario();
        $this->em->persist(new MedOrdem('00000000-0000-4000-8000-000000000002', 'conta.suspender', 'Samuel Master', $this->agora, new \DateTimeImmutable('2030-01-01'), null));
        $this->em->flush();
        $tela = $this->abrir();

        foreach (['planos', 'fin', 'desemp', 'audit'] as $chave) {
            $html = $tela->filter(sprintf('section[data-mmed-secao="%s"]', $chave))->html();
            self::assertStringNotContainsString('—', $html, $chave);
            self::assertStringNotContainsString('–', $html, $chave);
            self::assertDoesNotMatchRegularExpression('/[\w.]+@[\w.]+/', strip_tags($html), $chave);
        }
    }

    #[TestDox('Sem N+1: o número de consultas da página não cresce com o número de contas, de ordens e de conferências')]
    public function testSemConsultaPorLinha(): void
    {
        $this->cenario();
        $this->abrir();
        $antes = $this->contarConsultas();

        for ($i = 0; $i < 4; ++$i) {
            $conta = $this->conta('Extra ' . $i, SituacaoDaConta::Ativa, 1073741824, 2);
            $this->usuario($conta, 'Titular extra ' . $i);
            $this->em->persist(new MedConsumoDoMes($conta, '2026-12', $this->agora, $this->agora, $this->agora, 1, 1, 1024));
            $this->em->persist(new MedOrdem(sprintf('00000000-0000-4000-8000-%012d', 100 + $i), 'conta.suspender', 'Samuel Master', $this->agora, new \DateTimeImmutable('2030-01-01'), $conta, estado: EstadoDaOrdem::Confirmada, respondidaEm: $this->agora));
        }
        $this->em->flush();

        self::assertSame($antes, $this->contarConsultas(), 'mais contas, ordens e usuários não mudam o número de consultas');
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
