<?php

declare(strict_types=1);

namespace App\Tests\Master\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Master\Controller\AcoesDoPainelMasterMedController;
use App\Master\Controller\PainelMasterMedController;
use App\Master\Entity\LancamentoDeCusto;
use App\Master\Enum\CategoriaDeCusto;
use App\Master\Enum\OrigemDoCusto;
use App\MasterMed\DTO\RetratoDaConta;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedSiteDoDia;
use App\MasterMed\Enum\ModalidadeDoAtendimento;
use App\MasterMed\Enum\OrigemDaVisita;
use App\MasterMed\Enum\SituacaoDaAgenda;
use App\MasterMed\Enum\SituacaoDaConta;
use App\MasterMed\Enum\SituacaoDoSite;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * P7b: as abas Métricas e cookies, Configurações globais e o Financeiro com o custo Med (desenho 21, V.metr L516, V.config
 * L444, V.fin L401). Arranjo por filho direto, textos, guarda (403), CSRF, valores recusados e travessão. Datas sempre
 * relativas ao relógio do teste.
 */
#[CoversClass(PainelMasterMedController::class)]
#[CoversClass(AcoesDoPainelMasterMedController::class)]
final class ConfiguracoesMetricasEFinanceiroDoPainelMasterMedTest extends JusPrimeWebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $tenant;
    private \DateTimeImmutable $agora;
    private int $proximoId = 800;

    protected function setUp(): void
    {
        $this->agora = new \DateTimeImmutable();
        $this->iniciar(['ROLE_MASTER_MED']);
    }

    /** Abre a sessão de quem tem os papéis dados, com um cliente novo. */
    private function iniciar(array $papeis): User
    {
        static::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->tenant = new Tenant();
        $this->tenant->setName('Escritório P7b ' . uniqid());
        $this->em->persist($this->tenant);
        $perfil = new TenantRole();
        $perfil->setTenant($this->tenant);
        $perfil->setName('Advogado (a)');
        $perfil->setIsSystem(false);
        $this->em->persist($perfil);
        $user = new User();
        $user->setEmail(uniqid('p7b_med_') . '@test.com');
        $user->setFullName('Master Med Teste');
        $user->setRoles($papeis);
        $user->setIsActive(true);
        $user->setPassword('x');
        $this->em->persist($user);
        $vinculo = new UserTenant($user, $this->tenant);
        $vinculo->setTenantRole($perfil);
        $this->em->persist($vinculo);
        $this->em->flush();
        $this->logarComTenant($this->client, $user, $this->tenant);

        return $user;
    }

    private function conta(string $nome, SituacaoDaConta $situacao = SituacaoDaConta::Ativa): MedConta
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
            $this->agora->modify('-60 days'),
            null,
        ), $this->agora, $this->agora);
        $this->em->persist($conta);

        return $conta;
    }

    /** Um fato de visitas de `$diasAtras` dias atrás (0 = hoje). */
    private function visitas(MedConta $conta, int $diasAtras, OrigemDaVisita $origem, int $visitas, int $contatos): void
    {
        $this->em->persist(new MedSiteDoDia($conta, $this->agora->modify('-' . $diasAtras . ' days')->setTime(0, 0), $origem, $this->agora, $this->agora, $this->agora, $visitas, $contatos));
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

    // ---------------------------------------------------------------- Métricas

    private function cenarioDeMetricas(): void
    {
        $ana = $this->conta('Ana Lima');
        $this->visitas($ana, 0, OrigemDaVisita::Instagram, 100, 5);
        $this->visitas($ana, 29, OrigemDaVisita::Google, 50, 2);
        $this->visitas($ana, 10, OrigemDaVisita::Whatsapp, 20, 1);
        $this->visitas($ana, 30, OrigemDaVisita::Facebook, 1000, 400);
        $this->visitas($ana, -1, OrigemDaVisita::Facebook, 1000, 400);
        $caio = $this->conta('Caio Prado', SituacaoDaConta::EmTeste);
        $dora = $this->conta('Dora Suspensa', SituacaoDaConta::Suspensa);
        $this->visitas($dora, 1, OrigemDaVisita::Site, 500, 50);
        $this->conta('Zeca Excluido', SituacaoDaConta::ExcluidaEmQuarentena);
        $eva = $this->conta('Eva Empate');
        $this->visitas($eva, 2, OrigemDaVisita::Facebook, 10, 1);
        $this->visitas($eva, 3, OrigemDaVisita::Site, 10, 0);
        $this->visitas($eva, 4, OrigemDaVisita::Outro, 5, 0);
        $gil = $this->conta('Gil Zerado');
        $this->visitas($gil, 1, OrigemDaVisita::Site, 0, 0);
        $hugo = $this->conta('Hugo Um So');
        $this->visitas($hugo, 5, OrigemDaVisita::Whatsapp, 8, 9);
        $this->em->flush();
        unset($caio);
    }

    /** @return array<string, array<int, string>> nome do médico => [visitas, conversão, origem, privacidade] (textos das 4 colunas) */
    private function linhasDeMetricas(Crawler $tela): array
    {
        $saida = [];
        foreach ($tela->filter('section[data-mmed-secao="metr"] > .mmed-card > .mmed-tr.mmed-gdes') as $no) {
            $linha = new Crawler($no);
            $celulas = $linha->filter(':scope > span');
            self::assertCount(5, $celulas, 'arranjo do desenho: 5 colunas, filhos diretos da linha');
            $nome = self::limpo($celulas->eq(0)->filter('.mmed-nm-txt > b')->text());
            $saida[$nome] = array_map(static fn (int $i): string => self::limpo(strip_tags(str_replace('<', ' <', $celulas->eq($i)->html()))), [1, 2, 3, 4]);
        }

        return $saida;
    }

    #[TestDox('Métricas: uma linha por conta viva não suspensa, grade do desenho e selo "Sem rastreio sensível"')]
    public function testMetricasLinhasEArranjo(): void
    {
        $this->cenarioDeMetricas();
        $tela = $this->abrir();

        $cabecalho = $tela->filter('section[data-mmed-secao="metr"] > .mmed-card > .mmed-th.mmed-gdes > span');
        self::assertSame(['MÉDICO', 'VISITAS', 'CONVERSÃO', 'ORIGEM', 'PRIVACIDADE'], array_map(static fn (int $i): string => self::limpo($cabecalho->eq($i)->text()), range(0, 4)));
        $linhas = $this->linhasDeMetricas($tela);
        self::assertSame(['Ana Lima', 'Caio Prado', 'Eva Empate', 'Gil Zerado', 'Hugo Um So'], array_keys($linhas), 'suspensa e excluída ficam de fora');
        foreach ($linhas as $celulas) {
            self::assertSame('Sem rastreio sensível', $celulas[3]);
        }
        $primeira = $tela->filter('section[data-mmed-secao="metr"] > .mmed-card > .mmed-tr')->eq(0)->filter(':scope > span');
        self::assertSame('Médico', $primeira->eq(0)->attr('data-r'));
        self::assertSame('Visitas', $primeira->eq(1)->attr('data-r'));
        self::assertSame('Conversão', $primeira->eq(2)->attr('data-r'));
        self::assertSame('Origem', $primeira->eq(3)->attr('data-r'));
        self::assertSame('Privacidade', $primeira->eq(4)->attr('data-r'));
    }

    #[TestDox('Métricas: soma dos 30 dias terminados hoje (hoje menos 29 entra, menos 30 e dia futuro não), conversão, no máximo 100%, com vírgula e uma casa')]
    public function testMetricasSomaEConversao(): void
    {
        $this->cenarioDeMetricas();

        $linhas = $this->linhasDeMetricas($this->abrir());

        self::assertSame('170 visitas em 30 dias', $linhas['Ana Lima'][0]);
        self::assertSame('4,7% viram contato', $linhas['Ana Lima'][1], '8 contatos em 170 visitas');
        self::assertSame('8 visitas em 30 dias', $linhas['Hugo Um So'][0]);
        self::assertSame('100,0% viram contato', $linhas['Hugo Um So'][1]);
        self::assertSame('4,0% viram contato', $linhas['Eva Empate'][1], '1 contato em 25 visitas');
    }

    #[TestDox('Métricas: as duas maiores origens, "google" vira "busca", empate pela ordem fixa do enum')]
    public function testMetricasOrigem(): void
    {
        $this->cenarioDeMetricas();

        $linhas = $this->linhasDeMetricas($this->abrir());

        self::assertSame('Instagram e busca', $linhas['Ana Lima'][2], 'instagram 100, busca 50, whatsapp 20');
        self::assertSame('Site e Facebook', $linhas['Eva Empate'][2], 'site e facebook empatam em 10: site vem antes no enum; a terceira (5) fica de fora');
        self::assertSame('WhatsApp', $linhas['Hugo Um So'][2]);
    }

    #[TestDox('Métricas: conta sem fato nos 30 dias mostra "-" e "sem visita registrada em 30 dias", nunca "0%"; com fato zerado, conversão "-"')]
    public function testMetricasSemFato(): void
    {
        $this->cenarioDeMetricas();
        $tela = $this->abrir();

        $linhas = $this->linhasDeMetricas($tela);

        self::assertSame(['- sem visita registrada em 30 dias', '-', '-', 'Sem rastreio sensível'], $linhas['Caio Prado']);
        self::assertSame(['0 visitas em 30 dias', '-', '-', 'Sem rastreio sensível'], $linhas['Gil Zerado']);
        self::assertDoesNotMatchRegularExpression('/(^|\s)0(,0)?%/u', self::limpo($tela->filter('section[data-mmed-secao="metr"]')->text()), 'nunca "0%"');
    }

    #[TestDox('Métricas: sem conta nessa condição, a casca vazia de antes (estado vazio, sem linha)')]
    public function testMetricasSemConta(): void
    {
        $dora = $this->conta('Dora Suspensa', SituacaoDaConta::Suspensa);
        $this->visitas($dora, 1, OrigemDaVisita::Site, 5, 1);
        $this->em->flush();

        $secao = $this->abrir()->filter('section[data-mmed-secao="metr"] > .mmed-card');

        self::assertCount(0, $secao->filter(':scope > .mmed-tr'));
        self::assertCount(1, $secao->filter(':scope > .mmed-vz[data-mmed-vazio]'));
        self::assertCount(1, $secao->filter(':scope > .mmed-sc'), 'a regra do produto segue fixa');
    }

    #[TestDox('Métricas: mais contas e mais fatos não mudam o número de consultas (sem N+1)')]
    public function testMetricasSemNMaisUm(): void
    {
        $this->cenarioDeMetricas();
        $this->abrir();
        $antes = $this->contarConsultas();

        for ($i = 0; $i < 4; ++$i) {
            $conta = $this->conta('Extra ' . $i);
            $this->visitas($conta, $i, OrigemDaVisita::Instagram, 10, 1);
            $this->visitas($conta, $i + 1, OrigemDaVisita::Google, 10, 1);
        }
        $this->em->flush();

        self::assertSame($antes, $this->contarConsultas());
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

    // ---------------------------------------------------------------- Configurações globais

    private function formulario(Crawler $tela): Crawler
    {
        return $tela->filter('section[data-mmed-secao="config"] > .mmed-card > form[data-mmed-configuracao]');
    }

    /** Envia o formulário como o navegador faria: o action e o token do próprio HTML, com os campos alterados. */
    private function salvar(array $campos = []): void
    {
        $formulario = $this->formulario($this->abrir());
        $base = [
            '_token' => $formulario->filter('input[name="_token"]')->attr('value'),
            'dominio' => 'bluejus.com.br', 'modelo' => 'fabrica', 'armazenamento' => '2', 'usuarios' => '3', 'agenda' => 'fechada',
            'exige_questionario' => '1', 'exige_crm' => '1',
        ];
        $envio = $campos + $base;
        foreach ($envio as $nome => $valor) {
            if ($valor === null) {
                unset($envio[$nome]);
            }
        }
        $this->client->request('POST', (string) $formulario->attr('action'), $envio);
    }

    private function linhasSalvas(): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM med_configuracao');
    }

    #[TestDox('Configurações: sem linha salva mostram o padrão e a frase simples; os campos estão ligados a um POST de verdade')]
    public function testConfiguracaoPadrao(): void
    {
        $formulario = $this->formulario($this->abrir());

        self::assertCount(1, $formulario);
        self::assertSame('/master/med/configuracoes', $formulario->attr('action'));
        self::assertSame('post', strtolower((string) $formulario->attr('method')));
        self::assertNotSame('', (string) $formulario->filter('input[name="_token"]')->attr('value'));
        $campos = $formulario->filter(':scope > .mmed-sc > .mmed-g2 > .mmed-f');
        self::assertCount(6, $campos, 'domínio, modelo, armazenamento, usuários, agenda e travas, filhos diretos da grade');
        self::assertSame('bluejus.com.br', $formulario->filter('input[name="dominio"]')->attr('value'));
        self::assertSame('Cada conta publica em nome.bluejus.com.br', self::limpo($campos->eq(0)->filter('small')->text()));
        self::assertSame('fabrica', $formulario->filter('select[name="modelo"] option[selected]')->attr('value'));
        self::assertSame('2', $formulario->filter('select[name="armazenamento"] option[selected]')->attr('value'));
        self::assertSame('3', $formulario->filter('select[name="usuarios"] option[selected]')->attr('value'));
        self::assertSame('fechada', $formulario->filter('select[name="agenda"] option[selected]')->attr('value'));
        self::assertSame(['1', '1'], [$formulario->filter('input[name="exige_questionario"][checked]')->attr('value'), $formulario->filter('input[name="exige_crm"][checked]')->attr('value')]);
        self::assertCount(0, $formulario->filter('[disabled]'), 'nada desativado');
        $rodape = $formulario->filter(':scope > .mmed-rod');
        self::assertSame('Nenhuma configuração salva ainda. Os campos mostram o padrão sugerido.', self::limpo($rodape->filter(':scope > [data-mmed-config-padrao]')->text()));
        self::assertSame('Salvar configurações', self::limpo($rodape->filter(':scope > button[type="submit"]')->text()));
        self::assertCount(0, $formulario->filter('[data-mmed-config-salva]'));
    }

    #[TestDox('Configurações: salvar grava a linha, volta 303 para a aba config, mostra o aviso e "Salvo em ... por ..." no lugar do #ok')]
    public function testConfiguracaoSalva(): void
    {
        $this->salvar(['armazenamento' => '5', 'agenda' => 'aberta', 'exige_crm' => '0', 'dominio' => 'Sites.Exemplo.com.br']);

        self::assertResponseStatusCodeSame(303);
        self::assertSame('/master/med#sec=config', $this->client->getResponse()->headers->get('Location'));
        self::assertSame(1, $this->linhasSalvas());
        $tela = $this->abrir();
        self::assertSame('Configurações guardadas no BlueJus. Aguardando o Med.', self::limpo($tela->filter('.mmed-page > .mmed-toast.mmed-toast-ok[role="status"] > span')->text()));
        $quando = new \DateTimeImmutable((string) static::getContainer()->get(Connection::class)->fetchOne('SELECT salva_em FROM med_configuracao'));
        $formulario = $this->formulario($tela);
        self::assertSame(
            'Salvo em ' . $quando->format('d/m/Y') . ' às ' . $quando->format('H:i') . ' por Master Med Teste. Guardado no BlueJus, aguardando o Med.',
            self::limpo($formulario->filter(':scope > .mmed-rod > [data-mmed-config-salva]')->text()),
        );
        self::assertCount(0, $formulario->filter('[data-mmed-config-padrao]'));
        self::assertSame('sites.exemplo.com.br', $formulario->filter('input[name="dominio"]')->attr('value'));
        self::assertSame('Cada conta publica em nome.sites.exemplo.com.br', self::limpo($formulario->filter('.mmed-g2 > .mmed-f')->eq(0)->filter('small')->text()));
        self::assertSame('5', $formulario->filter('select[name="armazenamento"] option[selected]')->attr('value'));
        self::assertSame('aberta', $formulario->filter('select[name="agenda"] option[selected]')->attr('value'));
        self::assertCount(1, $formulario->filter('input[name="exige_questionario"][checked]'));
        self::assertCount(0, $formulario->filter('input[name="exige_crm"][checked]'), 'trava desligada');
    }

    #[TestDox('Configurações: o indicador "Sites publicados" segue em bluejus.com.br (regra 8: só vale depois que o Med confirmar)')]
    public function testIndicadorDeSitesNaoSegueODominioSalvo(): void
    {
        $this->conta('Ana Lima');
        $this->em->flush();
        $this->salvar(['dominio' => 'sites.exemplo.com.br']);

        $tela = $this->abrir();

        self::assertStringContainsString('em bluejus.com.br', self::limpo($tela->filter('[data-mmed-kpi="sites"]')->text()));
        self::assertStringNotContainsString('sites.exemplo.com.br', self::limpo($tela->filter('[data-mmed-kpi="sites"]')->text()));
    }

    #[TestDox('Configurações: o primeiro salvamento grava o padrão; salvar de novo sem mudar nada não cria linha e avisa "Nada mudou."')]
    public function testConfiguracaoNadaMudou(): void
    {
        $this->salvar();

        self::assertResponseStatusCodeSame(303);
        self::assertSame(1, $this->linhasSalvas());
        $this->salvar();
        self::assertSame(1, $this->linhasSalvas());
        self::assertSame('Nada mudou.', self::limpo($this->abrir()->filter('.mmed-page > .mmed-toast.mmed-toast-ok > span')->text()));

        $this->salvar(['armazenamento' => '1']);
        $this->abrir();
        $this->salvar(['armazenamento' => '1']);
        self::assertSame(2, $this->linhasSalvas());
    }

    #[TestDox('Configurações: domínio vazio mantém o vigente')]
    public function testConfiguracaoDominioVazio(): void
    {
        $this->salvar(['dominio' => 'sites.exemplo.com.br']);
        $this->abrir();
        $this->salvar(['dominio' => '', 'armazenamento' => '5']);

        self::assertSame(2, $this->linhasSalvas());
        self::assertSame('sites.exemplo.com.br', static::getContainer()->get(Connection::class)->fetchOne('SELECT dominio FROM med_configuracao ORDER BY id DESC LIMIT 1'));
    }

    /** @return iterable<string, array{array<string, ?string>, string}> */
    public static function valoresInvalidos(): iterable
    {
        yield 'domínio com esquema' => [['dominio' => 'https://bluejus.com.br'], 'O domínio dos sites não é válido. Use só o nome do domínio, como bluejus.com.br.'];
        yield 'domínio com caminho' => [['dominio' => 'bluejus.com.br/painel'], 'O domínio dos sites não é válido. Use só o nome do domínio, como bluejus.com.br.'];
        yield 'domínio sem ponto' => [['dominio' => 'localhost'], 'O domínio dos sites não é válido. Use só o nome do domínio, como bluejus.com.br.'];
        yield 'modelo fora da lista' => [['modelo' => 'hack'], 'Escolha um modelo da lista.'];
        yield 'armazenamento fora da lista' => [['armazenamento' => '7'], 'Escolha 1, 2 ou 5 GB de armazenamento.'];
        yield 'usuários fora da lista' => [['usuarios' => '9'], 'Escolha 2, 3 ou 5 usuários por conta.'];
        yield 'trava ausente no pedido' => [['exige_crm' => null], 'Faltaram as travas de publicação no pedido. Recarregue a página e tente de novo.'];
        yield 'agenda fora da lista' => [['agenda' => 'tanto-faz'], 'Escolha agenda fechada ou aberta.'];
    }

    /** @param array<string, ?string> $campos */
    #[\PHPUnit\Framework\Attributes\DataProvider('valoresInvalidos')]
    #[TestDox('Configurações: valor recusado ($mensagem), toast de erro e nada gravado')]
    public function testConfiguracaoRecusa(array $campos, string $mensagem): void
    {
        $this->salvar($campos);

        self::assertResponseStatusCodeSame(303);
        self::assertSame(0, $this->linhasSalvas());
        $toast = $this->abrir()->filter('.mmed-page > .mmed-toast.mmed-toast-erro[role="alert"]');
        self::assertSame($mensagem, self::limpo($toast->filter(':scope > span')->text()));
    }

    #[TestDox('Configurações: CSRF errado recusa com toast de erro e nada é gravado')]
    public function testConfiguracaoCsrf(): void
    {
        $this->client->request('POST', '/master/med/configuracoes', ['_token' => 'forjado', 'armazenamento' => '5', 'dominio' => 'bluejus.com.br', 'modelo' => 'fabrica', 'usuarios' => '3', 'agenda' => 'fechada']);

        self::assertResponseStatusCodeSame(303);
        self::assertSame(0, $this->linhasSalvas());
        self::assertSame('Não foi possível confirmar o pedido. Recarregue a página e tente de novo.', self::limpo($this->abrir()->filter('.mmed-page > .mmed-toast.mmed-toast-erro > span')->text()));
    }

    #[TestDox('Configurações: guarda. Master do BlueJus e Master Med passam; usuário comum 403; anônimo vai ao login; GET é 405')]
    public function testConfiguracaoGuarda(): void
    {
        $this->client->request('GET', '/master/med/configuracoes');
        self::assertResponseStatusCodeSame(405);
        $this->client->request('POST', '/master/med/configuracoes', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(303, 'Master Med passa pela guarda');

        $this->iniciar(['ROLE_SUPER_ADMIN']);
        $this->client->request('POST', '/master/med/configuracoes', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(303, 'Master do BlueJus passa');

        $this->iniciar(['ROLE_USER']);
        $this->client->request('POST', '/master/med/configuracoes', ['_token' => 'x', 'armazenamento' => '5']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->linhasSalvas());

        static::ensureKernelShutdown();
        $anonimo = static::createClient();
        $anonimo->request('POST', '/master/med/configuracoes', ['_token' => 'x']);
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $anonimo->getResponse()->headers->get('Location'));
    }

    #[TestDox('Configurações e Métricas: a aba não tem travessão')]
    public function testSemTravessao(): void
    {
        $this->cenarioDeMetricas();
        $this->salvar(['armazenamento' => '5']);
        $html = $this->abrir()->filter('.mmed-page')->outerHtml();

        self::assertStringNotContainsString('—', $html);
        self::assertStringNotContainsString('–', $html);
    }

    // ---------------------------------------------------------------- Financeiro

    private function lancarCusto(CategoriaDeCusto $categoria, int $centavos, ?string $mes = null): void
    {
        $this->em->persist(new LancamentoDeCusto($mes ?? $this->agora->format('Y-m'), $categoria, $centavos, OrigemDoCusto::Estimado, null, null, $this->agora));
        $this->em->flush();
    }

    /** @return array<string, string> receita, ajustes, custo e resultado, o valor de cada número */
    private function numerosDoFinanceiro(Crawler $tela): array
    {
        $saida = [];
        foreach (['receita', 'ajustes', 'custo', 'resultado'] as $k) {
            $saida[$k] = self::limpo($tela->filter('section[data-mmed-secao="fin"] > .mmed-kp > [data-mmed-kpi="fin-' . $k . '"] > b')->text());
        }

        return $saida;
    }

    #[TestDox('Financeiro: sem lançamento Med, custo e resultado são R$ 0,00')]
    public function testFinanceiroSemCusto(): void
    {
        self::assertSame(['receita' => 'R$ 0,00', 'ajustes' => 'R$ 0,00', 'custo' => 'R$ 0,00', 'resultado' => 'R$ 0,00'], $this->numerosDoFinanceiro($this->abrir()));
    }

    #[TestDox('Financeiro: custo é a soma dos lançamentos Med do mês corrente; resultado negativo com sinal de menos; outras categorias e outros meses ficam fora')]
    public function testFinanceiroComCusto(): void
    {
        $this->lancarCusto(CategoriaDeCusto::Med, 7000);
        $this->lancarCusto(CategoriaDeCusto::Med, 5000);
        $this->lancarCusto(CategoriaDeCusto::Hospedagem, 99900);
        $this->lancarCusto(CategoriaDeCusto::Med, 80000, $this->agora->modify('first day of last month')->format('Y-m'));

        $tela = $this->abrir();

        self::assertSame(['receita' => 'R$ 0,00', 'ajustes' => 'R$ 0,00', 'custo' => 'R$ 120,00', 'resultado' => '-R$ 120,00'], $this->numerosDoFinanceiro($tela));
        self::assertSame('lançado em Custos, em ' . self::mesCorrenteEscrito() . ' · a confirmar com o T.I.', self::limpo($tela->filter('section[data-mmed-secao="fin"] > .mmed-kp > [data-mmed-kpi="fin-custo"] > span')->text()));
    }

    #[TestDox('Financeiro: por conta o custo segue "-" (sem rateio), mesmo com lançamento Med')]
    public function testFinanceiroPorContaSegueSemCusto(): void
    {
        $this->conta('Ana Lima');
        $this->em->flush();
        $this->lancarCusto(CategoriaDeCusto::Med, 12000);

        $linha = $this->abrir()->filter('section[data-mmed-secao="fin"] > .mmed-card > .mmed-tr')->eq(0)->filter(':scope > span');

        self::assertSame('-', self::limpo($linha->eq(2)->filter('b')->text()));
        self::assertSame('Custo estimado', $linha->eq(2)->attr('data-r'));
    }

    private static function mesCorrenteEscrito(): string
    {
        $meses = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

        return $meses[(int) date('n') - 1] . ' de ' . date('Y');
    }
}
