<?php

declare(strict_types=1);

namespace App\Tests\Master\Functional;

use App\Comercial\Envio\CarteiroInterface;
use App\Comercial\Envio\MensagemDeEmail;
use App\Comercial\Envio\ResultadoDoEnvio;
use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Indicacao\Entity\Indicacao;
use App\Master\Controller\RecompensasDoMasterController;
use App\Shared\Email\Descadastro\DescadastroDeEmailInterface;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;

/**
 * Extrato de recompensas, F7 (desenho 05 Perfis 1.2 VS 03.11.26): o e-mail do pagamento e a marca "e-mail enviado" por
 * lançamento, os dois avisos do mês (prévia e envio), o extrato por e-mail do menu ⋮, o 403 sem Master e sem CSRF, a
 * auditoria e a falha de e-mail que não desfaz a baixa. O e-mail sai pelo Carteiro: aqui se confere o registro em `comercial_envio`.
 */
#[CoversClass(RecompensasDoMasterController::class)]
final class AvisosDeRecompensaDoMasterTest extends JusPrimeWebTestCase
{
    private const TOKEN = 'TOKEN_' . RecompensasDoMasterController::TOKEN;
    private const CHAVE_A = 'aaaaaaaa-2222-4000-8000-000000000001';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $conexao;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->conexao = $this->em->getConnection();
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
    }

    #[TestDox('a baixa manda o e-mail ao indicador depois de gravar e marca o lançamento; o extrato mostra "e-mail enviado"')]
    public function testBaixaEnviaEmailEMarca(): void
    {
        $this->entrarComoMaster();
        $ana = $this->indicadoraLiberada('ana', criadaHaDias: 60);

        $this->baixar($ana, '4,00', self::CHAVE_A);

        self::assertResponseIsSuccessful();
        $envio = $this->envioDe($ana);
        self::assertSame(['transacional', 'recompensa_pagamento', 'Pagamento da sua recompensa BlueJus: R$ 4,00', null], [$envio['tipo'], $envio['origem'], $envio['assunto'], $envio['lista']]);
        self::assertNotNull($this->conexao->fetchOne("SELECT email_enviado_em FROM lancamento_de_recompensa WHERE tipo = 'pago'"));
        $corpo = $this->corpoDoUltimoEnvio();
        self::assertStringContainsString('Olá, Usuária!', $corpo);
        self::assertStringContainsString('R$ 4,00, por PIX.', $corpo);
        $this->client->request('GET', '/master/recompensas/extrato');
        self::assertTrue($this->json()['extrato'][0]['emailEnviado']);
    }

    #[TestDox('repetir a chave da baixa não manda outro e-mail')]
    public function testReplayNaoMandaOutro(): void
    {
        $this->entrarComoMaster();
        $ana = $this->indicadoraLiberada('ana', criadaHaDias: 60);

        $this->baixar($ana, '4,00', self::CHAVE_A);
        $this->baixar($ana, '4,00', self::CHAVE_A);

        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->conexao->fetchOne("SELECT COUNT(*) FROM comercial_envio WHERE origem = 'recompensa_pagamento'"));
    }

    #[TestDox('o e-mail falhar não desfaz a baixa: o pagamento fica gravado, sem a marca, e a resposta é sucesso')]
    public function testFalhaDeEmailNaoDesfazABaixa(): void
    {
        static::getContainer()->set(CarteiroInterface::class, new class () implements CarteiroInterface {
            public function enviar(MensagemDeEmail $mensagem): ResultadoDoEnvio
            {
                throw new \RuntimeException('fila fora do ar');
            }
        });
        $this->entrarComoMaster();
        $ana = $this->indicadoraLiberada('ana', criadaHaDias: 60);

        $this->baixar($ana, '4,00', self::CHAVE_A);

        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->conexao->fetchOne("SELECT COUNT(*) FROM lancamento_de_recompensa WHERE tipo = 'pago'"));
        self::assertNull($this->conexao->fetchOne("SELECT email_enviado_em FROM lancamento_de_recompensa WHERE tipo = 'pago'"));
        self::assertSame(0, $this->conexao->fetchOne("SELECT COUNT(*) FROM comercial_envio WHERE origem = 'recompensa_pagamento'"));
    }

    #[TestDox('prévia e envio do aviso "saldo que aumentou": só quem teve conta ou crédito no mês e tem e-mail; lista `recompensas` e auditoria')]
    public function testAvisoQueAumentou(): void
    {
        $this->entrarComoMaster();
        $ana = $this->indicadoraLiberada('ana', criadaHaDias: 0); // conta criada agora: teve indicação no mês
        $bia = $this->indicadoraLiberada('bia', criadaHaDias: 60);

        $this->client->request('GET', '/master/recompensas/avisos/aumentou');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->json()['quantos']);

        $this->enviarJson('POST', '/master/recompensas/avisos/aumentou');

        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->json()['enviados']);
        $envio = $this->envioDe($ana);
        self::assertSame(['lista', 'recompensas', 'recompensa_aviso'], [$envio['tipo'], $envio['lista'], $envio['origem']]);
        self::assertStringStartsWith('Seu saldo aumentou: R$ ', $envio['assunto']);
        self::assertStringEndsWith(' · entre no BlueJus para consultar', $envio['assunto']);
        self::assertNull($this->envioDe($bia));
        $auditoria = $this->conexao->fetchAssociative("SELECT actor_user_id, tenant_id, changes FROM audit_log WHERE action = 'rcp_aviso'");
        self::assertIsArray($auditoria);
        self::assertNull($auditoria['tenant_id']);
        self::assertSame(['tipo' => 'aumentou', 'destinatarios' => 1, 'enfileirados' => 1], json_decode((string) $auditoria['changes'], true));
    }

    #[TestDox('quem se descadastrou da lista `recompensas` não entra na prévia nem no envio, e a auditoria mostra o mesmo número')]
    public function testDescadastradoNaoRecebeAviso(): void
    {
        $this->entrarComoMaster();
        $ana = $this->indicadoraLiberada('ana', criadaHaDias: 60);
        $bia = $this->indicadoraLiberada('bia', criadaHaDias: 60);
        static::getContainer()->get(DescadastroDeEmailInterface::class)->descadastrar(null, (string) $bia->getEmail(), 'recompensas', 'teste');

        $this->client->request('GET', '/master/recompensas/avisos/sem_indicacao');
        self::assertSame(1, $this->json()['quantos']);
        $this->enviarJson('POST', '/master/recompensas/avisos/sem_indicacao');

        self::assertSame(1, $this->json()['enviados']);
        self::assertNotNull($this->envioDe($ana));
        self::assertNull($this->envioDe($bia));
        $auditoria = $this->conexao->fetchOne("SELECT changes FROM audit_log WHERE action = 'rcp_aviso'");
        self::assertSame(['tipo' => 'sem_indicacao', 'destinatarios' => 1, 'enfileirados' => 1], json_decode((string) $auditoria, true));
    }

    #[TestDox('aviso "sem indicação no mês": quem não teve conta no mês; sem ninguém, zero e nada é mandado')]
    public function testAvisoSemIndicacao(): void
    {
        $this->entrarComoMaster();
        $ana = $this->indicadoraLiberada('ana', criadaHaDias: 0);
        $bia = $this->indicadoraLiberada('bia', criadaHaDias: 60);

        $this->client->request('GET', '/master/recompensas/avisos/sem_indicacao');
        self::assertSame(1, $this->json()['quantos']);
        $this->enviarJson('POST', '/master/recompensas/avisos/sem_indicacao');

        self::assertSame(1, $this->json()['enviados']);
        self::assertStringStartsWith('Que pena: sem indicação este mês · seu saldo é R$ ', (string) $this->envioDe($bia)['assunto']);
        self::assertNull($this->envioDe($ana));
    }

    #[TestDox('sem nenhum indicador a prévia é zero e o envio não manda nada')]
    public function testSemIndicadores(): void
    {
        $this->entrarComoMaster();

        $this->client->request('GET', '/master/recompensas/avisos/aumentou');
        self::assertSame(0, $this->json()['quantos']);
        $this->enviarJson('POST', '/master/recompensas/avisos/aumentou');
        self::assertSame(0, $this->json()['enviados']);
        self::assertSame(0, $this->conexao->fetchOne('SELECT COUNT(*) FROM comercial_envio'));
    }

    #[TestDox('extrato por e-mail: manda ao indicador com o saldo no assunto e devolve o endereço; quem nunca indicou dá 404')]
    public function testExtratoPorEmail(): void
    {
        $this->entrarComoMaster();
        $ana = $this->indicadoraLiberada('ana', criadaHaDias: 60);

        $this->enviarJson('POST', '/master/recompensas/usuarios/' . $ana->getId() . '/extrato-por-email');

        self::assertResponseIsSuccessful();
        self::assertSame($ana->getEmail(), $this->json()['email']);
        $envio = $this->envioDe($ana);
        self::assertSame(['transacional', 'recompensa_extrato', 'Seu extrato de recompensas BlueJus · saldo R$ 10,00'], [$envio['tipo'], $envio['origem'], $envio['assunto']]);
        self::assertSame(1, $this->conexao->fetchOne("SELECT COUNT(*) FROM audit_log WHERE action = 'rcp_extr'"));
        self::assertStringContainsString('O seu saldo é de R$ 10,00.', $this->corpoDoUltimoEnvio());

        $estranho = $this->usuario(['ROLE_USER'], 'estranho');
        $this->enviarJson('POST', '/master/recompensas/usuarios/' . $estranho->getId() . '/extrato-por-email');
        self::assertResponseStatusCodeSame(404);
    }

    #[TestDox('quem não é Master e CSRF errado recebem 403 nas três rotas, e nada é mandado')]
    public function testProtegidas(): void
    {
        $this->entrarComoMaster();
        $ana = $this->indicadoraLiberada('ana', criadaHaDias: 0);
        $rotas = [['POST', '/master/recompensas/avisos/aumentou'], ['POST', '/master/recompensas/usuarios/' . $ana->getId() . '/extrato-por-email']];
        foreach ($rotas as [$metodo, $url]) {
            $this->client->request($metodo, $url, server: ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'errado']);
            self::assertResponseStatusCodeSame(403);
        }
        self::assertSame(0, $this->conexao->fetchOne('SELECT COUNT(*) FROM comercial_envio'));

        $this->entrarComoPrimarioDeEscritorio();
        $this->client->request('GET', '/master/recompensas/avisos/aumentou');
        self::assertResponseStatusCodeSame(403);
        foreach ($rotas as [$metodo, $url]) {
            $this->enviarJson($metodo, $url);
            self::assertResponseStatusCodeSame(403);
        }
        self::assertSame(0, $this->conexao->fetchOne('SELECT COUNT(*) FROM comercial_envio'));
    }

    /** Um aviso desconhecido na URL nem chega ao UseCase (a rota só aceita os dois). */
    #[TestDox('tipo de aviso fora dos dois conhecidos: 404')]
    public function testTipoDesconhecido(): void
    {
        $this->entrarComoMaster();

        $this->client->request('GET', '/master/recompensas/avisos/qualquer');

        self::assertResponseStatusCodeSame(404);
    }

    private function corpoDoUltimoEnvio(): string
    {
        return (string) $this->conexao->fetchOne('SELECT corpo_html FROM comercial_envio_conteudo ORDER BY envio_id DESC LIMIT 1');
    }

    /** @return array<string, mixed>|null o envio mais recente a este usuário */
    private function envioDe(User $usuario): ?array
    {
        $linha = $this->conexao->fetchAssociative('SELECT tipo, lista, origem, assunto FROM comercial_envio WHERE destinatario = ? ORDER BY id DESC LIMIT 1', [mb_strtolower((string) $usuario->getEmail())]);

        return $linha === false ? null : $linha;
    }

    /** Indicadora liberada, com R$ 10,00 de saldo; a conta que ela indicou foi criada há `$criadaHaDias` dias (0 = agora, neste mês). */
    private function indicadoraLiberada(string $apelido, int $criadaHaDias): User
    {
        $this->enviarJson('POST', '/master/recompensas/regras', ['ativo' => true, 'valor' => '10,00', 'minEscritorios' => 1, 'carenciaDias' => 0, 'alertaQtd' => 50, 'exigePasta' => false]);
        $this->enviarJson('POST', '/master/recompensas/caixa/aporte', ['valor' => '1.000,00']);
        $indicadora = $this->usuario(['ROLE_USER'], $apelido);
        // Domínio diferente do da indicadora: o mesmo domínio é sinal de suspeita e a conta não contaria.
        $nova = $this->usuario(['ROLE_USER'], 'conta_nova_' . $apelido, 'indicado-teste.com.br');
        $nova->setCreatedAt($criadaHaDias === 0 ? new \DateTimeImmutable() : new \DateTimeImmutable('-' . $criadaHaDias . ' days'));
        $this->em->persist(Indicacao::porEmail($indicadora, null, (string) $nova->getEmail(), null, new \DateTimeImmutable('-70 days')));
        $this->em->flush();
        $this->enviarJson('PUT', '/master/recompensas/usuarios/' . $indicadora->getId() . '/recebimento', ['nome' => 'Ana Indicadora', 'documento' => '529.982.247-25', 'chavePix' => 'ana@pix.com']);

        return $indicadora;
    }

    private function baixar(User $indicadora, string $valor, string $chave): void
    {
        $this->client->request(
            'POST',
            '/master/recompensas/usuarios/' . $indicadora->getId() . '/baixa',
            ['valor' => $valor, 'forma' => 'pix', 'observacao' => 'Pago', 'chave' => $chave],
            [],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_CSRF_TOKEN' => self::TOKEN],
        );
    }

    private function entrarComoMaster(): void
    {
        $master = $this->usuario(['ROLE_SUPER_ADMIN', 'ROLE_MASTER_PRIMARIO'], 'master');
        $this->client->loginUser($master);
        $this->marcarTermosAceitos($this->client);
    }

    private function entrarComoPrimarioDeEscritorio(): void
    {
        $tenant = (new Tenant())->setName('Escritório dos avisos ' . uniqid());
        $this->em->persist($tenant);
        $papel = (new TenantRole())->setTenant($tenant)->setName('Administrador do Escritório')->setIsSystem(true);
        $this->em->persist($papel);
        $user = $this->usuario(['ROLE_USER'], 'primario');
        $this->em->persist((new UserTenant($user, $tenant))->setTenantRole($papel));
        $tenant->setCriadoPor($user);
        $this->em->flush();
        $this->logarComTenant($this->client, $user, $tenant);
    }

    /** @param list<string> $papeis */
    private function usuario(array $papeis, string $apelido, string $dominio = 'teste.com'): User
    {
        $u = new User();
        $u->setEmail($apelido . '_' . uniqid() . '@' . $dominio);
        $u->setFullName('Usuária ' . $apelido);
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
