<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Functional;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Permission\Permission;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Entity\Tenant\TenantRolePermission;
use App\Master\Entity\RecursoEstado;
use App\Shared\Telefone\TelefoneE164;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Whatsapp\Controller\AlertaController;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ModeloDeAlerta;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * Aba Alerta, PR 5.2 (docs/specs/whatsapp-api-oficial-1812.md): as rotas JSON (abrir, destinatários, prévia, salvar e
 * excluir modelo), as travas da tela do WhatsApp com o vínculo e, por cima, só o primário (§5).
 */
#[CoversClass(AlertaController::class)]
final class AlertaControllerTest extends JusPrimeWebTestCase
{
    use Factories;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $escritorio;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->escritorio = TenantFactory::createOne(['name' => 'Escritório do alerta ' . uniqid()])->_real();
        $this->ligar();
        $this->liberarOEscritorio();
    }

    #[TestDox('primário: abre a aba, lista quem recebe, vê a prévia, salva e exclui modelo; tudo sem cache')]
    public function testFluxoDoPrimario(): void
    {
        $this->contato('Ana Souza', '5561999990001');
        $this->entrar($this->usuario(true, true));

        $this->client->request('GET', '/whatsapp/alerta', ['numero' => '61 99999-0002']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $aba = $this->json();
        self::assertTrue($aba['ok']);
        self::assertSame('(61) 99999-0002', $aba['numeroDoGolpista']);
        self::assertStringContainsString('{primeiro_nome}', $aba['textoPadrao']);
        self::assertStringContainsString('Olá, Marcos.', $aba['previaDoPadrao']);
        self::assertSame([], $aba['modelos']);
        self::assertSame(1, $aba['publico']['elegiveis']);

        $this->client->request('GET', '/whatsapp/alerta/destinatarios');
        self::assertResponseIsSuccessful();
        self::assertSame('Ana Souza', $this->json()['destinatarios'][0]['nome']);

        $token = $this->tokenCsrf();
        $this->client->request('POST', '/whatsapp/alerta/previa', ['_token' => $token, 'texto' => 'Oi, {primeiro_nome}!']);
        self::assertSame(['ok' => true, 'previa' => 'Oi, Marcos!'], $this->json());

        $this->client->request('POST', '/whatsapp/alerta/modelos', ['_token' => $token, 'nome' => 'Golpe do PIX', 'texto' => 'Oi, {nome}.']);
        self::assertResponseIsSuccessful();
        $modelo = $this->json()['modelo'];
        self::assertSame('Golpe do PIX', $modelo['nome']);
        self::assertNull($modelo['situacaoNaMeta']);
        self::assertNull($this->json()['aviso']);

        $this->client->request('POST', '/whatsapp/alerta/modelos/' . $modelo['id'] . '/excluir', ['_token' => $token]);
        self::assertSame(['ok' => true], $this->json());
        self::assertNull($this->em->getRepository(ModeloDeAlerta::class)->find($modelo['id']));
    }

    #[TestDox('recusas com a mensagem pronta: 422 com o máximo preenchido, 404 para modelo de outro escritório')]
    public function testRecusas(): void
    {
        $outro = TenantFactory::createOne()->_real();
        $doOutro = new ModeloDeAlerta($outro, 'Do outro', 'Texto', null, new \DateTimeImmutable());
        $this->em->persist($doOutro);
        $this->em->flush();
        $this->entrar($this->usuario(true, true));
        $this->client->request('GET', '/whatsapp/alerta');
        $token = $this->tokenCsrf();

        $this->client->request('POST', '/whatsapp/alerta/modelos', ['_token' => $token, 'nome' => str_repeat('n', 81), 'texto' => 'Texto']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['ok' => false, 'erro' => 'O nome do modelo tem no máximo 80 caracteres.'], $this->json());

        $this->client->request('GET', '/whatsapp/alerta', ['numero' => '123']);
        self::assertResponseStatusCodeSame(422);

        $this->client->request('POST', '/whatsapp/alerta/modelos/' . $doOutro->getId() . '/excluir', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(['ok' => false, 'erro' => 'Modelo não encontrado.'], $this->json());
        // O filtro de tenant esconde o modelo do outro escritório no ORM: confere direto no banco.
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM whatsapp_modelo_de_alerta WHERE id = ?', [$doOutro->getId()]));
    }

    #[TestDox('com 30 modelos salvos, o novo entra e a resposta avisa qual saiu')]
    public function testAvisoDoMaisAntigo(): void
    {
        for ($i = 1; $i <= 30; ++$i) {
            $this->em->persist(new ModeloDeAlerta($this->escritorio, 'Modelo ' . $i, 'Texto', null, new \DateTimeImmutable()));
            $this->em->flush();
        }
        $this->entrar($this->usuario(true, true));
        $this->client->request('GET', '/whatsapp/alerta');

        $this->client->request('POST', '/whatsapp/alerta/modelos', ['_token' => $this->tokenCsrf(), 'nome' => 'Golpe novo', 'texto' => 'Texto']);

        self::assertResponseIsSuccessful();
        self::assertSame('O modelo mais antigo, Modelo 1, foi substituído.', $this->json()['aviso']);
        self::assertSame('Golpe novo', $this->json()['modelo']['nome']);
    }

    #[TestDox('CSRF inválido: 403 com o aviso de sessão expirada, sem salvar')]
    public function testCsrfInvalido(): void
    {
        $this->entrar($this->usuario(true, true));

        $this->client->request('POST', '/whatsapp/alerta/modelos', ['_token' => 'invalido', 'nome' => 'Golpe', 'texto' => 'Texto']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(['ok' => false, 'erro' => 'Sua sessão expirou. Recarregue a página e tente de novo.'], $this->json());
        self::assertSame([], $this->em->getRepository(ModeloDeAlerta::class)->findBy(['tenant' => $this->escritorio->getId()]));
    }

    #[TestDox('colaborador com a permissão do módulo, mas que não é o primário: 403 com o aviso, em todas as rotas')]
    public function testColaboradorNaoEPrimario(): void
    {
        $this->entrar($this->usuario(false, true));
        $this->client->request('GET', '/whatsapp/alerta');
        self::assertResponseStatusCodeSame(403);
        self::assertSame(['ok' => false, 'erro' => 'Só o responsável pelo WhatsApp do escritório usa a aba Alerta.'], $this->json());

        $token = $this->tokenCsrf();
        $this->client->request('GET', '/whatsapp/alerta/destinatarios');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/whatsapp/alerta/previa', ['_token' => $token, 'texto' => 'Oi']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/whatsapp/alerta/modelos', ['_token' => $token, 'nome' => 'Golpe', 'texto' => 'Texto']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->em->getRepository(ModeloDeAlerta::class)->findBy(['tenant' => $this->escritorio->getId()]));
    }

    #[TestDox('sem a permissão do módulo: 403')]
    public function testSemPermissao(): void
    {
        $this->entrar($this->usuario(false, false));

        $this->client->request('GET', '/whatsapp/alerta');

        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('B5: o Master da plataforma, sem vínculo com o escritório, não vê a lista de clientes')]
    public function testMasterSemVinculo(): void
    {
        $this->contato('Cliente Sigiloso', '5561999990003');
        $master = UserFactory::createOne(['fullName' => 'Master da plataforma', 'roles' => ['ROLE_USER', 'ROLE_SUPER_ADMIN']])->_real();
        $this->entrar($master);

        $this->client->request('GET', '/whatsapp/alerta/destinatarios');

        // Sem vínculo, o sistema nem aceita o escritório na sessão (vai para a escolha de escritório); se aceitasse, a
        // trava do vínculo no controller daria 403. O que importa: a lista não sai.
        self::assertContains($this->client->getResponse()->getStatusCode(), [302, 403]);
        self::assertStringNotContainsString('Cliente Sigiloso', (string) $this->client->getResponse()->getContent());
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function contato(string $nome, string $digitos): void
    {
        $telefone = TelefoneE164::deDigitos($digitos);
        $contato = new ContatoDoWhatsapp($this->escritorio, $telefone, null, new \DateTimeImmutable());
        $contato->atualizarDoWhatsapp($nome, $telefone, null);
        $this->em->persist($contato);
        $this->em->flush();
    }

    /** Token CSRF da intenção, na sessão do navegador (molde: `CodigoDoDiaControllerTest::tokenCsrf`). */
    private function tokenCsrf(): string
    {
        $pilha = static::getContainer()->get(RequestStack::class);
        $request = $this->client->getRequest();
        $pilha->push($request);
        try {
            $token = (string) static::getContainer()->get(CsrfTokenManagerInterface::class)->getToken(AlertaController::CSRF);
            $request->getSession()->save();

            return $token;
        } finally {
            $pilha->pop();
        }
    }

    private function liberarOEscritorio(): void
    {
        $configuracao = new ConfiguracaoDoWhatsapp($this->escritorio);
        $configuracao->liberarPeloMaster();
        $this->em->persist($configuracao);
        $this->em->flush();
    }

    private function ligar(): void
    {
        $estado = $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'whatsapp']);
        if ($estado !== null) {
            $estado->reativar(null, new \DateTimeImmutable());
            $this->em->flush();
        }
    }

    /** O primário é o perfil de sistema (e passa pelo bypass do PermissionChecker). */
    private function usuario(bool $primario, bool $comPermissao): User
    {
        $user = UserFactory::createOne(['fullName' => 'Usuário do alerta', 'roles' => ['ROLE_USER']])->_real();
        $papel = (new TenantRole())->setTenant($this->escritorio)->setName('Perfil do alerta ' . uniqid())->setIsSystem($primario);
        $this->em->persist($papel);
        if ($comPermissao) {
            $permissao = $this->em->getRepository(Permission::class)->findOneBy(['code' => 'modules.whatsapp.view']);
            if ($permissao === null) {
                $permissao = (new Permission())->setCode('modules.whatsapp.view')->setDescription('Acesso ao módulo WhatsApp')->setGroup('modules');
                $this->em->persist($permissao);
            }
            $concessao = (new TenantRolePermission())->setTenantRole($papel)->setPermission($permissao);
            $this->em->persist($concessao);
            $papel->getTenantRolePermissions()->add($concessao);
        }
        $this->em->persist((new UserTenant($user, $this->escritorio))->setTenantRole($papel));
        $this->em->flush();

        return $user;
    }

    private function entrar(User $user): void
    {
        $this->logarComTenant($this->client, $user, $this->escritorio);
    }
}
