<?php

declare(strict_types=1);

namespace App\Tests\Integracao\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Integracao\Service\CodigoDeVinculo;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Rotas da seção INTEGRAÇÕES do modal Configurações (spec configuracoes-m8-secoes-e-finblue 4): estado, gerar e
 * cancelar o código, pedir sincronização e desvincular. Só o primário do escritório; POST com o CSRF do modal.
 */
#[CoversNothing]
final class IntegracaoFinblueControllerTest extends JusPrimeWebTestCase
{
    private const URL = '/perfil/configuracoes/finblue';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $tenant;
    private User $primario;
    private User $secundario;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        [$this->tenant, $this->primario, $this->secundario] = $this->escritorio('Escritório Tela FinBlue');
    }

    #[TestDox('GET: o primário vê a integração desligada, sem código e sem histórico')]
    public function testEstadoInicial(): void
    {
        $this->entrar($this->primario, $this->tenant);
        $this->client->request('GET', self::URL);

        self::assertResponseIsSuccessful();
        $f = $this->resposta()['finblue'];
        self::assertSame('desligado', $f['estado']);
        self::assertNull($f['codigo']);
        self::assertSame([], $f['historico']);
    }

    #[TestDox('Vincular ao FinBlue: o código XXXX-XXXX aparece só na resposta; o banco e a auditoria guardam só o resumo; reabrir não traz o código de volta')]
    public function testGerarCodigo(): void
    {
        $token = $this->entrar($this->primario, $this->tenant);

        $this->postar('/codigo', $token);

        self::assertResponseIsSuccessful();
        $f = $this->resposta()['finblue'];
        self::assertSame('aguardando', $f['estado']);
        self::assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}$/', $f['codigo']);
        self::assertGreaterThan(590, $f['restam']);
        self::assertLessThanOrEqual(600, $f['restam']);
        $codigo = (string) CodigoDeVinculo::normalizar($f['codigo']);
        $linha = $this->linha($this->tenant);
        self::assertSame(CodigoDeVinculo::resumo($codigo), $linha['codigo_resumo']);
        $tudo = (string) $this->em->getConnection()->fetchOne("SELECT string_agg(changes::text, ' ') FROM audit_log WHERE tenant_id = :t", ['t' => $this->tenant->getId()]);
        self::assertStringNotContainsString($codigo, $tudo);
        self::assertStringNotContainsString(CodigoDeVinculo::resumo($codigo), $tudo);

        $this->client->request('GET', self::URL);
        $de_novo = $this->resposta()['finblue'];
        self::assertSame('aguardando', $de_novo['estado']);
        self::assertNull($de_novo['codigo']);
        self::assertSame(['Código de vínculo gerado (Primário Tela)'], array_column($de_novo['historico'], 'texto'));
        self::assertMatchesRegularExpression('#^\d{2}/\d{2}/\d{4}, \d{2}:\d{2}$#', $de_novo['historico'][0]['em']);
    }

    #[TestDox('Cancelar: o código deixa de valer e o histórico registra o cancelamento')]
    public function testCancelar(): void
    {
        $token = $this->entrar($this->primario, $this->tenant);
        $this->postar('/codigo', $token);
        $codigo = (string) CodigoDeVinculo::normalizar($this->resposta()['finblue']['codigo']);

        $this->postar('/cancelar', $token);

        self::assertResponseIsSuccessful();
        $f = $this->resposta()['finblue'];
        self::assertSame('desligado', $f['estado']);
        self::assertSame(['Código de vínculo cancelado (Primário Tela)', 'Código de vínculo gerado (Primário Tela)'], array_column($f['historico'], 'texto'));
        $this->apiVincular($codigo);
        self::assertResponseStatusCodeSame(400);
    }

    #[TestDox('Ciclo completo: o FinBlue vincula, a tela mostra organização, quem e a última consulta; sincronizar só registra; desvincular corta o token')]
    public function testCicloCompleto(): void
    {
        $token = $this->entrar($this->primario, $this->tenant);
        $this->postar('/codigo', $token);
        $codigo = (string) CodigoDeVinculo::normalizar($this->resposta()['finblue']['codigo']);
        $credencial = $this->apiVincular($codigo)['token'];
        self::assertResponseIsSuccessful();

        $this->entrar($this->primario, $this->tenant);
        $this->client->request('GET', self::URL);
        $f = $this->resposta()['finblue'];
        self::assertSame('vinculado', $f['estado']);
        self::assertSame('Organização Teste', $f['organizacao']);
        self::assertSame('Primário Tela', $f['por']);
        self::assertMatchesRegularExpression('#^\d{2}/\d{2}/\d{4}, \d{2}:\d{2}$#', $f['vinculadoEm']);
        self::assertSame('Ainda não consultou', $f['ultimaConsulta']);
        self::assertSame('Vínculo concluído (FinBlue)', $f['historico'][0]['texto']);

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/api/finblue/pastas', [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $credencial]);
        self::assertResponseIsSuccessful();
        $token = $this->entrar($this->primario, $this->tenant);
        $this->client->request('GET', self::URL);
        self::assertMatchesRegularExpression('#^\d{2}/\d{2}/\d{4}, \d{2}:\d{2}, 0 pastas$#', $this->resposta()['finblue']['ultimaConsulta']);

        $this->postar('/sincronizar', $token);
        self::assertResponseIsSuccessful();
        self::assertSame('vinculado', $this->resposta()['finblue']['estado']);
        self::assertSame('Sincronização pedida (Primário Tela)', $this->resposta()['finblue']['historico'][0]['texto']);

        $this->postar('/desvincular', $token);
        self::assertResponseIsSuccessful();
        $f = $this->resposta()['finblue'];
        self::assertSame('desligado', $f['estado']);
        self::assertSame('Integração desvinculada (Primário Tela)', $f['historico'][0]['texto']);
        self::assertNull($this->linha($this->tenant)['token_resumo']);
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/api/finblue/pastas', [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $credencial]);
        self::assertResponseStatusCodeSame(401);
    }

    #[TestDox('Desvincular ou cancelar sem nada a desfazer dá 409 com a mensagem da tela')]
    public function testAcaoForaDoEstado(): void
    {
        $token = $this->entrar($this->primario, $this->tenant);

        $this->postar('/desvincular', $token);
        self::assertResponseStatusCodeSame(409);
        self::assertStringStartsWith('A integração mudou', $this->resposta()['erro']);
        $this->postar('/cancelar', $token);
        self::assertResponseStatusCodeSame(409);
    }

    #[TestDox('Secundário: 403 no GET e em todo POST, e nada é gravado')]
    public function testSecundarioRecebe403(): void
    {
        $token = $this->entrar($this->secundario, $this->tenant);

        $this->client->request('GET', self::URL);
        self::assertResponseStatusCodeSame(403);
        foreach (['/codigo', '/cancelar', '/sincronizar', '/desvincular'] as $acao) {
            $this->postar($acao, $token);
            self::assertResponseStatusCodeSame(403, $acao);
            self::assertSame('Só o usuário primário do escritório altera a integração com o FinBlue.', $this->resposta()['erro']);
        }
        self::assertFalse($this->em->getConnection()->fetchOne('SELECT 1 FROM integracao_finblue WHERE tenant_id = :t', ['t' => $this->tenant->getId()]));
    }

    #[TestDox('POST sem o CSRF do modal dá 403 e não gera código')]
    public function testSemCsrf(): void
    {
        $this->entrar($this->primario, $this->tenant);

        $this->postar('/codigo', 'token-errado');

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->em->getConnection()->fetchOne('SELECT 1 FROM integracao_finblue WHERE tenant_id = :t', ['t' => $this->tenant->getId()]));
    }

    #[TestDox('Isolamento: o primário de outro escritório não vê nem mexe no vínculo deste')]
    public function testIsolamentoEntreEscritorios(): void
    {
        $token = $this->entrar($this->primario, $this->tenant);
        $this->postar('/codigo', $token);
        [$outro, $primarioDoOutro] = $this->escritorio('Outro Escritório Tela');

        $tokenDoOutro = $this->entrar($primarioDoOutro, $outro);
        $this->client->request('GET', self::URL);
        self::assertSame('desligado', $this->resposta()['finblue']['estado']);
        $this->postar('/cancelar', $tokenDoOutro);
        self::assertResponseStatusCodeSame(409);

        self::assertSame('aguardando', $this->linha($this->tenant)['estado']);
    }

    /** @return array{Tenant, User, User} */
    private function escritorio(string $nome): array
    {
        $tenant = (new Tenant())->setName($nome . ' ' . uniqid());
        $this->em->persist($tenant);
        $primario = $this->usuario('Primário Tela');
        $secundario = $this->usuario('Secundário Tela');
        $this->vincular($primario, $tenant, $this->perfil($tenant, 'Administrador do Escritório', true));
        $this->vincular($secundario, $tenant, $this->perfil($tenant, 'Advogado (a)', false));
        $tenant->setCriadoPor($primario);
        $this->em->flush();

        return [$tenant, $primario, $secundario];
    }

    private function perfil(Tenant $tenant, string $nome, bool $sistema): TenantRole
    {
        $perfil = new TenantRole();
        $perfil->setTenant($tenant);
        $perfil->setName($nome);
        $perfil->setIsSystem($sistema);
        $this->em->persist($perfil);

        return $perfil;
    }

    private function usuario(string $nome): User
    {
        $user = new User();
        $user->setEmail(uniqid('fbt_') . '@test.com');
        $user->setFullName($nome);
        $user->setRoles(['ROLE_USER']);
        $user->setIsActive(true);
        $user->setPassword('x');
        $this->em->persist($user);

        return $user;
    }

    private function vincular(User $user, Tenant $tenant, TenantRole $perfil): void
    {
        $vinculo = new UserTenant($user, $tenant);
        $vinculo->setTenantRole($perfil);
        $this->em->persist($vinculo);
    }

    /** Entra no escritório e devolve o CSRF do modal (o meta csrf-token do base). */
    private function entrar(User $user, Tenant $tenant): string
    {
        $this->logarComTenant($this->client, $user, $tenant);
        $tela = $this->client->request('GET', '/perfil');
        self::assertResponseIsSuccessful();

        return (string) $tela->filter('meta[name="csrf-token"]')->attr('content');
    }

    private function postar(string $acao, string $token): void
    {
        $this->client->request('POST', self::URL . $acao, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], '{}');
    }

    /** @return array<string, mixed> */
    private function apiVincular(string $codigo): array
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('POST', '/api/finblue/vincular', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['codigo' => $codigo, 'organizacao' => ['id' => '9', 'nome' => 'Organização Teste']], JSON_THROW_ON_ERROR));

        return $this->resposta();
    }

    /** @return array<string, mixed> */
    private function linha(Tenant $tenant): array
    {
        $linha = $this->em->getConnection()->fetchAssociative('SELECT * FROM integracao_finblue WHERE tenant_id = :t', ['t' => $tenant->getId()]);
        self::assertIsArray($linha);

        return $linha;
    }

    /** @return array<string, mixed> */
    private function resposta(): array
    {
        $dados = json_decode((string) $this->client->getResponse()->getContent(), true);

        return is_array($dados) ? $dados : [];
    }
}
