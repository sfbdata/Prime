<?php

declare(strict_types=1);

namespace App\Tests\Indicacao\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Indicacao\Controller\ConvidarAmigosController;
use App\Indicacao\UseCase\CancelarConviteDeAmigoUseCase;
use App\Indicacao\UseCase\IndicarPorEmailUseCase;
use App\Indicacao\UseCase\ReenviarConviteDeAmigoUseCase;
use App\Master\Entity\RecursoEstado;
use App\Profile\Entity\UserProfile;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Tela "Convidar Amigos" (desenho 19 VS 30.11.26, pedido M7.2): avisos, contadores, novo convite e a lista com
 * Reenviar, Cancelar e Limpar. "Aceito" = conta com o e-mail criada depois do convite, dentro da validade, e-mail
 * confirmado; cancelado e expirado não contam (decisão de 01/12/2026).
 */
#[CoversClass(ConvidarAmigosController::class)]
final class ConvidarAmigosControllerTest extends JusPrimeWebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $conexao;
    private Tenant $tenant;
    private User $ana;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->conexao = $this->em->getConnection();
        $this->tenant = new Tenant();
        $this->tenant->setName('Souza Advogados ' . uniqid());
        $this->em->persist($this->tenant);
        $this->ana = $this->usuario('Ana Souza Lima', '123.456.789-09');
        $perfil = new TenantRole();
        $perfil->setTenant($this->tenant);
        $perfil->setName('Administrador');
        $perfil->setIsSystem(true);
        $this->em->persist($perfil);
        $vinculo = new UserTenant($this->ana, $this->tenant);
        $vinculo->setTenantRole($perfil);
        $this->em->persist($vinculo);
        $this->em->flush();
    }

    private function usuario(string $nome, ?string $cpf, ?string $email = null): User
    {
        $user = new User();
        $user->setEmail($email ?? uniqid('cam_') . '@exemplo.com');
        $user->setFullName($nome);
        $user->setRoles(['ROLE_USER']);
        $user->setPassword('x');
        $this->em->persist($user);
        if ($cpf !== null) {
            $perfil = new UserProfile($user);
            $perfil->setCpf($cpf);
            $perfil->setTelefone('(61) 99999-0000');
            $user->setProfile($perfil);
            $this->em->persist($perfil);
        }

        return $user;
    }

    /** Grava um convite por e-mail direto no banco, com a data que o cenário pede. */
    private function convite(User $de, string $email, string $criadaEm, array $extra = []): int
    {
        $colunas = array_merge(['indicado_por_id' => $de->getId(), 'canal' => 'email', 'criada_em' => $criadaEm, 'email' => $email, 'por_cadastro' => 'false'], $extra);
        $this->conexao->insert('indicacao', $colunas);

        return (int) $this->conexao->lastInsertId();
    }

    private function pagina(): Crawler
    {
        $this->logarComTenant($this->client, $this->ana, $this->tenant);
        $crawler = $this->client->request('GET', '/indicacao/amigos');
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /** @param array<string, mixed> $corpo */
    private function postar(string $url, array $corpo = [], ?string $token = null): array
    {
        $token ??= (string) $this->pagina()->filter('[data-cam]')->attr('data-token');
        $this->client->request('POST', $url, server: ['HTTP_X_CSRF_TOKEN' => $token, 'CONTENT_TYPE' => 'application/json'], content: json_encode($corpo, JSON_THROW_ON_ERROR));

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function linha(Crawler $crawler, int $id): Crawler
    {
        return $crawler->filter('[data-cam-linhas] > .tr[data-id="' . $id . '"]');
    }

    /** @return array<string, string> */
    private function kpis(Crawler $crawler): array
    {
        $kpis = [];
        $crawler->filter('.cam > .kp > div')->each(function (Crawler $c) use (&$kpis): void {
            $kpis[trim($c->filter('small')->text())] = trim($c->filter('b')->text());
        });

        return $kpis;
    }

    #[TestDox('a tela exige login')]
    public function testExigeLogin(): void
    {
        $this->client->request('GET', '/indicacao/amigos');

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    #[TestDox('tela vazia: título, os 3 avisos, os 4 contadores zerados, o Novo convite e o texto de lista vazia')]
    public function testTelaVazia(): void
    {
        $crawler = $this->pagina();

        self::assertSame('Convidar Amigos', trim($crawler->filter('.cam > div > h1')->text()));
        self::assertCount(1, $crawler->filter('.cam > div > h1 > i.bi-person-hearts'));
        self::assertCount(3, $crawler->filter('.cam > .info[role="note"] > div'));
        self::assertStringContainsString('O amigo não acessa o seu conteúdo.', $crawler->filter('.cam > .info')->text());
        self::assertCount(1, $crawler->filter('.cam > .info a[data-cam-colaboradores]'), 'o primário tem o link para Colaboradores');
        self::assertSame(['ENVIADOS' => '0', 'ACEITOS' => '0', 'AGUARDANDO' => '0', 'EXPIRADOS OU CANCELADOS' => '0'], $this->kpis($crawler));
        self::assertCount(1, $crawler->filter('.cam > section[data-cam-novo] .g > label.f > input#camEmail[type="email"]'));
        self::assertCount(1, $crawler->filter('.cam > section[data-cam-novo] .cam-acoes > button[data-cam-convidar]:not([disabled])'));
        self::assertCount(0, $crawler->filter('.cam textarea'), 'mensagem livre: decisão pendente');
        self::assertCount(5, $crawler->filter('#camFiltro > option'));
        self::assertStringContainsString('Nenhum convite enviado ainda.', $crawler->filter('[data-cam-vazio]')->text());
        self::assertCount(1, $crawler->filter('[data-cam-limpar-concluidos][disabled]'));
    }

    #[TestDox('convite enviado pela tela aparece como Enviado, expira em 7 dias, 0/3, com Reenviar, Cancelar e lixeira; o mesmo e-mail não recebe outro')]
    public function testEnviadoEDuplicado(): void
    {
        $resposta = $this->postar('/indicacao/email', ['email' => 'Bruno@Exemplo.com', 'nome' => 'Bruno']);
        self::assertTrue($resposta['ok']);

        $crawler = $this->pagina();
        $linha = $crawler->filter('[data-cam-linhas] > .tr');
        self::assertCount(1, $linha);
        self::assertSame('Enviado', $linha->attr('data-st'));
        self::assertStringContainsString('bruno@exemplo.com', $linha->text());
        self::assertStringContainsString((new \DateTimeImmutable('+7 days'))->format('d/m/Y'), $linha->text());
        self::assertStringContainsString('0/3', $linha->text());
        self::assertCount(3, $linha->filter('.ac > button'));
        self::assertSame(['ENVIADOS' => '1', 'ACEITOS' => '0', 'AGUARDANDO' => '1', 'EXPIRADOS OU CANCELADOS' => '0'], $this->kpis($crawler));

        $duplicado = $this->postar('/indicacao/email', ['email' => 'bruno@exemplo.com']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(IndicarPorEmailUseCase::JA_EM_ABERTO, $duplicado['mensagem']);
    }

    #[TestDox('Aceito: conta confirmada com o e-mail, criada depois do convite; sem Reenviar nem Cancelar, expira "Concluído"; conta antiga ou não confirmada não aceita')]
    public function testAceito(): void
    {
        $aceito = $this->convite($this->ana, 'carla@exemplo.com', (new \DateTimeImmutable('-2 days'))->format('Y-m-d H:i:s'));
        $this->usuario('Carla', null, 'carla@exemplo.com');
        $antiga = $this->usuario('Davi', null, 'davi@exemplo.com');
        $antiga->setCreatedAt(new \DateTimeImmutable('-1 year'));
        $naoConfirmada = $this->usuario('Eva', null, 'eva@exemplo.com');
        $naoConfirmada->marcarEmailAConfirmar(new \DateTimeImmutable());
        $this->em->flush();
        $davi = $this->convite($this->ana, 'davi@exemplo.com', (new \DateTimeImmutable('-2 days'))->format('Y-m-d H:i:s'));
        $eva = $this->convite($this->ana, 'eva@exemplo.com', (new \DateTimeImmutable('-2 days'))->format('Y-m-d H:i:s'));

        $crawler = $this->pagina();

        $linha = $this->linha($crawler, $aceito);
        self::assertSame('Aceito', $linha->attr('data-st'));
        self::assertStringContainsString('Concluído', $linha->text());
        self::assertCount(1, $linha->filter('.ac > button'), 'só a lixeira');
        self::assertSame('Enviado', $this->linha($crawler, $davi)->attr('data-st'));
        self::assertSame('Enviado', $this->linha($crawler, $eva)->attr('data-st'));
        self::assertSame(['ENVIADOS' => '3', 'ACEITOS' => '1', 'AGUARDANDO' => '2', 'EXPIRADOS OU CANCELADOS' => '0'], $this->kpis($crawler));

        $this->postar('/indicacao/email', ['email' => 'carla@exemplo.com']);
        self::assertResponseStatusCodeSame(422);
        $this->postar('/indicacao/amigos/' . $aceito . '/reenviar');
        self::assertResponseStatusCodeSame(422);
    }

    #[TestDox('Expirado: passou de 7 dias do último envio; Reenviar reabre, até 3 vezes')]
    public function testExpiradoEReenvio(): void
    {
        $id = $this->convite($this->ana, 'fabio@exemplo.com', (new \DateTimeImmutable('-8 days'))->format('Y-m-d H:i:s'));

        $linha = $this->linha($this->pagina(), $id);
        self::assertSame('Expirado', $linha->attr('data-st'));
        self::assertCount(1, $linha->filter('.ac > button[data-cam-reenviar]'));
        self::assertCount(0, $linha->filter('.ac > button[data-cam-cancelar]'));

        foreach ([1, 2, 3] as $vez) {
            $resposta = $this->postar('/indicacao/amigos/' . $id . '/reenviar');
            self::assertTrue($resposta['ok'], (string) ($resposta['mensagem'] ?? ''));
            self::assertSame('Convite reenviado para fabio@exemplo.com.', $resposta['mensagem']);
        }
        $linha = $this->linha($this->pagina(), $id);
        self::assertSame('Enviado', $linha->attr('data-st'));
        self::assertStringContainsString('3/3', $linha->text());
        self::assertCount(1, $linha->filter('.ac > button[data-cam-reenviar][disabled]'));

        $resposta = $this->postar('/indicacao/amigos/' . $id . '/reenviar');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(ReenviarConviteDeAmigoUseCase::LIMITE, $resposta['mensagem']);
    }

    #[TestDox('Cancelar: só o em aberto; vira Cancelado e conta em EXPIRADOS OU CANCELADOS')]
    public function testCancelar(): void
    {
        $id = $this->convite($this->ana, 'gabi@exemplo.com', (new \DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s'));

        $resposta = $this->postar('/indicacao/amigos/' . $id . '/cancelar');
        self::assertSame('Convite cancelado.', $resposta['mensagem']);

        $crawler = $this->pagina();
        self::assertSame('Cancelado', $this->linha($crawler, $id)->attr('data-st'));
        self::assertSame('1', $this->kpis($crawler)['EXPIRADOS OU CANCELADOS']);

        $resposta = $this->postar('/indicacao/amigos/' . $id . '/cancelar');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(CancelarConviteDeAmigoUseCase::SO_EM_ABERTO, $resposta['mensagem']);
    }

    #[TestDox('Limpar: tira da lista só os convites da própria pessoa; o em aberto é cancelado junto; a linha fica no banco')]
    public function testLimpar(): void
    {
        $aberto = $this->convite($this->ana, 'hugo@exemplo.com', (new \DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s'));
        $outra = $this->usuario('Outra Pessoa', null);
        $this->em->flush();
        $deOutra = $this->convite($outra, 'ivo@exemplo.com', (new \DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s'));

        $resposta = $this->postar('/indicacao/amigos/limpar', ['ids' => [$aberto, $deOutra]]);
        self::assertSame('1 convite(s) limpo(s) da lista.', $resposta['mensagem']);

        self::assertCount(0, $this->linha($this->pagina(), $aberto));
        $linha = $this->conexao->fetchAssociative('SELECT limpa_em, cancelada_em FROM indicacao WHERE id = ?', [$aberto]);
        self::assertNotNull($linha['limpa_em']);
        self::assertNotNull($linha['cancelada_em']);
        self::assertNull($this->conexao->fetchOne('SELECT limpa_em FROM indicacao WHERE id = ?', [$deOutra]));

        $this->postar('/indicacao/amigos/limpar', ['ids' => [$deOutra]]);
        self::assertResponseStatusCodeSame(422);
    }

    #[TestDox('ação no convite de outra pessoa não acha nada; sem o token CSRF, 403')]
    public function testDonoETokenObrigatorios(): void
    {
        $outra = $this->usuario('Outra Pessoa', null);
        $this->em->flush();
        $deOutra = $this->convite($outra, 'joao@exemplo.com', (new \DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s'));

        $resposta = $this->postar('/indicacao/amigos/' . $deOutra . '/cancelar');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(ReenviarConviteDeAmigoUseCase::NAO_ENCONTRADO, $resposta['mensagem']);
        self::assertNull($this->conexao->fetchOne('SELECT cancelada_em FROM indicacao WHERE id = ?', [$deOutra]));

        $this->postar('/indicacao/amigos/' . $deOutra . '/reenviar', token: 'errado');
        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('reenvio recusado a quem já criou a conta depois do convite (a conta feita com o convite vencido não vira Aceito)')]
    public function testReenvioNaoVaiAQuemJaTemConta(): void
    {
        $id = $this->convite($this->ana, 'lara@exemplo.com', (new \DateTimeImmutable('-20 days'))->format('Y-m-d H:i:s'));
        $this->usuario('Lara', null, 'lara@exemplo.com')->setCreatedAt(new \DateTimeImmutable('-5 days'));
        $this->em->flush();
        self::assertSame('Expirado', $this->linha($this->pagina(), $id)->attr('data-st'));

        $resposta = $this->postar('/indicacao/amigos/' . $id . '/reenviar');

        self::assertResponseStatusCodeSame(422);
        self::assertSame(ReenviarConviteDeAmigoUseCase::JA_TEM_CONTA, $resposta['mensagem']);
        self::assertSame(0, (int) $this->conexao->fetchOne('SELECT reenvios FROM indicacao WHERE id = ?', [$id]));
    }

    #[TestDox('o aceito limpo da lista continua barrando convite novo; o cancelado reenviado não duplica um convite em aberto')]
    public function testDuplicidadeDepoisDeLimparOuCancelar(): void
    {
        $aceito = $this->convite($this->ana, 'mia@exemplo.com', (new \DateTimeImmutable('-2 days'))->format('Y-m-d H:i:s'));
        $this->usuario('Mia', null, 'mia@exemplo.com');
        $this->em->flush();
        $this->postar('/indicacao/amigos/limpar', ['ids' => [$aceito]]);
        $resposta = $this->postar('/indicacao/email', ['email' => 'mia@exemplo.com']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(IndicarPorEmailUseCase::JA_ACEITOU, $resposta['mensagem']);

        $cancelado = $this->convite($this->ana, 'nina@exemplo.com', (new \DateTimeImmutable('-3 days'))->format('Y-m-d H:i:s'), ['cancelada_em' => (new \DateTimeImmutable('-2 days'))->format('Y-m-d H:i:s')]);
        $this->convite($this->ana, 'nina@exemplo.com', (new \DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s'));
        $resposta = $this->postar('/indicacao/amigos/' . $cancelado . '/reenviar');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(IndicarPorEmailUseCase::JA_EM_ABERTO, $resposta['mensagem']);
    }

    #[TestDox('com o recurso "indique" desligado pelo Master, a tela e as ações dão 404')]
    public function testRecursoDesligado(): void
    {
        $id = $this->convite($this->ana, 'otto@exemplo.com', (new \DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s'));
        $token = (string) $this->pagina()->filter('[data-cam]')->attr('data-token');
        $estado = $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'indique']) ?? new RecursoEstado('indique');
        $estado->desativar(null, null, null, new \DateTimeImmutable());
        $this->em->persist($estado);
        $this->em->flush();

        $this->client->request('GET', '/indicacao/amigos');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/indicacao/amigos/' . $id . '/cancelar', server: ['HTTP_X_CSRF_TOKEN' => $token, 'CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertResponseStatusCodeSame(404);
        self::assertNull($this->conexao->fetchOne('SELECT cancelada_em FROM indicacao WHERE id = ?', [$id]));
    }
}
