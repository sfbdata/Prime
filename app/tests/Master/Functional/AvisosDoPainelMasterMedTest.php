<?php

declare(strict_types=1);

namespace App\Tests\Master\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Master\Controller\AcoesDeAvisoDoPainelMasterMedController;
use App\Master\Controller\PainelMasterMedController;
use App\MasterMed\Entity\MedAviso;
use App\MasterMed\Entity\MedOrdem;
use App\MasterMed\Enum\EstadoDaOrdem;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * P9b: a aba Central de Notificações (desenho 21, V.notif L506-514, grade .gh), a janela "Novo aviso" (`novoAviso`, L709-713) e
 * o POST que cria o aviso e pede ao Med que o publique. Arranjo por filho direto; datas sempre relativas a hoje.
 */
#[CoversClass(PainelMasterMedController::class)]
#[CoversClass(AcoesDeAvisoDoPainelMasterMedController::class)]
final class AvisosDoPainelMasterMedTest extends JusPrimeWebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private \DateTimeImmutable $hoje;
    private int $proximaOrdem = 0;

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
        $tenant->setName('Escritório Aviso Med ' . uniqid());
        $this->em->persist($tenant);
        $perfil = new TenantRole();
        $perfil->setTenant($tenant);
        $perfil->setName('Advogado (a)');
        $perfil->setIsSystem(false);
        $this->em->persist($perfil);
        $user = new User();
        $user->setEmail(uniqid('aviso_med_') . '@test.com');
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

    /** `$ordem`: sem ordem, `pendente`, `confirmada`, `recusada` ou `expirada`. */
    private function aviso(string $titulo, string $criadoEm, string $ordem = 'pendente', string $texto = 'Texto do aviso.'): MedAviso
    {
        $criado = $this->hoje->modify($criadoEm . ' 09:00');
        $aviso = new MedAviso($titulo, $texto, null, $criado, null, 'Master');
        if ($ordem !== 'sem') {
            $o = new MedOrdem(
                sprintf('00000000-0000-4000-8000-%012d', ++$this->proximaOrdem),
                'aviso.publicar',
                'Master',
                $criado,
                new \DateTimeImmutable('+1 day'),
                estado: match ($ordem) {
                    'confirmada' => EstadoDaOrdem::Confirmada,
                    'recusada' => EstadoDaOrdem::Recusada,
                    'expirada' => EstadoDaOrdem::Expirada,
                    default => EstadoDaOrdem::Pendente,
                },
                respondidaEm: \in_array($ordem, ['confirmada', 'recusada'], true) ? $criado->modify('+1 minute') : null,
                motivoDaRecusa: $ordem === 'recusada' ? 'nao_suportada' : null,
            );
            $this->em->persist($o);
            $aviso->ligarAOrdem($o);
            if ($ordem === 'confirmada') {
                $aviso->confirmarPublicado($o, $criado->modify('+1 minute'));
            }
        }
        $this->em->persist($aviso);
        $this->em->flush();

        return $aviso;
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

    private function totalDe(string $tabela): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM ' . $tabela);
    }

    #[TestDox('Aba Notificações: grade .gh com as 6 colunas do desenho, do mais novo ao mais antigo, texto inteiro no title, alvo, data e situação')]
    public function testGrade(): void
    {
        $this->iniciar();
        $this->aviso('Antigo <b>negrito</b>', '-5 days', 'confirmada', "Linha 1\nLinha 2 <i>x</i>");
        $this->aviso('Aberto', '-2 days', 'pendente');
        $this->aviso('Recusado', '-3 days', 'recusada');
        $this->aviso('Sem resposta', '-4 days', 'expirada');

        $tela = $this->abrir();

        $cartao = $tela->filter('section[data-mmed-secao="notif"] > .mmed-card');
        self::assertSame(['AVISO', 'ALVO', 'DATA', '', '', 'SITUAÇÃO'], $cartao->filter(':scope > .mmed-th.mmed-gh > span')->each(fn (Crawler $c): string => trim($c->text())));
        $linhas = $cartao->filter(':scope > .mmed-tr.mmed-gh');
        self::assertCount(4, $linhas);
        self::assertSame(['Aberto', 'Recusado', 'Sem resposta', 'Antigo <b>negrito</b>'], $linhas->each(fn (Crawler $l): string => trim($l->filter(':scope > span')->eq(0)->filter('b')->text())));
        foreach ($linhas as $no) {
            $linha = new Crawler($no);
            self::assertCount(6, $linha->filter(':scope > span'), 'seis células, filhas diretas da linha');
            self::assertSame('Todas as contas', trim($linha->filter(':scope > span')->eq(1)->text()));
            self::assertSame('', trim($linha->filter(':scope > span')->eq(3)->text() . $linha->filter(':scope > span')->eq(4)->text()), 'as duas colunas vazias do desenho');
        }
        $primeira = $linhas->eq(0)->filter(':scope > span');
        self::assertSame($this->hoje->modify('-2 days')->format('d/m/Y'), trim($primeira->eq(2)->text()));
        $antigo = $linhas->eq(3)->filter(':scope > span');
        self::assertSame("Linha 1\nLinha 2 <i>x</i>", $antigo->eq(0)->attr('title'), 'o texto inteiro no title, com a quebra de linha e sem virar HTML');
        self::assertCount(0, $linhas->eq(3)->filter('i, b i'), 'nada do texto virou marcação');
    }

    #[TestDox('Situação: "Enviada" (ok) quando o Med confirmou, "Programada" (az) com o pedido aberto, recusado ou sem resposta, e a linha diz o estado do pedido')]
    public function testSituacao(): void
    {
        $this->iniciar();
        $this->aviso('Enviado', '-1 day', 'confirmada');
        $this->aviso('Aberto', '-2 days', 'pendente');
        $this->aviso('Recusado', '-3 days', 'recusada');
        $this->aviso('Sem resposta', '-4 days', 'expirada');

        $linhas = $this->abrir()->filter('section[data-mmed-secao="notif"] > .mmed-card > .mmed-tr.mmed-gh');

        $situacao = static fn (string $nome): array => (static function (Crawler $l): array {
            $selo = $l->filter(':scope > span')->eq(5)->filter('.mmed-et');

            return [trim($selo->text()), str_contains((string) $selo->attr('class'), 'mmed-et-ok') ? 'ok' : (str_contains((string) $selo->attr('class'), 'mmed-et-az') ? 'az' : '?')];
        })($linhas->reduce(static fn (Crawler $l): bool => str_contains($l->text(), $nome)));
        $pedido = fn (string $nome): string => self::limpo($linhas->reduce(static fn (Crawler $l): bool => str_contains($l->text(), $nome))->filter('[data-mmed-pedido]')->count() === 0 ? '' : $linhas->reduce(static fn (Crawler $l): bool => str_contains($l->text(), $nome))->filter('[data-mmed-pedido]')->text());

        self::assertSame([['Enviada', 'ok'], ['Programada', 'az'], ['Programada', 'az'], ['Programada', 'az']], [$situacao('Enviado'), $situacao('Aberto'), $situacao('Recusado'), $situacao('Sem resposta')]);
        self::assertSame(['', 'Pedido enviado, aguardando o Med', 'Recusado pelo Med: o Med ainda não executa esta ação', 'O Med não respondeu ao pedido a tempo'], [$pedido('Enviado'), $pedido('Aberto'), $pedido('Recusado'), $pedido('Sem resposta')]);
    }

    #[TestDox('Sem aviso: a casca vazia e o botão Novo aviso ativo; a aba não tem contador nem busca (o desenho não tem)')]
    public function testVazioSemContadorNemBusca(): void
    {
        $this->iniciar();
        $tela = $this->abrir();

        $cartao = $tela->filter('section[data-mmed-secao="notif"] > .mmed-card');
        self::assertCount(1, $cartao->filter(':scope > .mmed-vz'));
        self::assertCount(1, $cartao->filter(':scope > .mmed-rod > button.mmed-b[data-mmed-aviso-abrir]:not([disabled])'));
        self::assertSame('Novo aviso', trim($cartao->filter(':scope > .mmed-rod > button')->text()));

        $this->aviso('Um', '-1 day');
        $tela = $this->abrir();
        self::assertCount(0, $tela->filter('#mmed-aba-notif > .mmed-qt'), 'sem contador');
        self::assertCount(0, $tela->filter('section[data-mmed-secao="notif"] input[type="search"]'), 'sem busca');
    }

    #[TestDox('Janela "Novo aviso": formulário com título (80), texto (500, várias linhas), "Some em" a partir de amanhã, alvo fixo e os avisos antes de enviar')]
    public function testJanela(): void
    {
        $this->iniciar();
        $form = $this->abrir()->filter('[data-mmed-aviso-jan] form[data-mmed-aviso-form]');

        self::assertSame('/master/med/avisos', $form->attr('action'));
        self::assertSame('post', $form->attr('method'));
        $corpo = $form->filter(':scope > .mmed-conf-texto');
        self::assertSame('80', $corpo->filter(':scope > label.mmed-f > input[name="titulo"]')->attr('maxlength'));
        self::assertNotNull($corpo->filter(':scope > label.mmed-f > input[name="titulo"]')->attr('required'));
        self::assertSame('500', $corpo->filter(':scope > label.mmed-f > textarea[name="texto"]')->attr('maxlength'));
        $expira = $corpo->filter(':scope > label.mmed-f > input[name="expira"][type="date"]');
        self::assertSame($this->hoje->modify('+1 day')->format('Y-m-d'), $expira->attr('min'), 'a partir de amanhã');
        self::assertNull($expira->attr('required'), 'opcional');
        self::assertSame('Todas as contas', trim($corpo->filter(':scope > div.mmed-f > small')->text()), 'o alvo é texto fixo, sem campo');
        self::assertCount(0, $corpo->filter('[name="alvo"]'));
        $texto = self::limpo($corpo->text());
        self::assertStringContainsString('aparece dentro do painel do médico e nunca chega ao paciente', $texto);
        self::assertStringContainsString('Não escreva dado de paciente', $texto);
        self::assertStringContainsString('não pode ser retirado', $texto, 'diz que não volta atrás antes de enviar');
        self::assertSame(['Cancelar', 'Criar aviso'], $form->filter(':scope > .mmed-conf-rodape > button')->each(fn (Crawler $b): string => trim($b->text())));
    }

    #[TestDox('Med desconectado: o botão da aba fica desligado, a janela nem existe e o servidor recusa o POST sem gravar')]
    public function testMedDesconectado(): void
    {
        $this->iniciar(false);
        $this->aviso('Um', '-1 day');

        $tela = $this->abrir();

        $botao = $tela->filter('section[data-mmed-secao="notif"] > .mmed-card > .mmed-rod > button');
        self::assertNotNull($botao->attr('disabled'));
        self::assertSame('Novo aviso', trim($botao->text()));
        self::assertCount(0, $tela->filter('[data-mmed-aviso-jan]'));
        self::assertStringContainsString('O Med ainda não está conectado.', $tela->filter('section[data-mmed-secao="notif"]')->text());

        $this->client->request('POST', '/master/med/avisos', ['_token' => 'x', 'titulo' => 'Novo', 'texto' => 'Texto']);
        self::assertSame(1, $this->totalDe('med_aviso'));
    }

    #[TestDox('Criar: POST com o token do HTML grava o aviso e a ordem, 303 para #sec=notif, linha "Programada, aguardando o Med", quebra preservada, HTML escapado, trilha mostra "Aviso criado"')]
    public function testCriar(): void
    {
        $this->iniciar();
        $form = $this->abrir()->filter('[data-mmed-aviso-jan] form');
        $token = (string) $form->filter('input[name="_token"]')->attr('value');
        $amanha = $this->hoje->modify('+1 day');
        $campos = ['_token' => $token, 'titulo' => 'Manutenção <b>hoje</b>', 'texto' => "Linha 1\r\nLinha 2 <script>x</script>", 'expira' => $amanha->format('Y-m-d')];

        $this->client->request('POST', '/master/med/avisos', ['titulo' => ''] + $campos);
        self::assertResponseStatusCodeSame(303);
        self::assertSame([0, 0], [$this->totalDe('med_aviso'), $this->totalDe('med_ordem')]);
        self::assertStringContainsString('Informe o título', $this->abrir()->filter('.mmed-toast.mmed-toast-erro')->text());

        $this->client->request('POST', '/master/med/avisos', ['expira' => $this->hoje->format('Y-m-d')] + $campos);
        self::assertSame(0, $this->totalDe('med_aviso'), 'Some em de hoje é recusado');
        self::assertStringContainsString('a partir de amanhã', $this->abrir()->filter('.mmed-toast.mmed-toast-erro')->text());

        $this->client->request('POST', '/master/med/avisos', $campos);

        self::assertResponseStatusCodeSame(303);
        self::assertSame('/master/med#sec=notif', $this->client->getResponse()->headers->get('Location'));
        self::assertSame([1, 1], [$this->totalDe('med_aviso'), $this->totalDe('med_ordem')], 'criar pede ao Med na mesma gravação');
        $tela = $this->abrir();
        self::assertStringContainsString('Aviso criado', $tela->filter('.mmed-toast.mmed-toast-ok')->text());
        $linha = $tela->filter('section[data-mmed-secao="notif"] > .mmed-card > .mmed-tr.mmed-gh');
        self::assertCount(1, $linha);
        self::assertSame("Linha 1\nLinha 2 <script>x</script>", $linha->filter(':scope > span')->eq(0)->attr('title'));
        self::assertStringContainsString('Manutenção <b>hoje</b>', $linha->filter(':scope > span')->eq(0)->text(), 'o título é texto, não HTML');
        self::assertCount(0, $tela->filter('section[data-mmed-secao="notif"] script'));
        self::assertSame('Programada', trim($linha->filter('.mmed-et')->text()));
        self::assertSame('aguardando', $linha->filter('[data-mmed-pedido]')->attr('data-mmed-pedido'));
        self::assertStringContainsString('Aviso criado', self::limpo($tela->filter('section[data-mmed-secao="audit"]')->text()));
    }

    #[TestDox('Duplo clique ou recarregar: o mesmo aviso de novo é recusado e não cria um segundo')]
    public function testDuplicado(): void
    {
        $this->iniciar();
        $token = (string) $this->abrir()->filter('[data-mmed-aviso-jan] form input[name="_token"]')->attr('value');
        $campos = ['_token' => $token, 'titulo' => 'Manutenção', 'texto' => 'Hoje.', 'expira' => ''];

        $this->client->request('POST', '/master/med/avisos', $campos);
        $this->client->request('POST', '/master/med/avisos', $campos);

        self::assertResponseStatusCodeSame(303);
        self::assertSame([1, 1], [$this->totalDe('med_aviso'), $this->totalDe('med_ordem')]);
        self::assertStringContainsString('já foi pedido há pouco', $this->abrir()->filter('.mmed-toast.mmed-toast-erro')->text());
    }

    #[TestDox('Guardas: CSRF errado recusa, GET é 405, quem não é Master Med recebe 403 e o anônimo vai ao login')]
    public function testGuardas(): void
    {
        $this->iniciar();
        $this->client->request('POST', '/master/med/avisos', ['_token' => 'forjado', 'titulo' => 'X', 'texto' => 'Y']);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(0, $this->totalDe('med_aviso'));
        self::assertStringContainsString('Recarregue a página', $this->abrir()->filter('.mmed-toast.mmed-toast-erro')->text());
        $this->client->request('GET', '/master/med/avisos');
        self::assertResponseStatusCodeSame(405);

        $this->iniciar(true, ['ROLE_USER']);
        $this->client->request('POST', '/master/med/avisos', ['_token' => 'x', 'titulo' => 'X', 'texto' => 'Y']);
        self::assertResponseStatusCodeSame(403);

        static::ensureKernelShutdown();
        $anonimo = static::createClient();
        $anonimo->request('POST', '/master/med/avisos', ['_token' => 'x', 'titulo' => 'X', 'texto' => 'Y']);
        self::assertTrue($anonimo->getResponse()->isRedirect());
        self::assertStringContainsString('/login', (string) $anonimo->getResponse()->headers->get('Location'));
    }

    #[TestDox('Sem N+1: mais avisos não mudam o número de consultas da página')]
    public function testSemConsultaPorLinha(): void
    {
        $this->iniciar();
        $this->aviso('Um', '-1 day', 'confirmada');
        $antes = $this->contarConsultas();

        foreach (['pendente', 'recusada', 'expirada', 'confirmada', 'sem'] as $i => $ordem) {
            $this->aviso('Extra ' . $i, '-' . ($i + 2) . ' days', $ordem);
        }

        self::assertSame($antes, $this->contarConsultas());
    }

    #[TestDox('Sem travessão (— ou –) em nenhum texto novo da aba, da janela nem da trilha')]
    public function testSemTravessao(): void
    {
        $this->iniciar();
        $this->aviso('Um', '-1 day', 'recusada');
        $this->aviso('Dois', '-2 days', 'expirada');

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
