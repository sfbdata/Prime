<?php

declare(strict_types=1);

namespace App\Tests\Pasta\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Permission\Permission;
use App\Entity\Tarefa\Tarefa;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Entity\Tenant\TenantRolePermission;
use App\Pasta\Controller\PastaControladoriaController;
use App\Pasta\Entity\PastaReu;
use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\PastaPrazo;
use App\Pasta\Service\AlertasDaPasta;
use App\Pasta\Service\AlertasDoCadastroDaPasta;
use App\Pasta\UseCase\SalvarCadastroDaPastaUseCase;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/** Controladoria da pasta, fatia A (spec central-documentos-controladoria): alertas somente leitura e o botão na pasta. */
#[CoversClass(PastaControladoriaController::class)]
#[CoversClass(AlertasDaPasta::class)]
#[CoversClass(AlertasDoCadastroDaPasta::class)]
#[CoversClass(SalvarCadastroDaPastaUseCase::class)]
final class PastaControladoriaTest extends JusPrimeWebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->instalarCsrfStorage();
    }

    #[TestDox('pasta sem nada vencido: sem alertas e contador zero')]
    public function testSemAlertas(): void
    {
        [$user, $tenant] = $this->criarAdmin();
        $pasta = $this->criarPasta($tenant);
        $this->logarComTenant($this->client, $user, $tenant);

        $r = $this->semAvisoDeCadastro($this->alertas($pasta));

        self::assertSame([], $r['alertas']);
        self::assertSame(0, $r['urgentes']);
    }

    #[TestDox('meta e prazo vencidos viram alertas de nível alta, com título, fato e providência')]
    public function testMetaEPrazoVencidos(): void
    {
        [$user, $tenant] = $this->criarAdmin();
        $pasta = $this->criarPasta($tenant);
        $meta = new Tarefa();
        $meta->setTitulo('Juntar procuração');
        $meta->setDescricao('...');
        $meta->setPrazo(new \DateTimeImmutable('-5 days'));
        $meta->setPasta($pasta);
        $meta->setTenant($tenant);
        $meta->setCriadoPor($user);
        $meta->addResponsavel($user);
        $this->em()->persist($meta);
        $pasta->getTarefas()->add($meta);
        $prazo = new PastaPrazo($tenant, $pasta, $user);
        $prazo->definir(PastaPrazo::TIPO_PRAZO, 'Contestação', new \DateTimeImmutable('-2 days'), null, null);
        $this->em()->persist($prazo);
        $this->em()->flush();
        $this->logarComTenant($this->client, $user, $tenant);

        $r = $this->semAvisoDeCadastro($this->alertas($pasta));

        $titulos = array_column($r['alertas'], 'titulo');
        self::assertContains('1 meta(s) vencida(s)', $titulos);
        self::assertContains('1 prazo(s) vencido(s)', $titulos);
        self::assertSame(2, $r['urgentes']);
        foreach ($r['alertas'] as $a) {
            self::assertSame('alta', $a['nivel']);
            self::assertNotSame('', $a['detalhe']);
            self::assertNotSame('', $a['sugestao']);
        }
        self::assertStringContainsString('Juntar procuração', json_encode($r['alertas'], JSON_UNESCAPED_UNICODE));
    }

    #[TestDox('prazo cumprido ou no futuro não gera alerta')]
    public function testPrazoCumpridoOuFuturo(): void
    {
        [$user, $tenant] = $this->criarAdmin();
        $pasta = $this->criarPasta($tenant);
        $futuro = new PastaPrazo($tenant, $pasta, $user);
        $futuro->definir(PastaPrazo::TIPO_PRAZO, 'Futuro', new \DateTimeImmutable('+3 days'), null, null);
        $this->em()->persist($futuro);
        $this->em()->flush();
        $this->logarComTenant($this->client, $user, $tenant);

        self::assertSame([], $this->semAvisoDeCadastro($this->alertas($pasta))['alertas']);
    }

    #[TestDox('pasta parada: 100 dias sem movimento é alta; 45 dias é baixa; 70 dias é média')]
    public function testPastaParada(): void
    {
        [$user, $tenant] = $this->criarAdmin();
        $this->logarComTenant($this->client, $user, $tenant);

        foreach ([100 => 'alta', 70 => 'media', 45 => 'baixa'] as $dias => $nivel) {
            $pasta = $this->criarPasta($this->em()->find(Tenant::class, $tenant->getId()));   // a requisição soltou a entidade
            $pasta->setDataAbertura(new \DateTimeImmutable('-' . $dias . ' days'));
            $this->em()->flush();
            $achados = array_values(array_filter($this->alertas($pasta)['alertas'], static fn (array $a): bool => str_starts_with($a['titulo'], 'Pasta parada')));
            self::assertCount(1, $achados, $dias . ' dias');
            self::assertSame($nivel, $achados[0]['nivel'], $dias . ' dias');
            self::assertSame('Pasta parada há ' . $dias . ' dias', $achados[0]['titulo']);
        }
    }

    #[TestDox('pasta de outro escritório responde 404')]
    public function testOutroEscritorio(): void
    {
        [$user, $tenant] = $this->criarAdmin();
        [, $outro] = $this->criarAdmin();
        $dele = $this->criarPasta($outro);
        $this->logarComTenant($this->client, $user, $tenant);

        $this->client->xmlHttpRequest('GET', '/pasta/' . $dele->getId() . '/controladoria');

        self::assertResponseStatusCodeSame(404);
    }

    #[TestDox('a pasta mostra o botão Controladoria, filho direto do corpo, e continua com a linha do tempo e as abas')]
    public function testBotaoNaPasta(): void
    {
        [$user, $tenant] = $this->criarAdmin();
        $pasta = $this->criarPasta($tenant);
        $this->logarComTenant($this->client, $user, $tenant);

        $c = $this->client->request('GET', '/pasta/' . $pasta->getId());

        self::assertResponseIsSuccessful();
        self::assertCount(1, $c->filter('.js-ctl-abrir'));
        self::assertSame('Controladoria', trim($c->filter('.js-ctl-abrir')->text()));
        self::assertStringContainsString('/pasta/' . $pasta->getId() . '/controladoria', (string) $c->filter('.js-ctl-abrir')->attr('data-url'));
        self::assertCount(1, $c->filter('.ps-and'), 'a linha do tempo continua na pasta');
        self::assertCount(1, $c->filter('.js-ctl-fundo > .ctl-painel > .ctl-topo'));
        self::assertDoesNotMatchRegularExpression('/[—–]/u', (string) $c->filter('.js-ctl-fundo')->html());
    }

    #[TestDox('o botão fica abaixo do menu lateral (z-index menor que o do menu e do fundo escuro)')]
    public function testBotaoFicaAbaixoDoMenuLateral(): void
    {
        $raiz = dirname(__DIR__, 3) . '/public/css/';
        preg_match('/\.ctl-btn \{[^}]*z-index:\s*(\d+)/', (string) file_get_contents($raiz . 'pasta-controladoria.css'), $botao);
        preg_match('/\.sidebar-backdrop \{[^}]*z-index:\s*(\d+)/', (string) file_get_contents($raiz . 'app.css'), $fundo);

        self::assertNotEmpty($botao);
        self::assertNotEmpty($fundo);
        self::assertLessThan((int) $fundo[1], (int) $botao[1]);
    }

    #[TestDox('cadastro incompleto: salva só com o nome do réu, fica com pendência e gera o alerta baixo; completo some o alerta')]
    public function testSalvarCadastroComPendenciaEDepoisCompleto(): void
    {
        [$user, $tenant] = $this->criarAdmin();
        $pasta = $this->criarPasta($tenant);
        $this->logarComTenant($this->client, $user, $tenant);

        $r = $this->salvar($pasta, ['reu' => 'maria  da silva']);
        self::assertTrue($r['ok']);
        self::assertFalse($r['completo']);
        $dados = $this->alertas($pasta);
        self::assertSame('MARIA DA SILVA', $dados['cadastro']['reu']);
        self::assertContains('Cadastro do réu incompleto', array_column($dados['alertas'], 'titulo'));
        self::assertSame(0, $dados['urgentes'], 'pendência de cadastro é baixa e não conta no botão');

        $r = $this->salvar($pasta, ['reu' => 'Maria da Silva', 'cpf' => '529.982.247-25', 'qualificacao' => 'Brasileira, casada, professora']);
        self::assertTrue($r['completo']);
        $dados = $this->alertas($pasta);
        self::assertSame('52998224725', $dados['cadastro']['cpf']);
        self::assertNotContains('Cadastro do réu incompleto', array_column($dados['alertas'], 'titulo'));
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM pasta_reu WHERE pasta_id = ?', [$pasta->getId()]), 'o réu principal é atualizado, não duplicado');
    }

    #[TestDox('cadastro da pasta: o documento do réu aceita CNPJ com letras (grava em maiúsculas); dígito errado é recusado')]
    public function testSalvarCadastroComCnpjComLetras(): void
    {
        [$user, $tenant] = $this->criarAdmin();
        $pasta = $this->criarPasta($tenant);
        $this->logarComTenant($this->client, $user, $tenant);

        $r = $this->salvar($pasta, ['reu' => 'Empresa Ré', 'cpf' => '12.abc.345/01de-36']);
        self::assertFalse($r['ok'] ?? false);

        $r = $this->salvar($pasta, ['reu' => 'Empresa Ré', 'cpf' => '12.abc.345/01de-35']);
        self::assertTrue($r['ok']);
        self::assertSame('12ABC34501DE35', $this->alertas($pasta)['cadastro']['cpf']);
    }

    #[TestDox('cadastro: CPF inválido, e-mail inválido, data inválida e dado sem nome do réu são recusados e nada é gravado')]
    public function testSalvarCadastroRecusas(): void
    {
        [$user, $tenant] = $this->criarAdmin();
        $pasta = $this->criarPasta($tenant);
        $this->logarComTenant($this->client, $user, $tenant);

        foreach ([['reu' => 'A', 'cpf' => '111.111.111-11'], ['reu' => 'A', 'email' => 'nao-e-email'], ['reu' => 'A', 'prescricao' => '2026-13-45'], ['cpf' => '529.982.247-25']] as $campos) {
            $this->salvar($pasta, $campos);
            self::assertResponseStatusCodeSame(422);
        }
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM pasta_reu WHERE pasta_id = ?', [$pasta->getId()]));
    }

    #[TestDox('alertas do cadastro: titular diferente do réu e prescrição próxima viram alta; prescrição longe não alerta')]
    public function testAlertasDoCadastro(): void
    {
        [$user, $tenant] = $this->criarAdmin();
        $pasta = $this->criarPasta($tenant);
        $this->logarComTenant($this->client, $user, $tenant);
        $this->salvar($pasta, ['reu' => 'Maria da Silva', 'titular_extrato' => 'JOSÉ PEREIRA', 'prescricao' => (new \DateTimeImmutable('+20 days'))->format('Y-m-d')]);

        $porTitulo = array_column($this->alertas($pasta)['alertas'], null, 'titulo');

        self::assertSame('alta', $porTitulo['Titular do extrato diferente do réu']['nivel']);
        self::assertStringContainsString('JOSÉ PEREIRA', $porTitulo['Titular do extrato diferente do réu']['detalhe']);
        self::assertSame('alta', $porTitulo['Prescrição próxima']['nivel']);

        $this->salvar($pasta, ['reu' => 'Maria da Silva', 'titular_extrato' => 'maria da silva', 'prescricao' => (new \DateTimeImmutable('+200 days'))->format('Y-m-d')]);
        $titulos = array_column($this->alertas($pasta)['alertas'], 'titulo');
        self::assertNotContains('Titular do extrato diferente do réu', $titulos);
        self::assertNotContains('Prescrição próxima', $titulos);

        $this->salvar($pasta, ['reu' => 'Maria da Silva', 'titular_extrato' => 'Maria da Silva', 'prescricao' => (new \DateTimeImmutable('-3 days'))->format('Y-m-d')]);
        $porTitulo = array_column($this->alertas($pasta)['alertas'], null, 'titulo');
        self::assertSame('alta', $porTitulo['Prescrição possivelmente ocorrida']['nivel']);
    }

    #[TestDox('duas pastas do mesmo escritório no mesmo contrato alertam as duas; outro escritório não entra')]
    public function testMesmoContrato(): void
    {
        [$user, $tenant] = $this->criarAdmin();
        [$outroUser, $outro] = $this->criarAdmin();
        $a = $this->criarPasta($tenant);
        $this->salvar0($a, $user, $tenant, ['contrato' => 'CT-123']);
        $this->logarComTenant($this->client, $user, $tenant);
        $tenant = $this->em()->find(Tenant::class, $tenant->getId());
        $b = $this->criarPasta($tenant);
        $dela = $this->criarPasta($this->em()->find(Tenant::class, $outro->getId()));
        $dela->setContrato('ct-123');
        $b->setContrato(' CT-123 ');
        $this->em()->flush();

        $achado = array_values(array_filter($this->alertas($a)['alertas'], static fn (array $x): bool => $x['titulo'] === 'Duas pastas no mesmo contrato'));

        self::assertCount(1, $achado);
        self::assertSame('alta', $achado[0]['nivel']);
        self::assertStringContainsString($b->getNup(), $achado[0]['detalhe']);
        self::assertStringNotContainsString($dela->getNup(), $achado[0]['detalhe']);
    }

    #[TestDox('leitor vê o cadastro mas não salva (403) e a resposta diz que não pode editar')]
    public function testLeitorNaoSalva(): void
    {
        [$user, $tenant] = $this->criarAdmin();
        $pasta = $this->criarPasta($tenant);
        $leitor = $this->criarLeitor($tenant);
        $this->logarComTenant($this->client, $leitor, $this->em()->find(Tenant::class, $tenant->getId()));

        self::assertFalse($this->alertas($pasta)['podeEditar']);
        $this->salvar($pasta, ['reu' => 'X']);
        self::assertResponseStatusCodeSame(403);
    }

    /** @param array<string, string> $campos */
    private function salvar(Pasta $pasta, array $campos): array
    {
        $this->client->xmlHttpRequest('POST', '/pasta/' . $pasta->getId() . '/controladoria/cadastro', ['_token' => 'TOKEN_' . PastaControladoriaController::idDoToken((int) $pasta->getId())] + $campos);

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    /** Grava o cadastro direto no caso de uso (preparo de cenário). @param array<string, string> $campos */
    private function salvar0(Pasta $pasta, User $user, Tenant $tenant, array $campos): void
    {
        static::getContainer()->get(SalvarCadastroDaPastaUseCase::class)->executar($pasta, $user, $tenant, new \App\Pasta\DTO\CadastroDaPastaInput(contrato: $campos['contrato'] ?? ''));
    }

    /** O aviso baixo de cadastro do réu incompleto aparece em toda pasta sem réu (desenho); os testes de outras regras o ignoram. */
    private function semAvisoDeCadastro(array $dados): array
    {
        $dados['alertas'] = array_values(array_filter($dados['alertas'], static fn (array $a): bool => $a['titulo'] !== 'Cadastro do réu incompleto'));

        return $dados;
    }

    /** @return array{alertas: list<array<string, string>>, urgentes: int, cadastro: array<string, mixed>, podeEditar: bool} */
    private function alertas(Pasta $pasta): array
    {
        $this->client->xmlHttpRequest('GET', '/pasta/' . $pasta->getId() . '/controladoria');
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function criarAdmin(): array
    {
        $tenant = new Tenant();
        $tenant->setName('Tenant Controladoria ' . uniqid());
        $this->em()->persist($tenant);
        $user = $this->novoUsuario('Admin Controladoria');
        $role = new TenantRole();
        $role->setTenant($tenant);
        $role->setName('Administrador ' . uniqid());
        $role->setIsSystem(true);
        $this->em()->persist($role);
        $ut = new UserTenant($user, $tenant);
        $ut->setTenantRole($role);
        $this->em()->persist($ut);
        $this->em()->flush();

        return [$user, $tenant];
    }

    private function criarLeitor(Tenant $tenant): User
    {
        $user = $this->novoUsuario('Leitor Controladoria');
        $role = new TenantRole();
        $role->setTenant($tenant);
        $role->setName('Leitor ' . uniqid());
        $role->setIsSystem(false);
        $this->em()->persist($role);
        foreach (['modules.pastas.view', 'resources.pasta.view'] as $codigo) {
            $perm = $this->em()->getRepository(Permission::class)->findOneBy(['code' => $codigo]);
            if ($perm === null) {
                $perm = new Permission();
                $perm->setCode($codigo);
                $perm->setDescription($codigo);
                $perm->setGroup(explode('.', $codigo)[0]);
                $this->em()->persist($perm);
            }
            $v = new TenantRolePermission();
            $v->setTenantRole($role);
            $v->setPermission($perm);
            $this->em()->persist($v);
            $role->getTenantRolePermissions()->add($v);
        }
        $ut = new UserTenant($user, $tenant);
        $ut->setTenantRole($role);
        $this->em()->persist($ut);
        $this->em()->flush();

        return $user;
    }

    private function novoUsuario(string $nome): User
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user = new User();
        $user->setEmail('ctl_' . uniqid() . '@test.com');
        $user->setFullName($nome);
        $user->setRoles(['ROLE_USER']);
        $user->setIsActive(true);
        $user->setPassword($hasher->hashPassword($user, 'senha123'));
        $this->em()->persist($user);

        return $user;
    }

    private function criarPasta(Tenant $tenant, string $rotulo = ''): Pasta
    {
        $pasta = new Pasta();
        $pasta->setNup('CT' . $rotulo . strtoupper(substr(uniqid(), -6)));
        $pasta->setTenant($tenant);
        $this->em()->persist($pasta);
        $this->em()->flush();

        return $pasta;
    }

    private function instalarCsrfStorage(): void
    {
        $storage = new class implements \Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface {
            public function getToken(string $tokenId): string
            {
                return 'TOKEN_' . $tokenId;
            }

            public function setToken(string $tokenId, string $token): void {}

            public function removeToken(string $tokenId): ?string
            {
                return null;
            }

            public function hasToken(string $tokenId): bool
            {
                return true;
            }

            public function clear(): void {}
        };

        static::getContainer()->set('security.csrf.token_storage', $storage);
    }
}
