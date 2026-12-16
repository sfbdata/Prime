<?php

declare(strict_types=1);

namespace App\Tests\Integracao\Functional;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Integracao\Entity\IntegracaoFinblue;
use App\Integracao\Service\CodigoDeVinculo;
use App\Integracao\Service\TokenDoFinblue;
use App\Pasta\Entity\CadeadoDaPasta;
use App\Pasta\Entity\ModoDoCadeado;
use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\PastaProcesso;
use App\Processo\Entity\Processo;
use App\Tenant\Entity\PedidoDeExclusaoDeConta;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * API para o FinBlue (spec configuracoes-m8-secoes-e-finblue 4.1): vincular, pastas e desvincular, de servidor para
 * servidor, sem cookie nem sessão. Cobre todos os códigos de erro do contrato, o 429 com Retry-After, o token trocado,
 * o isolamento entre escritórios, o que nunca sai (segredo de justiça, cadeado, excluída) e a paginação.
 */
#[CoversNothing]
final class ApiDoFinblueTest extends JusPrimeWebTestCase
{
    private const CODIGO = 'ABCD2345';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $escritorio;
    private Tenant $outro;
    private User $primario;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->escritorio = $this->criarEscritorio('Escritório FinBlue ' . uniqid());
        $this->outro = $this->criarEscritorio('Outro Escritório ' . uniqid());
        $this->primario = new User();
        $this->primario->setEmail(uniqid('fb_') . '@test.com');
        $this->primario->setFullName('Primário FinBlue');
        $this->primario->setRoles(['ROLE_USER']);
        $this->primario->setIsActive(true);
        $this->primario->setPassword('x');
        $this->em->persist($this->primario);
        $this->em->flush();
    }

    #[TestDox('vincular: código certo (com hífen e minúsculo) devolve 200 com o token de 64 hex e o nome do escritório; o banco guarda só o resumo')]
    public function testVincularDevolveToken(): void
    {
        $this->comCodigo($this->escritorio, self::CODIGO);

        $r = $this->vincular(['codigo' => 'abcd-2345', 'organizacao' => ['id' => '77', 'nome' => 'Organização X']]);

        self::assertResponseStatusCodeSame(200);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $r['token']);
        self::assertSame(['nome' => $this->escritorio->getName()], $r['escritorio']);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame([], $this->client->getResponse()->headers->getCookies(), 'a API não abre sessão');
        $linha = $this->linha($this->escritorio);
        self::assertSame(TokenDoFinblue::resumo($r['token']), $linha['token_resumo']);
        self::assertSame('vinculado', $linha['estado']);
        self::assertSame('77', $linha['organizacao_id']);
        self::assertNull($linha['codigo_resumo']);
    }

    #[TestDox('vincular: o mesmo código não serve duas vezes (400 codigo_invalido)')]
    public function testCodigoJaUsado(): void
    {
        $this->comCodigo($this->escritorio, self::CODIGO);
        $this->vincular(['codigo' => self::CODIGO, 'organizacao' => ['id' => 77]]);
        self::assertResponseStatusCodeSame(200);

        $r = $this->vincular(['codigo' => self::CODIGO, 'organizacao' => ['id' => 77]]);

        self::assertResponseStatusCodeSame(400);
        self::assertSame('codigo_invalido', $r['erro']);
        self::assertNotEmpty($r['mensagem']);
    }

    #[TestDox('vincular: código errado, fora do formato ou vencido (mais de 10 minutos) dá 400 codigo_invalido')]
    public function testCodigoErradoOuVencido(): void
    {
        $this->comCodigo($this->escritorio, self::CODIGO, new \DateTimeImmutable('-11 minutes'));

        foreach ([self::CODIGO, 'ZZZZ9999', 'abc'] as $codigo) {
            $r = $this->vincular(['codigo' => $codigo, 'organizacao' => ['id' => '1']]);
            self::assertResponseStatusCodeSame(400);
            self::assertSame('codigo_invalido', $r['erro'], $codigo);
        }
        self::assertSame('aguardando', $this->linha($this->escritorio)['estado']);
    }

    /** @return iterable<string, array{string}> */
    public static function corposInvalidos(): iterable
    {
        yield 'sem código' => ['{"organizacao":{"id":"1"}}'];
        yield 'sem organização' => ['{"codigo":"ABCD2345"}'];
        yield 'organização sem id' => ['{"codigo":"ABCD2345","organizacao":{"nome":"X"}}'];
        yield 'não é JSON' => ['codigo=ABCD2345'];
    }

    #[DataProvider('corposInvalidos')]
    #[TestDox('vincular: pedido sem código ou sem organizacao.id dá 400 pedido_invalido ($_dataName)')]
    public function testPedidoInvalido(string $corpo): void
    {
        $this->client->request('POST', '/api/finblue/vincular', [], [], ['CONTENT_TYPE' => 'application/json'], $corpo);

        self::assertResponseStatusCodeSame(400);
        self::assertSame('pedido_invalido', $this->json()['erro']);
    }

    #[TestDox('vincular: a 11ª tentativa no mesmo minuto, do mesmo endereço, dá 429 muitas_tentativas com Retry-After em segundos')]
    public function testLimiteDoVincular(): void
    {
        $this->limiteReal('limiter.finblue_vincular', 10);
        for ($i = 0; $i < 10; ++$i) {
            $this->vincular(['codigo' => 'ZZZZ9999', 'organizacao' => ['id' => '1']]);
            self::assertResponseStatusCodeSame(400);
        }

        $r = $this->vincular(['codigo' => 'ZZZZ9999', 'organizacao' => ['id' => '1']]);

        self::assertResponseStatusCodeSame(429);
        self::assertSame('muitas_tentativas', $r['erro']);
        self::assertMatchesRegularExpression('/^[1-9]\d*$/', (string) $this->client->getResponse()->headers->get('Retry-After'));
    }

    #[TestDox('pastas e desvincular: token certo responde (200 e 204), token errado e cabeçalho ausente dão 401 token_invalido')]
    public function testTokenCertoErradoEAusente(): void
    {
        $token = $this->vinculado($this->escritorio);

        $this->pastas([], $token);
        self::assertResponseStatusCodeSame(200);
        $this->pastas([], str_repeat('a', 64));
        self::assertResponseStatusCodeSame(401);
        self::assertSame('token_invalido', $this->json()['erro']);
        self::assertSame('Bearer', $this->client->getResponse()->headers->get('WWW-Authenticate'));
        $this->pastas([], null);
        self::assertResponseStatusCodeSame(401);
        self::assertSame('token_invalido', $this->json()['erro']);

        $this->desvincular(str_repeat('b', 64));
        self::assertResponseStatusCodeSame(401);
        self::assertSame('token_invalido', $this->json()['erro']);
        $this->desvincular(null);
        self::assertResponseStatusCodeSame(401);
        self::assertSame('token_invalido', $this->json()['erro']);
        $this->desvincular($token);
        self::assertResponseStatusCodeSame(204);
    }

    #[TestDox('conta do escritório suspensa: pastas e vincular dão 403 escritorio_suspenso (o código não é gasto); desvincular segue com 204; reativada, volta a responder')]
    public function testEscritorioSuspenso(): void
    {
        $token = $this->vinculado($this->escritorio);
        $this->comCodigo($this->outro, self::CODIGO);
        foreach ([$this->escritorio, $this->outro] as $tenant) {
            $this->em->getConnection()->executeStatement('UPDATE tenant SET is_active = false WHERE id = :id', ['id' => $tenant->getId()]);
        }

        $r = $this->pastas([], $token);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('escritorio_suspenso', $r['erro']);
        self::assertNotEmpty($r['mensagem']);
        $r = $this->vincular(['codigo' => self::CODIGO, 'organizacao' => ['id' => '1']]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('escritorio_suspenso', $r['erro']);
        self::assertSame('aguardando', $this->linha($this->outro)['estado'], 'o código não é gasto');

        $this->em->getConnection()->executeStatement('UPDATE tenant SET is_active = true WHERE id = :id', ['id' => $this->escritorio->getId()]);
        $this->pastas([], $token);
        self::assertResponseStatusCodeSame(200);
        $this->em->getConnection()->executeStatement('UPDATE tenant SET is_active = false WHERE id = :id', ['id' => $this->escritorio->getId()]);
        $this->desvincular($token);
        self::assertResponseStatusCodeSame(204);
    }

    #[TestDox('conta suspensa a pedido do primário (pedido de exclusão pendente): pastas e vincular dão 403 escritorio_suspenso; desvincular segue com 204')]
    public function testEscritorioSuspensoAPedido(): void
    {
        $token = $this->vinculado($this->escritorio);
        $this->comCodigo($this->outro, self::CODIGO);
        foreach ([$this->escritorio, $this->outro] as $tenant) {
            $this->em->persist(new PedidoDeExclusaoDeConta($tenant, $this->primario, 'Não uso mais', new \DateTimeImmutable()));
        }
        $this->em->flush();

        self::assertSame('escritorio_suspenso', $this->pastas([], $token)['erro']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('escritorio_suspenso', $this->vincular(['codigo' => self::CODIGO, 'organizacao' => ['id' => '1']])['erro']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('aguardando', $this->linha($this->outro)['estado'], 'o código não é gasto');
        $this->desvincular($token);
        self::assertResponseStatusCodeSame(204);
    }

    #[TestDox('toda rota /api/finblue/*, menos a troca do código (vincular), dá 401 token_invalido sem o token: rota nova que esquecer a conferência quebra este teste')]
    public function testTodaRotaDaApiExigeToken(): void
    {
        $rotas = 0;
        foreach (static::getContainer()->get('router')->getRouteCollection()->all() as $nome => $rota) {
            if (!str_starts_with($rota->getPath(), '/api/finblue/') || $nome === 'integracao_finblue_api_vincular') {
                continue;
            }
            foreach ($rota->getMethods() ?: ['GET'] as $metodo) {
                $this->client->getCookieJar()->clear();
                $this->client->request($metodo, $rota->getPath());
                self::assertResponseStatusCodeSame(401, $metodo . ' ' . $rota->getPath());
                self::assertSame('token_invalido', $this->json()['erro']);
            }
            ++$rotas;
        }
        self::assertGreaterThanOrEqual(2, $rotas, 'pastas e desvincular');
    }

    #[TestDox('token errado: o 31º no mesmo minuto, do mesmo endereço, dá 429 (somando pastas e desvincular); token inventado não ganha cota própria')]
    public function testLimiteDoTokenErrado(): void
    {
        $this->limiteReal('limiter.finblue_token_errado', 30);
        $certo = $this->vinculado($this->escritorio);
        for ($i = 0; $i < 30; ++$i) {
            if ($i % 2 === 0) {
                $this->pastas([], bin2hex(random_bytes(32)));
            } else {
                $this->desvincular(bin2hex(random_bytes(32)));
            }
            self::assertResponseStatusCodeSame(401);
        }

        $r = $this->pastas([], bin2hex(random_bytes(32)));

        self::assertResponseStatusCodeSame(429);
        self::assertSame('muitas_tentativas', $r['erro']);
        self::assertMatchesRegularExpression('/^[1-9]\d*$/', (string) $this->client->getResponse()->headers->get('Retry-After'));
        // O FinBlue com o token certo segue sendo atendido: a cota dele é a do token válido.
        $this->pastas([], $certo);
        self::assertResponseStatusCodeSame(200);
    }

    #[TestDox('desvincular: 204, apaga o resumo do token, registra na auditoria do escritório sem o token, e depois tudo dá 401')]
    public function testDesvincular(): void
    {
        $token = $this->vinculado($this->escritorio);

        $this->desvincular($token);

        self::assertResponseStatusCodeSame(204);
        $linha = $this->linha($this->escritorio);
        self::assertSame('desligado', $linha['estado']);
        self::assertNull($linha['token_resumo']);
        $auditoria = $this->em->getConnection()->fetchAllAssociative(
            'SELECT changes::text AS payload FROM audit_log WHERE entity_class = :c AND tenant_id = :t',
            ['c' => IntegracaoFinblue::class, 't' => $this->escritorio->getId()],
        );
        self::assertNotEmpty($auditoria);
        self::assertStringContainsString('desvinculado_pelo_finblue', implode(' ', array_column($auditoria, 'payload')));
        foreach ($auditoria as $a) {
            self::assertStringNotContainsString($token, $a['payload']);
            self::assertStringNotContainsString(TokenDoFinblue::resumo($token), $a['payload']);
        }

        $this->desvincular($token);
        self::assertResponseStatusCodeSame(401);
        $this->pastas([], $token);
        self::assertResponseStatusCodeSame(401);
    }

    #[TestDox('vincular de novo troca o token: o anterior para de valer na hora')]
    public function testTokenTrocadoMataOAnterior(): void
    {
        $antigo = $this->vinculado($this->escritorio);
        $integracao = $this->integracao($this->escritorio);
        $integracao->gerarCodigo(CodigoDeVinculo::resumo('WXYZ6789'), $this->primario, new \DateTimeImmutable());
        $this->em->flush();

        $novo = $this->vincular(['codigo' => 'WXYZ6789', 'organizacao' => ['id' => '77']])['token'];

        self::assertNotSame($antigo, $novo);
        $this->pastas([], $antigo);
        self::assertResponseStatusCodeSame(401);
        $this->pastas([], $novo);
        self::assertResponseStatusCodeSame(200);
    }

    #[TestDox('pastas: o token de um escritório só vê as pastas dele')]
    public function testIsolamentoEntreEscritorios(): void
    {
        $minha = $this->pasta($this->escritorio, 'MINHA-1');
        $this->pasta($this->outro, 'ALHEIA-1');
        $tokenDoOutro = $this->vinculado($this->outro);
        $token = $this->vinculado($this->escritorio);

        $r = $this->pastas([], $token);

        self::assertSame($this->escritorio->getName(), $r['escritorio']['nome']);
        self::assertSame([$minha->getId()], array_column($r['pastas'], 'id'));
        self::assertNotContains($minha->getId(), array_column($this->pastas([], $tokenDoOutro)['pastas'], 'id'));
    }

    #[TestDox('pastas: segredo de justiça (sigilo do tribunal ou marcado à mão), cadeado e pasta excluída nunca saem')]
    public function testOQueNuncaSai(): void
    {
        $comum = $this->pasta($this->escritorio, 'COMUM');
        $this->comProcesso($this->pasta($this->escritorio, 'SIGILO'), 1);
        $comCnj = $this->pasta($this->escritorio, 'PUBLICA');
        $this->comProcesso($comCnj, 0, '00000011120268070001');
        $trancada = $this->pasta($this->escritorio, 'TRANCADA');
        $this->em->persist(new CadeadoDaPasta($this->escritorio, $trancada, ModoDoCadeado::Todos, null, new \DateTimeImmutable()));
        $this->pasta($this->escritorio, 'EXCLUIDA')->marcarExcluida($this->primario, new \DateTimeImmutable());
        $manual = $this->pasta($this->escritorio, 'MANUAL');
        $this->em->flush();
        $processoManual = $this->comProcesso($manual, null);
        $this->em->getConnection()->executeStatement('UPDATE processo SET segredo_manual = true WHERE id = :id', ['id' => $processoManual->getId()]);
        $token = $this->vinculado($this->escritorio);

        $r = $this->pastas([], $token);

        $ids = array_column($r['pastas'], 'id');
        sort($ids);
        $esperado = [$comum->getId(), $comCnj->getId()];
        sort($esperado);
        self::assertSame($esperado, $ids);
        $publica = array_values(array_filter($r['pastas'], static fn (array $p): bool => $p['id'] === $comCnj->getId()))[0];
        self::assertSame('PUBLICA', $publica['numero']);
        self::assertSame('00000011120268070001', $publica['nup']);
    }

    #[TestDox('pastas: cada item traz só os campos do contrato, nos tipos que o FinBlue valida')]
    public function testFormatoDoItem(): void
    {
        $pasta = $this->pasta($this->escritorio, 'FORMATO-1');
        $pasta->setNomeCliente('Maria da Silva');
        $pasta->setNomeAcao('Cobrança');
        $pasta->setResponsavel($this->primario);
        $this->em->flush();
        $token = $this->vinculado($this->escritorio);

        $r = $this->pastas([], $token);

        self::assertSame(['escritorio', 'consultado_em', 'pastas', 'proximo'], array_keys($r));
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $r['consultado_em']);
        self::assertNull($r['proximo']);
        $item = $r['pastas'][0];
        self::assertSame(['id', 'numero', 'nup', 'cliente', 'clientes', 'acao', 'responsavel', 'abertura', 'situacao', 'alterada_em'], array_keys($item));
        self::assertSame($pasta->getId(), $item['id']);
        self::assertSame('FORMATO-1', $item['numero']);
        self::assertNull($item['nup']);
        self::assertSame('MARIA DA SILVA', $item['cliente']);
        self::assertSame(['MARIA DA SILVA'], $item['clientes']);
        self::assertSame('COBRANÇA', $item['acao']);
        self::assertSame('Primário FinBlue', $item['responsavel']);
        self::assertContains($item['situacao'], ['ativo', 'suspenso', 'cancelado', 'arquivado']);
        self::assertTrue($item['abertura'] === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $item['abertura']) === 1);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $item['alterada_em']);
        $linha = $this->linha($this->escritorio);
        self::assertNotNull($linha['ultima_consulta_em']);
        self::assertSame(1, $linha['ultima_consulta_pastas']);
    }

    #[TestDox('pastas: ordem por alteração e id, cursor na página seguinte e desde inclusivo (no formato toISOString do FinBlue)')]
    public function testCursorEDesde(): void
    {
        $a = $this->pasta($this->escritorio, 'P-A');
        $b = $this->pasta($this->escritorio, 'P-B');
        $c = $this->pasta($this->escritorio, 'P-C');
        $this->em->flush();
        $this->alteradaEm($a, '2026-12-01 10:00:00');
        $this->alteradaEm($b, '2026-12-01 11:00:00');
        $this->alteradaEm($c, '2026-12-01 12:00:00');
        $token = $this->vinculado($this->escritorio);

        $primeira = $this->pastas(['limite' => '2'], $token);
        self::assertSame([$a->getId(), $b->getId()], array_column($primeira['pastas'], 'id'));
        self::assertIsString($primeira['proximo']);
        self::assertSame('2026-12-01T10:00:00-03:00', $primeira['pastas'][0]['alterada_em']);

        $segunda = $this->pastas(['limite' => '2', 'cursor' => $primeira['proximo']], $token);
        self::assertSame([$c->getId()], array_column($segunda['pastas'], 'id'));
        self::assertNull($segunda['proximo']);

        // 14:00 em UTC é 11:00 em Brasília: a pasta B entra (inclusivo), a A não.
        $desde = $this->pastas(['desde' => '2026-12-01T14:00:00.000Z'], $token);
        self::assertSame([$b->getId(), $c->getId()], array_column($desde['pastas'], 'id'));
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function parametrosInvalidos(): iterable
    {
        yield 'limite zero' => [['limite' => '0'], 'limite'];
        yield 'limite acima de 200' => [['limite' => '201'], 'limite'];
        yield 'limite não numérico' => [['limite' => 'abc'], 'limite'];
        yield 'cursor estragado' => [['cursor' => 'lixo!'], 'cursor'];
        yield 'desde sem formato' => [['desde' => 'ontem'], 'desde'];
        yield 'desde no ano 0000' => [['desde' => '0000-01-01T00:00:00Z'], 'desde'];
        yield 'desde que vira o ano 0 no fuso do sistema' => [['desde' => '0001-01-01T00:00:00Z'], 'desde'];
        yield 'cursor no ano 0000' => [['cursor' => base64_encode('{"t":"0000-01-01T00:00:00Z","i":1}')], 'cursor'];
    }

    /** @param array<string, string> $consulta */
    #[DataProvider('parametrosInvalidos')]
    #[TestDox('pastas: parâmetro fora do formato dá 400 parametro_invalido com o campo ($_dataName)')]
    public function testParametroInvalido(array $consulta, string $campo): void
    {
        $token = $this->vinculado($this->escritorio);

        $r = $this->pastas($consulta, $token);

        self::assertResponseStatusCodeSame(400);
        self::assertSame('parametro_invalido', $r['erro']);
        self::assertSame($campo, $r['campo']);
    }

    #[TestDox('pastas: limite 200 é aceito')]
    public function testLimiteMaximoAceito(): void
    {
        $this->pastas(['limite' => '200'], $this->vinculado($this->escritorio));

        self::assertResponseStatusCodeSame(200);
    }

    #[TestDox('pastas: o 61º pedido no mesmo minuto, com o mesmo token, dá 429 muitas_tentativas com Retry-After')]
    public function testLimiteDasPastas(): void
    {
        $this->limiteReal('limiter.finblue_pastas', 60);
        $token = $this->vinculado($this->escritorio);
        for ($i = 0; $i < 60; ++$i) {
            $this->pastas(['limite' => '1'], $token);
            self::assertResponseStatusCodeSame(200);
        }

        $r = $this->pastas(['limite' => '1'], $token);

        self::assertResponseStatusCodeSame(429);
        self::assertSame('muitas_tentativas', $r['erro']);
        self::assertMatchesRegularExpression('/^[1-9]\d*$/', (string) $this->client->getResponse()->headers->get('Retry-After'));
        // A cota é do token: sem ele (outra chave), a resposta volta a ser a do contrato.
        $this->pastas([], null);
        self::assertResponseStatusCodeSame(401);
    }

    /**
     * O pool `cache.rate_limiter` do teste é zerado a cada requisição (ver RateLimiterFactoryEspiao); aqui o limitador
     * é o de verdade, com a mesma política da configuração, sobre um armazenamento em memória que sobrevive às
     * requisições deste teste (sem reiniciar o kernel).
     */
    private function limiteReal(string $servico, int $limite): void
    {
        $this->client->disableReboot();
        static::getContainer()->set($servico, new RateLimiterFactory(
            ['id' => $servico, 'policy' => 'sliding_window', 'limit' => $limite, 'interval' => '1 minute'],
            new InMemoryStorage(),
        ));
    }

    private function criarEscritorio(string $nome): Tenant
    {
        $tenant = (new Tenant())->setName($nome);
        $this->em->persist($tenant);

        return $tenant;
    }

    private function comCodigo(Tenant $tenant, string $codigo, ?\DateTimeImmutable $em = null): IntegracaoFinblue
    {
        $integracao = new IntegracaoFinblue($tenant);
        $integracao->gerarCodigo(CodigoDeVinculo::resumo($codigo), $this->primario, $em ?? new \DateTimeImmutable());
        $this->em->persist($integracao);
        $this->em->flush();

        return $integracao;
    }

    /** Vincula pela própria API, como o FinBlue faz, e devolve o token. */
    private function vinculado(Tenant $tenant): string
    {
        $codigo = CodigoDeVinculo::gerar();
        $this->comCodigo($tenant, $codigo);
        $r = $this->vincular(['codigo' => $codigo, 'organizacao' => ['id' => 'org-' . $tenant->getId()]]);
        self::assertResponseStatusCodeSame(200);

        return $r['token'];
    }

    private function integracao(Tenant $tenant): IntegracaoFinblue
    {
        $this->em->clear();
        $integracao = $this->em->getRepository(IntegracaoFinblue::class)->findOneBy(['tenant' => $tenant->getId()]);
        self::assertNotNull($integracao);
        $this->primario = $this->em->find(User::class, $this->primario->getId()) ?? $this->primario;

        return $integracao;
    }

    /** @return array<string, mixed> */
    private function linha(Tenant $tenant): array
    {
        $linha = $this->em->getConnection()->fetchAssociative('SELECT * FROM integracao_finblue WHERE tenant_id = :t', ['t' => $tenant->getId()]);
        self::assertIsArray($linha);

        return $linha;
    }

    private function pasta(Tenant $tenant, string $nup): Pasta
    {
        $pasta = (new Pasta())->setNup($nup);
        $pasta->setTenant($tenant);
        $this->em->persist($pasta);
        $this->em->flush();

        return $pasta;
    }

    private function comProcesso(Pasta $pasta, ?int $sigilo, ?string $cnj = null): Processo
    {
        $processo = new Processo();
        $processo->setNumeroProcesso($cnj ?? '0701134572025807' . random_int(1000, 9999));
        $processo->setSiglaTribunal('TJDFT');
        $processo->setClasseProcessual('Procedimento Comum');
        $processo->setAssuntoProcessual('Assunto');
        $processo->setTenant($pasta->getTenant());
        $processo->setNivelSigilo($sigilo);
        $this->em->persist($processo);
        $vinculo = new PastaProcesso($pasta, $processo);
        $vinculo->setPrincipal(true);
        $this->em->persist($vinculo);
        $pasta->getPastaProcessos()->add($vinculo);
        $this->em->flush();

        return $processo;
    }

    private function alteradaEm(Pasta $pasta, string $quando): void
    {
        $this->em->getConnection()->executeStatement('UPDATE pasta SET created_at = :q, modificado_em = NULL WHERE id = :id', ['q' => $quando, 'id' => $pasta->getId()]);
    }

    /**
     * @param array<string, mixed> $corpo
     *
     * @return array<string, mixed>
     */
    private function vincular(array $corpo): array
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('POST', '/api/finblue/vincular', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($corpo, JSON_THROW_ON_ERROR));

        return $this->json();
    }

    /**
     * @param array<string, string> $consulta
     *
     * @return array<string, mixed>
     */
    private function pastas(array $consulta, ?string $token): array
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/api/finblue/pastas', $consulta, [], $token !== null ? ['HTTP_AUTHORIZATION' => 'Bearer ' . $token] : []);

        return $this->json();
    }

    private function desvincular(?string $token): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('POST', '/api/finblue/desvincular', [], [], $token !== null ? ['HTTP_AUTHORIZATION' => 'Bearer ' . $token] : []);
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        $conteudo = (string) $this->client->getResponse()->getContent();

        return $conteudo === '' ? [] : (array) json_decode($conteudo, true, 512, JSON_THROW_ON_ERROR);
    }
}
