<?php

declare(strict_types=1);

namespace App\Tests\Master\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Master\Controller\AcoesDePatrocinioDoPainelMasterMedController;
use App\Master\Controller\PainelMasterMedController;
use App\MasterMed\DTO\RetratoDaConta;
use App\MasterMed\Entity\MedChamado;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedIndicacao;
use App\MasterMed\Entity\MedPatrocinio;
use App\MasterMed\Entity\MedRecompensaConcedida;
use App\MasterMed\Enum\ModalidadeDoAtendimento;
use App\MasterMed\Enum\RecompensaDoMed;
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
 * P8b: a aba Patrocínio e publicidade (desenho 21, V.pub L552-565, grade .gpat), a receita do mês nos três lugares, o
 * alerta A5, o prêmio das indicações (V.recomp L496-504) e os POSTs de novo patrocínio, ligar e desligar. Arranjo por
 * filho direto; datas sempre relativas a hoje.
 */
#[CoversClass(PainelMasterMedController::class)]
#[CoversClass(AcoesDePatrocinioDoPainelMasterMedController::class)]
final class PatrocinioDoPainelMasterMedTest extends JusPrimeWebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private \DateTimeImmutable $hoje;
    private int $proximoId = 700;

    /** @var array<string, mixed> */
    private array $ambienteAntes = [];

    protected function setUp(): void
    {
        $this->hoje = new \DateTimeImmutable('today');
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
        $tenant->setName('Escritório Patrocínio Med ' . uniqid());
        $this->em->persist($tenant);
        $perfil = new TenantRole();
        $perfil->setTenant($tenant);
        $perfil->setName('Advogado (a)');
        $perfil->setIsSystem(false);
        $this->em->persist($perfil);
        $user = new User();
        $user->setEmail(uniqid('patrocinio_med_') . '@test.com');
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

    /** @param list<string>|null $ufs */
    private function patrocinio(string $nome, string $inicio, ?string $fim, bool $noAr = true, int $valor = 150000, ?array $ufs = null, string $segmento = 'Laboratório'): MedPatrocinio
    {
        $p = new MedPatrocinio($nome, $segmento, 'Banner da home', new \DateTimeImmutable($inicio), $fim === null ? null : new \DateTimeImmutable($fim), $ufs, $valor, $this->hoje, null, 'Master', $this->hoje);
        if ($noAr) {
            (new \ReflectionProperty(MedPatrocinio::class, 'noAr'))->setValue($p, true);
        }
        $this->em->persist($p);
        $this->em->flush();

        return $p;
    }

    private function conta(string $nome): MedConta
    {
        $id = ++$this->proximoId;
        $agora = new \DateTimeImmutable();
        $conta = MedConta::doRetrato(new RetratoDaConta($id, $nome, 'Cardiologia', 'Brasília', 'DF', ModalidadeDoAtendimento::AsDuas, SituacaoDaAgenda::Aberta, 'medico' . $id . '.bluejus.com.br', SituacaoDoSite::Publicado, [], SituacaoDaConta::Ativa, 100, new \DateTimeImmutable('2026-10-10'), null), $agora, $agora);
        $this->em->persist($conta);
        $this->em->flush();

        return $conta;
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

    private static function mesCorrenteEscrito(): string
    {
        $meses = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

        return $meses[(int) date('n') - 1] . ' de ' . date('Y');
    }

    private function totalDe(string $tabela): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM ' . $tabela);
    }

    #[TestDox('Aba Patrocínio: grade .gpat com as 6 colunas, selos Encerrado/No ar/Programado, contas por UF, "sem data de fim", valor e a ação certa')]
    public function testGrade(): void
    {
        $this->iniciar();
        $this->patrocinio('Lab Vida', '-40 days', '-1 day', false, 150000, ['DF']);
        $this->patrocinio('Rede <b>Saúde</b>', '-5 days', null, true, 250050, null, 'Hospital');
        $this->patrocinio('Farma Mais', '+10 days', '+60 days', false, 99000, ['DF', 'GO'], 'Farmácia');

        $tela = $this->abrir();

        $cartao = $tela->filter('section[data-mmed-secao="pub"] > .mmed-card');
        self::assertSame(['PATROCINADOR', 'PEÇA', 'PERÍODO', 'CONTAS', 'VALOR', 'SITUAÇÃO'], $cartao->filter(':scope > .mmed-th.mmed-gpat > span')->each(fn (Crawler $c): string => trim($c->text())));
        $linhas = $cartao->filter(':scope > .mmed-tr.mmed-gpat');
        self::assertCount(3, $linhas);
        $texto = $linhas->each(fn (Crawler $l): string => self::limpo($l->text()));
        $todas = implode(' | ', $texto);
        self::assertStringContainsString('Contas do DF', $todas);
        self::assertStringContainsString('Contas de DF e GO', $todas);
        self::assertStringContainsString('Todas', $todas);
        self::assertStringContainsString('sem data de fim', $todas);
        self::assertStringContainsString('R$ 2.500,50', $todas);
        self::assertStringContainsString('<b>Saúde</b>', $todas, 'o nome é texto, não HTML');
        $selos = $linhas->each(fn (Crawler $l): string => trim($l->filter('.mmed-et')->text()));
        self::assertEqualsCanonicalizing(['Encerrado', 'No ar', 'Programado'], $selos);
        $porNome = static fn (string $nome): Crawler => $linhas->reduce(static fn (Crawler $l): bool => str_contains($l->text(), $nome));
        self::assertCount(0, $porNome('Lab Vida')->filter('.mmed-ac form'), 'o encerrado e desligado não pode ser ligado');
        self::assertCount(1, $porNome('Rede')->filter('.mmed-ac form'));
        self::assertStringContainsString('/pausar', (string) $porNome('Rede')->filter('.mmed-ac form')->attr('action'));
        self::assertStringContainsString('/publicar', (string) $porNome('Farma')->filter('.mmed-ac form')->attr('action'));
        self::assertCount(1, $tela->filter('#mmed-aba-pub > .mmed-qt'), 'a aba tem contador');
    }

    #[TestDox('Receita do mês: soma só o que está no ar e toca o mês; a virada de mês nos limites exatos; mês escrito no indicador, no Financeiro e no rodapé')]
    public function testReceitaDoMes(): void
    {
        $this->iniciar();
        $primeiro = $this->hoje->modify('first day of this month');
        $ultimo = $this->hoje->modify('last day of this month');
        $f = static fn (\DateTimeImmutable $d): string => $d->format('Y-m-d');
        $this->patrocinio('Entra: começa no dia 1', $f($primeiro), null, true, 10000);
        $this->patrocinio('Entra: termina no dia 1', $f($primeiro->modify('-90 days')), $f($primeiro), true, 20000);
        $this->patrocinio('Entra: começa no último dia', $f($ultimo), null, true, 40000);
        $this->patrocinio('Fora: terminou na véspera', $f($primeiro->modify('-90 days')), $f($primeiro->modify('-1 day')), true, 80000);
        $this->patrocinio('Fora: começa no mês seguinte', $f($ultimo->modify('+1 day')), null, true, 160000);
        $this->patrocinio('Fora: desligado', $f($primeiro), null, false, 320000);

        $tela = $this->abrir();

        $mes = self::mesCorrenteEscrito();
        $indicador = $tela->filter('section[data-mmed-secao="visao"] > .mmed-kp > [data-mmed-kpi="receita"]');
        self::assertSame('R$ 700,00', self::limpo($indicador->filter('b')->text()));
        self::assertStringContainsString($mes, $indicador->filter('span')->text());
        $fin = $tela->filter('section[data-mmed-secao="fin"] > .mmed-kp > [data-mmed-kpi="fin-receita"]');
        self::assertSame('R$ 700,00', self::limpo($fin->filter('b')->text()));
        self::assertStringContainsString($mes, $fin->filter('span')->text());
        self::assertStringContainsString('Receita de ' . $mes . ': R$ 700,00', self::limpo($tela->filter('section[data-mmed-secao="pub"] > .mmed-card > .mmed-rod')->text()));
    }

    #[TestDox('Alerta A5: no ar com fim de hoje até hoje+15 alerta; +16, ontem, sem fim e desligado não; vem depois do A4 e leva à aba pub')]
    public function testAlertaA5(): void
    {
        $this->iniciar();
        $this->patrocinio('Hoje', '-30 days', '+0 days');
        $this->patrocinio('Quinze', '-30 days', '+15 days');
        $this->patrocinio('Dezesseis', '-30 days', '+16 days');
        $this->patrocinio('Ontem', '-30 days', '-1 day');
        $this->patrocinio('Sem fim', '-30 days', null);
        $this->patrocinio('Desligado', '-30 days', '+3 days', false);
        $ana = $this->conta('Ana Lima');
        $agora = new \DateTimeImmutable();
        $this->em->persist(new MedChamado($ana, ++$this->proximoId, TipoDoChamado::AjustePersonalizado, 'Trocar a foto', $agora->modify('-2 days'), SituacaoDoChamado::AguardandoOrcamento, $agora, $agora, $agora));
        $this->em->flush();

        $alertas = $this->abrir()->filter('[data-mmed-atencao] [data-mmed-alerta]');

        $tipos = $alertas->each(static fn (Crawler $a): string => (string) $a->attr('data-mmed-alerta'));
        self::assertSame(['a4', 'a5', 'a5'], $tipos);
        $a5 = $alertas->filter('[data-mmed-alerta="a5"]');
        self::assertSame('pub', $a5->eq(0)->attr('data-mmed-ir'));
        $texto = self::limpo(implode(' ', $a5->each(static fn (Crawler $a): string => $a->text())));
        self::assertStringContainsString('Hoje', $texto);
        self::assertStringContainsString('Quinze', $texto);
        self::assertStringContainsString($this->hoje->modify('+15 days')->format('d/m/Y'), $texto);
        foreach (['Dezesseis', 'Ontem', 'Sem fim', 'Desligado'] as $fora) {
            self::assertStringNotContainsString($fora, $texto);
        }
    }

    #[TestDox('Indicações: o prêmio só na 1ª, 3ª e 5ª convertida da conta, "aguardando o Med" até a concessão ser confirmada')]
    public function testPremioDasIndicacoes(): void
    {
        $this->iniciar();
        $ana = $this->conta('Ana Lima');
        $agora = new \DateTimeImmutable();
        for ($i = 1; $i <= 5; ++$i) {
            $this->em->persist(new MedIndicacao($ana, ++$this->proximoId, 'Indicado ' . $i, $agora->modify('-' . (10 - $i) . ' days'), SituacaoDaIndicacao::ContaCriada, $agora, $agora, $agora));
        }
        $this->em->persist(new MedIndicacao($ana, ++$this->proximoId, 'Só convite', $agora, SituacaoDaIndicacao::ConviteEnviado, $agora, $agora, $agora));
        $this->em->flush();

        $premios = $this->premiosPorIndicado($this->abrir());

        self::assertSame('-', $premios['Só convite']);
        self::assertSame('-', $premios['Indicado 2']);
        self::assertSame('-', $premios['Indicado 4']);
        self::assertStringContainsString('Destaque na vitrine', $premios['Indicado 1']);
        self::assertStringContainsString('aguardando o Med', $premios['Indicado 1']);
        self::assertStringContainsString('Fila prioritária', $premios['Indicado 3']);
        self::assertStringContainsString('Identidade visual revisada', $premios['Indicado 5']);

        $concessao = new MedRecompensaConcedida($ana, RecompensaDoMed::DestaqueNaVitrine, $agora);
        (new \ReflectionProperty(MedRecompensaConcedida::class, 'confirmadaEm'))->setValue($concessao, $agora);
        $this->em->persist($concessao);
        $this->em->flush();

        $premios = $this->premiosPorIndicado($this->abrir());
        self::assertStringContainsString('Destaque na vitrine', $premios['Indicado 1']);
        self::assertStringNotContainsString('aguardando', $premios['Indicado 1'], 'confirmada pelo Med');
        self::assertStringContainsString('aguardando o Med', $premios['Indicado 3']);
    }

    /** @return array<string, string> nome do indicado => texto da coluna Prêmio */
    private function premiosPorIndicado(Crawler $tela): array
    {
        $mapa = [];
        foreach ($tela->filter('section[data-mmed-secao="ind"] > .mmed-card > .mmed-tr.mmed-gh') as $no) {
            $linha = new Crawler($no);
            $mapa[trim($linha->filter(':scope > span:nth-child(2) > b')->text())] = self::limpo($linha->filter(':scope > span:nth-child(4)')->text());
        }

        return $mapa;
    }

    #[TestDox('Novo patrocínio: POST com o token do HTML grava desligado e sem ordem, 303 para #sec=pub; campo ruim recusa sem gravar; nome escapado')]
    public function testCadastrar(): void
    {
        $this->iniciar();
        $tela = $this->abrir();
        $form = $tela->filter('[data-mmed-pat] form[data-mmed-pat-form]');
        self::assertSame('/master/med/patrocinios', $form->attr('action'));
        self::assertSame(['Farmácia', 'Hospital', 'Laboratório'], $form->filter('select[name="segmento"] option')->each(static fn (Crawler $o): string => trim($o->text())));
        $token = (string) $form->filter('input[name="_token"]')->attr('value');
        $campos = ['_token' => $token, 'patrocinador' => 'Lab <i>Vida</i>', 'segmento' => 'Laboratório', 'peca' => 'Banner da home', 'valor' => '1500', 'inicio' => $this->hoje->format('Y-m-d'), 'fim' => '', 'ufs' => 'DF'];

        $this->client->request('POST', '/master/med/patrocinios', ['valor' => '0'] + $campos);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(0, $this->totalDe('med_patrocinio'));
        self::assertStringContainsString('Informe o valor mensal', $this->abrir()->filter('.mmed-toast.mmed-toast-erro')->text());

        $this->client->request('POST', '/master/med/patrocinios', $campos);

        self::assertResponseStatusCodeSame(303);
        self::assertSame('/master/med#sec=pub', $this->client->getResponse()->headers->get('Location'));
        self::assertSame([1, 0], [$this->totalDe('med_patrocinio'), $this->totalDe('med_ordem')], 'cadastrar não manda ordem');
        $tela = $this->abrir();
        self::assertStringContainsString('Patrocínio cadastrado', $tela->filter('.mmed-toast.mmed-toast-ok')->text());
        $linha = $tela->filter('section[data-mmed-secao="pub"] .mmed-tr.mmed-gpat');
        self::assertCount(1, $linha);
        self::assertStringContainsString('Lab <i>Vida</i>', $linha->text());
        self::assertSame('Programado', trim($linha->filter('.mmed-et')->text()), 'nasce desligado');
        self::assertStringContainsString('Patrocínio cadastrado', self::limpo($tela->filter('section[data-mmed-secao="audit"]')->text()), 'a trilha de auditoria mostra o cadastro');
    }

    #[TestDox('Guardas do cadastro: CSRF errado recusa, GET é 405, quem não é Master Med recebe 403')]
    public function testGuardasDoCadastro(): void
    {
        $this->iniciar();
        $this->client->request('POST', '/master/med/patrocinios', ['_token' => 'forjado', 'patrocinador' => 'X', 'segmento' => 'Hospital', 'peca' => 'P', 'valor' => '1', 'inicio' => $this->hoje->format('Y-m-d')]);
        self::assertSame(0, $this->totalDe('med_patrocinio'));
        $this->client->request('GET', '/master/med/patrocinios');
        self::assertResponseStatusCodeSame(405);

        $this->iniciar(true, ['ROLE_USER']);
        $this->client->request('POST', '/master/med/patrocinios', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('Ligar: POST com o token da linha grava a ordem ligada ao patrocínio, 303 para #sec=pub; a linha mostra "aguardando" e desliga a ação; o espelho não muda')]
    public function testLigarFluxo(): void
    {
        $this->iniciar();
        $p = $this->patrocinio('Lab Vida', '-1 day', null, false);
        $form = $this->abrir()->filter('section[data-mmed-secao="pub"] .mmed-tr.mmed-gpat .mmed-ac form')->eq(0);
        self::assertSame('/master/med/patrocinios/' . $p->getId() . '/publicar', $form->attr('action'));
        $token = (string) $form->filter('input[name="_token"]')->attr('value');

        $this->client->request('POST', (string) $form->attr('action'), ['_token' => 'forjado']);
        self::assertSame(0, $this->totalDe('med_ordem'), 'CSRF errado');

        $this->client->request('POST', (string) $form->attr('action'), ['_token' => $token]);

        self::assertResponseStatusCodeSame(303);
        self::assertSame('/master/med#sec=pub', $this->client->getResponse()->headers->get('Location'));
        self::assertSame(1, $this->totalDe('med_ordem'));
        $tela = $this->abrir();
        self::assertStringContainsString('Pedido para ligar o patrocínio enviado ao Med', $tela->filter('.mmed-toast.mmed-toast-ok')->text());
        $linha = $tela->filter('[data-mmed-patrocinio="' . $p->getId() . '"]');
        self::assertSame('aguardando', $linha->filter('[data-mmed-pedido]')->attr('data-mmed-pedido'));
        self::assertCount(0, $linha->filter('.mmed-ac form'));
        self::assertFalse($this->em->find(MedPatrocinio::class, $p->getId())?->isNoAr(), 'só a confirmação do Med liga');

        $this->client->request('POST', (string) $form->attr('action'), ['_token' => $token]);
        self::assertSame(1, $this->totalDe('med_ordem'), 'segundo clique com o pedido aberto não duplica');
    }

    #[TestDox('Ação inventada é 404, patrocínio que não existe recusa sem ordem, quem não é Master Med recebe 403')]
    public function testGuardasDaAcao(): void
    {
        $this->iniciar();
        $this->client->request('POST', '/master/med/patrocinios/1/apagar', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);
        $p = $this->patrocinio('Lab Vida', '-1 day', null, false);
        $form = $this->abrir()->filter('[data-mmed-patrocinio="' . $p->getId() . '"] .mmed-ac form');
        $token = (string) $form->filter('input[name="_token"]')->attr('value');
        static::getContainer()->get(Connection::class)->executeStatement('DELETE FROM med_patrocinio WHERE id = ?', [$p->getId()]);
        $this->client->request('POST', (string) $form->attr('action'), ['_token' => $token]);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(0, $this->totalDe('med_ordem'), 'patrocínio que saiu da lista não gera ordem');
        self::assertStringContainsString('não está mais na lista', $this->abrir()->filter('.mmed-toast.mmed-toast-erro')->text());

        $this->iniciar(true, ['ROLE_USER']);
        $this->client->request('POST', '/master/med/patrocinios/1/publicar', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('Med desconectado: ligar e desligar vêm desligados com o motivo, e o aviso aparece na aba')]
    public function testMedDesconectado(): void
    {
        $this->iniciar(false);
        $this->patrocinio('Lab Vida', '-1 day', null, false);

        $tela = $this->abrir();

        $secao = $tela->filter('section[data-mmed-secao="pub"]');
        self::assertCount(0, $secao->filter('.mmed-tr.mmed-gpat .mmed-ac form'));
        self::assertStringContainsString('O Med ainda não está conectado.', $secao->text());
    }

    #[TestDox('Sem N+1: mais patrocínios, indicações e concessões não mudam o número de consultas da página')]
    public function testSemConsultaPorLinha(): void
    {
        $this->iniciar();
        $anaId = (int) $this->conta('Ana Lima')->getId();
        $this->patrocinio('Um', '-1 day', '+5 days');
        $antes = $this->contarConsultas();

        $agora = new \DateTimeImmutable();
        $ana = $this->em->find(MedConta::class, $anaId);
        self::assertNotNull($ana);
        for ($i = 0; $i < 4; ++$i) {
            $this->patrocinio('Extra ' . $i, '-1 day', '+' . ($i + 1) . ' days', $i % 2 === 0);
            $this->em->persist(new MedIndicacao($ana, ++$this->proximoId, 'Indicado ' . $i, $agora->modify('-' . $i . ' days'), SituacaoDaIndicacao::ContaCriada, $agora, $agora, $agora));
        }
        $this->em->flush();

        self::assertSame($antes, $this->contarConsultas());
    }

    #[TestDox('Sem travessão (— ou –) em nenhum texto novo da aba de patrocínio nem da janela')]
    public function testSemTravessao(): void
    {
        $this->iniciar();
        $this->patrocinio('Lab Vida', '-1 day', '+3 days');
        $this->patrocinio('Sem fim', '-1 day', null, false);

        $this->abrir();

        self::assertDoesNotMatchRegularExpression('/[\x{2013}\x{2014}]/u', (string) $this->client->getResponse()->getContent());
    }

    private function contarConsultas(): int
    {
        $this->em->clear();
        // Uma volta de aquecimento: o contador também soma o que a montagem do cenário gravou antes da requisição.
        $this->client->request('GET', '/master/med');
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
