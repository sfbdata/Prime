<?php

declare(strict_types=1);

namespace App\Tests\Master\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Indicacao\Entity\Indicacao;
use App\Master\Controller\RecompensasDoMasterController;
use App\Master\Entity\ConfiguracaoGlobal;
use App\Recompensa\Entity\MovimentoDoCaixa;
use App\Recompensa\Service\ReceitaRecorrenteDoMes;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;

/**
 * Caixa de recompensas do Master (pedido M10.3, 01/12/2026; desenho 05 Perfis 1.2 VS 03.11.26): o `caixa` do GET, o
 * Aporte, o repasse da receita do mês (calculado no servidor), o percentual do repasse automático, a trava da baixa
 * acima do saldo do caixa e a saída gravada a cada pagamento, mais o arranjo do bloco na tela.
 */
#[CoversClass(RecompensasDoMasterController::class)]
final class CaixaDeRecompensasDoMasterTest extends JusPrimeWebTestCase
{
    private const TOKEN = 'TOKEN_' . RecompensasDoMasterController::TOKEN;
    private const CPF = '529.982.247-25';
    private const CHAVE_A = 'aaaaaaaa-1111-4000-8000-000000000001';
    private const CHAVE_B = 'bbbbbbbb-1111-4000-8000-000000000002';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    /** A receita recorrente de hoje que a fonte devolve (a conta real depende de contas ativas, provada na Custos). */
    private object $receita;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        static::getContainer()->set('security.csrf.token_storage', new class () implements ClearableTokenStorageInterface {
            public function getToken(string $tokenId): string
            {
                return 'TOKEN_' . $tokenId;
            }

            public function setToken(string $tokenId, string $token): void
            {
            }

            public function removeToken(string $tokenId): ?string
            {
                return null;
            }

            public function hasToken(string $tokenId): bool
            {
                return true;
            }

            public function clear(): void
            {
            }
        });
        $this->receita = new class () extends ReceitaRecorrenteDoMes {
            public int $valor = 0;

            public function __construct()
            {
            }

            public function centavos(): int
            {
                return $this->valor;
            }
        };
        static::getContainer()->set(ReceitaRecorrenteDoMes::class, $this->receita);
    }

    #[TestDox('o GET traz o caixa: sem movimento, saldo zero, 20% de padrão, sem falta e a receita de hoje com o repasse que o botão faria')]
    public function testCaixaVazio(): void
    {
        $this->entrarComoMaster();
        $this->receita->valor = 50000;

        $this->client->request('GET', '/master/recompensas');

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['saldoCentavos' => 0, 'aPagarCentavos' => 0, 'falta' => false, 'pct' => 20, 'receitaCentavos' => 50000, 'repasseCentavos' => 10000, 'movimentos' => []],
            $this->json()['caixa'],
        );
    }

    /** @return iterable<string, array{string, int}> */
    public static function valoresDeAporte(): iterable
    {
        yield 'com milhar e vírgula' => ['1.234,56', 123456];
        yield 'com ponto decimal' => ['1234.56', 123456];
        yield 'inteiro' => ['500', 50000];
    }

    #[DataProvider('valoresDeAporte')]
    #[TestDox('aporte: soma ao saldo, entra nos movimentos com a origem padrão e deixa trilha de plataforma (sem escritório)')]
    public function testAporte(string $valor, int $centavos): void
    {
        $master = $this->entrarComoMaster();

        $this->enviarJson('POST', '/master/recompensas/caixa/aporte', ['valor' => $valor]);

        self::assertResponseIsSuccessful();
        $caixa = $this->json()['caixa'];
        self::assertSame($centavos, $caixa['saldoCentavos']);
        self::assertSame([null, null], [$caixa['receitaCentavos'], $caixa['repasseCentavos']], 'só o GET e o repasse medem a receita');
        self::assertSame([['descricao' => 'Aporte do Master', 'tipo' => 'entrada', 'valorCentavos' => $centavos]], array_map(static fn (array $m): array => ['descricao' => $m['descricao'], 'tipo' => $m['tipo'], 'valorCentavos' => $m['valorCentavos']], $caixa['movimentos']));
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T/', $caixa['movimentos'][0]['em']);
        $linha = $this->em->getConnection()->fetchAssociative('SELECT tipo, origem, valor_centavos, criado_por_id, indicador_id FROM recompensa_caixa_movimento');
        self::assertSame(['entrada', 'aporte', $centavos, $master->getId(), null], array_values($linha));
        $auditoria = $this->em->getConnection()->fetchFirstColumn('SELECT tenant_id FROM audit_log WHERE entity_class = ? AND actor_user_id = ?', [MovimentoDoCaixa::class, $master->getId()]);
        self::assertNotEmpty($auditoria, 'o aporte entra no audit_log');
        self::assertSame([null], array_values(array_unique($auditoria)), 'no escopo de plataforma, sem escritório');
    }

    #[TestDox('aporte com origem escrita guarda a origem; os seis últimos movimentos vêm do mais novo para o mais antigo')]
    public function testSeisUltimosMovimentos(): void
    {
        $this->entrarComoMaster();
        foreach (range(1, 8) as $n) {
            $this->enviarJson('POST', '/master/recompensas/caixa/aporte', ['valor' => (string) $n, 'descricao' => 'Verba ' . $n]);
            self::assertResponseIsSuccessful();
        }

        $caixa = $this->json()['caixa'];

        self::assertSame(3600, $caixa['saldoCentavos'], 'o saldo soma os 8, não só os 6 da tela');
        self::assertSame(['Verba 8', 'Verba 7', 'Verba 6', 'Verba 5', 'Verba 4', 'Verba 3'], array_column($caixa['movimentos'], 'descricao'));
    }

    /** @return iterable<string, array{mixed}> */
    public static function aportesInvalidos(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negativo' => ['-10,00'];
        yield 'texto' => ['abc'];
        yield 'vazio' => [''];
        yield 'ausente' => [null];
        yield 'acima do teto' => ['10.000.000,00'];
    }

    #[DataProvider('aportesInvalidos')]
    #[TestDox('aporte com valor inválido: 422 com a mensagem e nada é gravado')]
    public function testAporteInvalido(mixed $valor): void
    {
        $this->entrarComoMaster();

        $this->enviarJson('POST', '/master/recompensas/caixa/aporte', ['valor' => $valor]);

        self::assertResponseStatusCodeSame(422);
        self::assertNotSame('', $this->json()['erro']);
        self::assertSame(0, $this->totalDeMovimentos());
    }

    #[TestDox('aporte com origem de mais de 255 caracteres e corpo que não é JSON: 422, nada gravado')]
    public function testAporteOutrasRecusas(): void
    {
        $this->entrarComoMaster();

        $this->enviarJson('POST', '/master/recompensas/caixa/aporte', ['valor' => '10', 'descricao' => str_repeat('a', 256)]);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', '/master/recompensas/caixa/aporte', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => self::TOKEN], content: 'isto não é json');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->totalDeMovimentos());
    }

    #[TestDox('repassar receita do mês: o servidor calcula 20% da receita de hoje, soma ao saldo e descreve "20% da receita do mês"')]
    public function testRepasseDaReceita(): void
    {
        $master = $this->entrarComoMaster();
        $this->receita->valor = 99900;

        $this->enviarJson('POST', '/master/recompensas/caixa/receita');

        self::assertResponseIsSuccessful();
        $caixa = $this->json()['caixa'];
        self::assertSame([19980, 99900, 19980], [$caixa['saldoCentavos'], $caixa['receitaCentavos'], $caixa['repasseCentavos']]);
        self::assertSame([['20% da receita do mês', 'entrada', 19980]], array_map(static fn (array $m): array => [$m['descricao'], $m['tipo'], $m['valorCentavos']], $caixa['movimentos']));
        $linha = $this->em->getConnection()->fetchAssociative('SELECT origem, criado_por_id FROM recompensa_caixa_movimento');
        self::assertSame(['receita_do_mes', $master->getId()], array_values($linha));
        self::assertNotEmpty($this->em->getConnection()->fetchFirstColumn('SELECT 1 FROM audit_log WHERE entity_class = ? AND actor_user_id = ?', [MovimentoDoCaixa::class, $master->getId()]));
    }

    #[TestDox('o valor do repasse nunca vem do navegador: um corpo com "valor" é ignorado')]
    public function testRepasseIgnoraOCorpo(): void
    {
        $this->entrarComoMaster();
        $this->receita->valor = 10000;

        $this->enviarJson('POST', '/master/recompensas/caixa/receita', ['valor' => '999999,00', 'percentual' => 100]);

        self::assertResponseIsSuccessful();
        self::assertSame(2000, $this->json()['caixa']['saldoCentavos']);
    }

    #[TestDox('repassar sem receita no mês: 422 "Sem receita no mês para repassar." e nada gravado')]
    public function testRepasseSemReceita(): void
    {
        $this->entrarComoMaster();
        $this->receita->valor = 0;

        $this->enviarJson('POST', '/master/recompensas/caixa/receita');

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Sem receita no mês para repassar.', $this->json()['erro']);
        self::assertSame(0, $this->totalDeMovimentos());
    }

    #[TestDox('percentual do repasse automático: grava em configuração global, vale no GET e no repasse, e entra na auditoria de plataforma')]
    public function testPercentual(): void
    {
        $master = $this->entrarComoMaster();
        $this->receita->valor = 100000;

        $this->enviarJson('POST', '/master/recompensas/caixa/repasse', ['percentual' => 35]);

        self::assertResponseIsSuccessful();
        self::assertSame([35, 35000], [$this->json()['caixa']['pct'], $this->json()['caixa']['repasseCentavos']]);
        self::assertSame('35', $this->em->getConnection()->fetchOne("SELECT valores ->> 'indicacao.repassePercent' FROM configuracao_global WHERE id = 1"));
        $auditoria = $this->em->getConnection()->fetchFirstColumn('SELECT tenant_id FROM audit_log WHERE entity_class = ? AND actor_user_id = ?', [ConfiguracaoGlobal::class, $master->getId()]);
        self::assertNotEmpty($auditoria, 'a troca do percentual entra no audit_log');
        self::assertSame([null], array_values(array_unique($auditoria)));

        $this->enviarJson('POST', '/master/recompensas/caixa/receita');
        self::assertSame(35000, $this->json()['caixa']['saldoCentavos']);
        self::assertSame('35% da receita do mês', $this->json()['caixa']['movimentos'][0]['descricao']);
    }

    #[TestDox('percentual 0 vale (o repasse fica em zero e recusa) e 100 também')]
    public function testPercentualNosExtremos(): void
    {
        $this->entrarComoMaster();
        $this->receita->valor = 100000;

        $this->enviarJson('POST', '/master/recompensas/caixa/repasse', ['percentual' => 0]);
        self::assertResponseIsSuccessful();
        self::assertSame([0, 0], [$this->json()['caixa']['pct'], $this->json()['caixa']['repasseCentavos']]);
        $this->enviarJson('POST', '/master/recompensas/caixa/receita');
        self::assertResponseStatusCodeSame(422);

        $this->enviarJson('POST', '/master/recompensas/caixa/repasse', ['percentual' => 100]);
        self::assertResponseIsSuccessful();
        self::assertSame(100000, $this->json()['caixa']['repasseCentavos']);
    }

    /** @return iterable<string, array{mixed}> */
    public static function percentuaisInvalidos(): iterable
    {
        yield 'acima de 100' => [101];
        yield 'negativo' => [-1];
        yield 'decimal' => ['12,5'];
        yield 'texto' => ['muito'];
        yield 'ausente' => [null];
    }

    #[DataProvider('percentuaisInvalidos')]
    #[TestDox('percentual fora de 0 a 100 (ou que não é inteiro): 422 e o percentual gravado não muda')]
    public function testPercentualInvalido(mixed $percentual): void
    {
        $this->entrarComoMaster();
        $this->enviarJson('POST', '/master/recompensas/caixa/repasse', ['percentual' => 40]);
        self::assertResponseIsSuccessful();

        $this->enviarJson('POST', '/master/recompensas/caixa/repasse', ['percentual' => $percentual]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Informe um percentual inteiro de 0 a 100.', $this->json()['erro']);
        $this->client->request('GET', '/master/recompensas');
        self::assertSame(40, $this->json()['caixa']['pct']);
    }

    #[TestDox('quem não é Master recebe 403 nas três rotas do caixa e nada é gravado')]
    public function testSoOMasterMexeNoCaixa(): void
    {
        $this->entrarComoPrimarioDeEscritorio();

        $this->enviarJson('POST', '/master/recompensas/caixa/aporte', ['valor' => '10']);
        self::assertResponseStatusCodeSame(403);
        $this->enviarJson('POST', '/master/recompensas/caixa/receita');
        self::assertResponseStatusCodeSame(403);
        $this->enviarJson('POST', '/master/recompensas/caixa/repasse', ['percentual' => 50]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/master/recompensas');
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->totalDeMovimentos());
        self::assertNull($this->em->getConnection()->fetchOne("SELECT valores ->> 'indicacao.repassePercent' FROM configuracao_global WHERE id = 1") ?: null);
    }

    #[TestDox('CSRF errado: 403 nas três rotas do caixa e nada é gravado')]
    public function testCsrfErrado(): void
    {
        $this->entrarComoMaster();
        $this->receita->valor = 10000;

        foreach (['aporte' => ['valor' => '10'], 'receita' => [], 'repasse' => ['percentual' => 50]] as $rota => $corpo) {
            $this->client->request('POST', '/master/recompensas/caixa/' . $rota, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'errado'], content: (string) json_encode($corpo));
            self::assertResponseStatusCodeSame(403, $rota);
        }
        self::assertSame(0, $this->totalDeMovimentos());
    }

    #[TestDox('pagar com o caixa sem saldo: 422 "Caixa de recompensas insuficiente (saldo R$ 0,00)..." e nenhum pagamento é gravado')]
    public function testBaixaComCaixaVazio(): void
    {
        $this->entrarComoMaster();
        $ana = $this->indicadoraLiberada();

        $this->baixar($ana, '4,00', self::CHAVE_A);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Caixa de recompensas insuficiente (saldo R$ 0,00). Faça um aporte antes de pagar.', $this->json()['erro']);
        self::assertSame(0, $this->totalDePagamentos());
        self::assertSame(0, $this->totalDeMovimentos());
    }

    #[TestDox('pagar acima do saldo do caixa (mas dentro do saldo do indicador) recusa com o saldo do caixa; até o saldo passa')]
    public function testBaixaAcimaDoCaixa(): void
    {
        $this->entrarComoMaster();
        $ana = $this->indicadoraLiberada();
        $this->enviarJson('POST', '/master/recompensas/caixa/aporte', ['valor' => '3,00']);

        $this->baixar($ana, '3,01', self::CHAVE_A);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Caixa de recompensas insuficiente (saldo R$ 3,00). Faça um aporte antes de pagar.', $this->json()['erro']);
        self::assertSame(0, $this->totalDePagamentos());

        $this->baixar($ana, '3,00', self::CHAVE_A);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->totalDePagamentos());
        self::assertSame(0, $this->json()['caixa']['saldoCentavos']);
    }

    #[TestDox('o saldo do caixa vem depois das regras do indicador: indicador bloqueado recebe a recusa dele, não a do caixa')]
    public function testRegrasDoIndicadorVemAntes(): void
    {
        $this->entrarComoMaster();
        $ana = $this->indicadoraLiberada();
        $this->enviarJson('POST', '/master/recompensas/usuarios/' . $ana->getId() . '/bloqueio', ['bloqueado' => true]);

        $this->baixar($ana, '1,00', self::CHAVE_A);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Recompensa bloqueada para este usuário.', $this->json()['erro']);
    }

    #[TestDox('pagar grava uma saída "Pagamento a <nome>" com o indicador, tira do saldo e repetir a chave não tira de novo')]
    public function testBaixaGravaASaida(): void
    {
        $master = $this->entrarComoMaster();
        $ana = $this->indicadoraLiberada();
        $this->enviarJson('POST', '/master/recompensas/caixa/aporte', ['valor' => '100,00']);

        $this->baixar($ana, '4,00', self::CHAVE_A, 'transferencia');
        self::assertResponseIsSuccessful();
        $this->baixar($ana, '4,00', self::CHAVE_A, 'transferencia');
        self::assertResponseIsSuccessful();

        $caixa = $this->json()['caixa'];
        self::assertSame([9600, 600], [$caixa['saldoCentavos'], $caixa['aPagarCentavos']], 'o saldo cai 4,00 uma vez só; a pagar é o saldo que sobrou ao indicador');
        self::assertFalse($caixa['falta']);
        self::assertSame(['Pagamento a Usuária do Caixa', 'saida', 400], [$caixa['movimentos'][0]['descricao'], $caixa['movimentos'][0]['tipo'], $caixa['movimentos'][0]['valorCentavos']]);
        $saidas = $this->em->getConnection()->fetchAllAssociative("SELECT origem, valor_centavos, indicador_id, criado_por_id FROM recompensa_caixa_movimento WHERE tipo = 'saida'");
        self::assertSame([['origem' => 'pagamento', 'valor_centavos' => 400, 'indicador_id' => $ana->getId(), 'criado_por_id' => $master->getId()]], $saidas);
    }

    #[TestDox('toda forma de pagamento sai do caixa, e a recusa do pagamento (valor acima do saldo do indicador) não grava saída')]
    public function testTodaFormaSaiDoCaixaERecusaNaoGrava(): void
    {
        $this->entrarComoMaster();
        $ana = $this->indicadoraLiberada();
        $this->enviarJson('POST', '/master/recompensas/caixa/aporte', ['valor' => '100,00']);

        $this->baixar($ana, '99,00', self::CHAVE_A);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('até o saldo de R$ 10,00', $this->json()['erro']);
        self::assertSame(0, $this->totalDeSaidas());

        foreach (['pix', 'transferencia', 'desconto_na_mensalidade', 'credito_de_espaco'] as $i => $forma) {
            $this->baixar($ana, '1,00', sprintf('cccccccc-1111-4000-8000-00000000000%d', $i), $forma);
            self::assertResponseIsSuccessful($forma);
        }
        self::assertSame(4, $this->totalDeSaidas());
        self::assertSame(9600, $this->json()['caixa']['saldoCentavos']);
    }

    #[TestDox('o caixa avisa a falta: saldo menor que o a pagar liga o aviso; um aporte que cobre o desliga')]
    public function testFalta(): void
    {
        $this->entrarComoMaster();
        $this->indicadoraLiberada();
        $this->enviarJson('POST', '/master/recompensas/caixa/aporte', ['valor' => '3,00']);

        self::assertSame([300, 1000, true], [$this->json()['caixa']['saldoCentavos'], $this->json()['caixa']['aPagarCentavos'], $this->json()['caixa']['falta']]);

        $this->enviarJson('POST', '/master/recompensas/caixa/aporte', ['valor' => '7,00']);
        self::assertFalse($this->json()['caixa']['falta']);
    }

    #[TestDox('a tela: o bloco do caixa é filho direto de .mrc, vem logo antes dos KPIs, traz as três colunas, as rotas e a janela do Aporte')]
    public function testArranjoDoBloco(): void
    {
        $this->entrarComoMaster();

        $crawler = $this->client->request('GET', '/master');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('div.mrc > div.mrc-cofre[data-mrc-cofre] + div.mrc-kpis[data-mrc-kpis]'), 'o caixa fica entre o aviso e os KPIs');
        self::assertCount(1, $crawler->filter('div.mrc > div.mrc-aviso[data-mrc-aviso] + div.mrc-cofre'));
        self::assertCount(1, $crawler->filter('div.mrc-cofre > div.mrc-cofre-saldo [data-mrc-cofre-saldo]'));
        self::assertCount(1, $crawler->filter('div.mrc-cofre > div.mrc-cofre-acoes > div.mrc-cofre-botoes > button[data-mrc-cofre-aporte] > i.bi-plus-lg'));
        self::assertCount(1, $crawler->filter('div.mrc-cofre > div.mrc-cofre-acoes > div.mrc-cofre-botoes > button[data-mrc-cofre-repassar] > i.bi-arrow-down-circle'));
        self::assertCount(1, $crawler->filter('div.mrc-cofre > div.mrc-cofre-acoes > label.mrc-cofre-pct > input[type="number"][min="0"][max="100"][data-mrc-cofre-pct]'));
        self::assertCount(1, $crawler->filter('div.mrc-cofre > div.mrc-cofre-movs [data-mrc-cofre-movs]'));
        self::assertSame('CAIXA DE RECOMPENSAS', trim($crawler->filter('div.mrc-cofre-saldo > div.mrc-cofre-rotulo')->text()));
        self::assertSame('MOVIMENTOS', trim($crawler->filter('div.mrc-cofre-movs > div.mrc-cofre-rotulo')->text()));
        self::assertStringContainsString('Repasse automático', $crawler->filter('label.mrc-cofre-pct')->text());
        self::assertStringContainsString('% das assinaturas e mensalidades regionais', $crawler->filter('label.mrc-cofre-pct')->text());
        self::assertCount(1, $crawler->filter('div.mrc > div.mrc-dlg-posicao[data-mrc-cof] > div.mrc-dlg[role="dialog"] input[data-mrc-cof-valor]'));
        $raiz = $crawler->filter('[data-mrc]');
        self::assertSame('/master/recompensas/caixa/aporte', $raiz->attr('data-url-caixa-aporte'));
        self::assertSame('/master/recompensas/caixa/receita', $raiz->attr('data-url-caixa-receita'));
        self::assertSame('/master/recompensas/caixa/repasse', $raiz->attr('data-url-caixa-repasse'));
    }

    /** Programa com 1 escritório para liberar, sem carência nem exigência de pasta: a conta ativa vale R$ 10,00 de saldo. */
    private function indicadoraLiberada(): User
    {
        $this->enviarJson('POST', '/master/recompensas/regras', ['ativo' => true, 'valor' => '10,00', 'minEscritorios' => 1, 'carenciaDias' => 0, 'alertaQtd' => 50, 'exigePasta' => false]);
        $ana = $this->usuario(['ROLE_USER']);
        $nova = $this->usuario(['ROLE_USER'], 'conta_nova_' . uniqid() . '@indicado-teste.com.br');
        $nova->setCreatedAt(new \DateTimeImmutable('-60 days'));
        $this->em->persist(Indicacao::porEmail($ana, null, $nova->getEmail(), null, new \DateTimeImmutable('-70 days')));
        $this->em->flush();
        $this->enviarJson('PUT', '/master/recompensas/usuarios/' . $ana->getId() . '/recebimento', ['nome' => 'Ana Indicadora', 'documento' => self::CPF, 'chavePix' => 'ana@pix.com']);
        self::assertResponseIsSuccessful();

        return $ana;
    }

    private function baixar(User $ana, string $valor, string $chave, string $forma = 'pix', string $token = self::TOKEN): void
    {
        $this->client->request(
            'POST',
            '/master/recompensas/usuarios/' . $ana->getId() . '/baixa',
            ['valor' => $valor, 'forma' => $forma, 'observacao' => 'Pago', 'chave' => $chave],
            [],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token],
        );
    }

    private function totalDeMovimentos(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM recompensa_caixa_movimento');
    }

    private function totalDeSaidas(): int
    {
        return (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM recompensa_caixa_movimento WHERE tipo = 'saida'");
    }

    private function totalDePagamentos(): int
    {
        return (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM lancamento_de_recompensa WHERE tipo = 'pago'");
    }

    private function entrarComoMaster(): User
    {
        $master = $this->usuario(['ROLE_SUPER_ADMIN', 'ROLE_MASTER_PRIMARIO']);
        $this->client->loginUser($master);
        $this->marcarTermosAceitos($this->client);

        return $master;
    }

    private function entrarComoPrimarioDeEscritorio(): void
    {
        $tenant = (new Tenant())->setName('Escritório do caixa ' . uniqid());
        $this->em->persist($tenant);
        $papel = (new TenantRole())->setTenant($tenant)->setName('Administrador do Escritório')->setIsSystem(true);
        $this->em->persist($papel);
        $user = $this->usuario(['ROLE_USER']);
        $this->em->persist((new UserTenant($user, $tenant))->setTenantRole($papel));
        $tenant->setCriadoPor($user);
        $this->em->flush();
        $this->logarComTenant($this->client, $user, $tenant);
    }

    /** @param list<string> $papeis */
    private function usuario(array $papeis, ?string $email = null): User
    {
        $u = new User();
        $u->setEmail($email ?? 'caixa_' . uniqid() . '@teste.com');
        $u->setFullName('Usuária do Caixa');
        $u->setPassword('x');
        $u->setRoles($papeis);
        $u->setIsActive(true);
        $this->em->persist($u);
        $this->em->flush();

        return $u;
    }

    /** @param array<string, mixed>|null $corpo */
    private function enviarJson(string $metodo, string $url, ?array $corpo = null): void
    {
        $this->client->request($metodo, $url, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_CSRF_TOKEN' => self::TOKEN,
        ], content: $corpo === null ? '' : (string) json_encode($corpo));
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 12, \JSON_THROW_ON_ERROR);
    }
}
