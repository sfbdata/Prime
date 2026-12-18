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
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Whatsapp\Controller\CodigoDoDiaController;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Entity\EventoDaTrilhaDoWhatsapp;
use App\Whatsapp\Service\CodigoDoDia;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;
use Zenstruck\Foundry\Test\Factories;

/**
 * Código do dia, PR 5.1 (docs/specs/whatsapp-api-oficial-1812.md): as rotas JSON do modal F120 (ver o código de hoje
 * e conferir), as travas da tela do WhatsApp mais o vínculo com o escritório (B5: o Master da plataforma não vê o
 * código de um escritório que não é o dele) e o modal pronto com os textos do desenho.
 */
#[CoversClass(CodigoDoDiaController::class)]
final class CodigoDoDiaControllerTest extends JusPrimeWebTestCase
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
        $this->escritorio = TenantFactory::createOne(['name' => 'Escritório do código ' . uniqid()])->_real();
        $this->ligar();
        $this->liberarOEscritorio();
    }

    #[TestDox('colaborador com a permissão vê o código de hoje, sem cache')]
    public function testVeOCodigoDeHoje(): void
    {
        $this->entrar($this->usuario('comum', true));

        $this->client->request('GET', '/whatsapp/codigo-do-dia');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $codigo = static::getContainer()->get(CodigoDoDia::class)->deHoje($this->escritorio);
        self::assertSame(['codigo' => $codigo], $this->json());
    }

    #[TestDox('conferir: confere com os textos do desenho, formato inválido com o exemplo de hoje, e registra na trilha')]
    public function testConferir(): void
    {
        $usuario = $this->usuario('sistema', false);
        $this->entrar($usuario);
        $this->client->request('GET', '/whatsapp/codigo-do-dia');
        $codigo = $this->json()['codigo'];
        $token = $this->tokenCsrf();

        $this->client->request('POST', '/whatsapp/codigo-do-dia/conferir', ['_token' => $token, 'codigo' => strtolower($codigo)]);
        self::assertResponseIsSuccessful();
        self::assertSame([
            'ok' => true,
            'resultado' => 'confere',
            'titulo' => 'Código confere com o de hoje.',
            'descricao' => 'Quem passou esse código ao cliente tem o código de hoje, que só circula no nosso canal. Mesmo assim, confirme internamente quem está conduzindo a cobrança antes de liberar qualquer pagamento.',
            'textoPronto' => 'Conferência feita aqui no sistema do escritório: o código informado confere com o código de hoje. Ainda assim, qualquer pagamento só deve ser feito depois de confirmarmos por esta conversa o valor e a forma. Nunca pagamos por chave PIX enviada em outro número.',
            'pedeAviso' => false,
        ], $this->json());

        $this->client->request('POST', '/whatsapp/codigo-do-dia/conferir', ['_token' => $token, 'codigo' => 'KP48']);
        $resposta = $this->json();
        self::assertSame('formato_invalido', $resposta['resultado']);
        self::assertSame('O código tem duas letras e três números, como ' . $codigo . '. Peça ao cliente que copie exatamente o que recebeu.', $resposta['descricao']);

        $eventos = $this->em->getRepository(EventoDaTrilhaDoWhatsapp::class)->findBy(['tenant' => $this->escritorio->getId()], ['id' => 'ASC']);
        self::assertSame([['resultado' => 'confere'], ['resultado' => 'formato_invalido']], array_map(static fn (EventoDaTrilhaDoWhatsapp $e): array => $e->getDados(), $eventos));
        self::assertSame($usuario->getId(), $eventos[0]->getUsuario()?->getId());
    }

    #[TestDox('CSRF inválido: 403 com o aviso de sessão expirada, sem registrar')]
    public function testCsrfInvalido(): void
    {
        $this->entrar($this->usuario('sistema', false));

        $this->client->request('POST', '/whatsapp/codigo-do-dia/conferir', ['_token' => 'invalido', 'codigo' => 'KP 482']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(['ok' => false, 'erro' => 'Sua sessão expirou. Recarregue a página e tente de novo.'], $this->json());
        self::assertSame([], $this->em->getRepository(EventoDaTrilhaDoWhatsapp::class)->findBy(['tenant' => $this->escritorio->getId()]));
    }

    #[TestDox('sem a permissão do módulo: 403 nas duas rotas')]
    public function testSemPermissao(): void
    {
        $this->entrar($this->usuario('comum', false));

        $this->client->request('GET', '/whatsapp/codigo-do-dia');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/whatsapp/codigo-do-dia/conferir', ['codigo' => 'KP 482']);
        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('B5: o Master da plataforma, sem vínculo com o escritório, não vê o código dele')]
    public function testMasterSemVinculo(): void
    {
        $master = UserFactory::createOne(['fullName' => 'Master da plataforma', 'roles' => ['ROLE_USER', 'ROLE_SUPER_ADMIN']])->_real();
        $this->entrar($master);

        $this->client->request('GET', '/whatsapp/codigo-do-dia');

        // Sem vínculo, o sistema nem aceita o escritório na sessão (vai para a escolha de escritório); se aceitasse, a
        // trava do vínculo no controller daria 403.
        self::assertContains($this->client->getResponse()->getStatusCode(), [302, 403]);
        self::assertStringNotContainsString(static::getContainer()->get(CodigoDoDia::class)->deHoje($this->escritorio), (string) $this->client->getResponse()->getContent());
    }

    #[TestDox('modal F120 pronto: textos do desenho, arranjo por filho direto, os dois envios na conversa, nada dos avisos do 5.2, e sem o código no HTML')]
    public function testModalDoDesenho(): void
    {
        $this->entrar($this->usuario('sistema', false));
        $this->client->request('GET', '/whatsapp/codigo-do-dia');
        $modal = new Crawler($this->renderizarModal());

        self::assertCount(1, $modal->filter('.wa-seg[hidden] > .wa-seg-fundo > .waC.wa-seg-caixa > .waH'));
        self::assertSame('Verificação de segurança do cliente', trim($modal->filter('.wa-seg-caixa > .waH')->text()));
        self::assertSame('Código de hoje · troca às 00:00', $modal->filter('.wa-seg-topo .waNota.wa-seg-troca')->text());
        self::assertSame('Não publique o código em grupo nem envie sem o cliente pedir.', $modal->filter('.wa-seg-explica > .waNota')->text());
        self::assertSame('Código informado ao cliente', $modal->filter('.wa-seg-corpo > form.waLin > label')->text());
        self::assertSame('Ex.: KP 482', $modal->filter('.wa-seg-corpo > form.waLin > input')->attr('placeholder'));
        self::assertSame('Verificar', trim($modal->filter('.wa-seg-corpo > form.waLin > button.waB1')->text()));
        self::assertSame('Texto pronto para o cliente', $modal->filter('[data-wa-seg-resultado] > .wa-seg-pronto-rotulo')->text());
        self::assertSame('Copiar', trim($modal->filter('[data-wa-seg-resultado] > .waLin > button.waB2')->text()));
        self::assertSame('Como tirar o golpista do ar', $modal->filter('.wa-seg-roteiro > .wa-seg-roteiro-titulo')->text());
        self::assertSame(
            ['Quem foi abordado denuncia no próprio aparelho', 'Denúncia de marca, feita pelo escritório', 'Aviso aos clientes'],
            $modal->filter('.wa-seg-roteiro > .waRot > .wa-seg-passo > b')->each(static fn (Crawler $b): string => $b->text()),
        );
        self::assertSame('Fechar', trim($modal->filter('.wa-seg-corpo > .waLin.wa-seg-rodape > button.waB2[data-wa-seg-fechar]')->text()));
        self::assertSame('Enviar nesta conversa', trim($modal->filter('[data-wa-seg-resultado] > .waLin > button.waB1[data-wa-seg-enviar]')->text()));
        self::assertSame('Enviar aviso ao cliente', trim($modal->filter('.wa-seg-corpo > .waLin.wa-seg-rodape > button.waB2[data-wa-seg-aviso]')->text()));
        self::assertSame('', $modal->filter('[data-wa-seg-codigo]')->text(), 'o código vem do servidor a cada abertura');
        foreach (['Avisar meus clientes', 'Avisar toda a base'] as $depois) {
            self::assertStringNotContainsString($depois, $modal->html());
        }
        self::assertCount(0, $modal->filter('.modal, .card, .btn'));
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    /** O partial com a sessão do navegador no RequestStack (o csrf_token do modal é o da sessão). */
    private function renderizarModal(): string
    {
        $pilha = static::getContainer()->get(RequestStack::class);
        $pilha->push($this->client->getRequest());
        try {
            return static::getContainer()->get(Environment::class)->render('whatsapp/_codigo_do_dia.html.twig');
        } finally {
            $pilha->pop();
        }
    }

    /** Token CSRF da intenção, na sessão do navegador (molde: `ConexoesNoPerfilControllerTest::tokenCsrf`). */
    private function tokenCsrf(): string
    {
        $pilha = static::getContainer()->get(RequestStack::class);
        $request = $this->client->getRequest();
        $pilha->push($request);
        try {
            $token = (string) static::getContainer()->get(CsrfTokenManagerInterface::class)->getToken(CodigoDoDiaController::CSRF);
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

    /** @param 'sistema'|'comum' $perfil 'sistema' é o primário (e passa pelo bypass do PermissionChecker) */
    private function usuario(string $perfil, bool $comPermissao): User
    {
        $user = UserFactory::createOne(['fullName' => 'Usuário do código', 'roles' => ['ROLE_USER']])->_real();
        $papel = (new TenantRole())->setTenant($this->escritorio)->setName('Perfil do código ' . uniqid())->setIsSystem($perfil === 'sistema');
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
