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
use App\Master\Service\RegraDosMasters;
use App\Shared\Telefone\TelefoneE164;
use App\Tenant\Enum\SituacaoNaEquipe;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Tests\Whatsapp\Falso\ClienteDaMetaFalso;
use App\Whatsapp\Controller\NovaConversaDoWhatsappController;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\ModeloDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDoModelo;
use App\Whatsapp\Enum\SituacaoDoModelo;
use App\Whatsapp\Meta\ClienteDaMetaHttp;
use App\Whatsapp\Service\CofreDoWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Zenstruck\Foundry\Test\Factories;

/**
 * As rotas da "Nova conversa" (PR 2.5c): procurar pelo telefone e criar a conversa com um modelo aprovado. Mesmo acesso
 * e mesmo CSRF da central: sem o módulo 403, Master sem vínculo ativo 403 (B5), token errado 403.
 */
#[CoversClass(NovaConversaDoWhatsappController::class)]
final class NovaConversaDoWhatsappTest extends JusPrimeWebTestCase
{
    use CenarioDoWhatsapp;
    use Factories;

    private const TELEFONE = '+55 61 99999-8888';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private ClienteDaMetaFalso $meta;
    private Tenant $escritorio;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->meta = new ClienteDaMetaFalso();
        static::getContainer()->set(ClienteDaMetaHttp::class, $this->meta);
        static::getContainer()->set(CofreDoWhatsapp::class, self::cofreDeTeste());
        [$this->escritorio] = $this->escritorioConectado('PN-NOVA-' . uniqid(), 'WABA-NOVA-' . uniqid());
        $configuracao = new ConfiguracaoDoWhatsapp($this->escritorio);
        $configuracao->liberarPeloMaster();
        $this->em->persist($configuracao);
        $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'whatsapp'])?->reativar(null, new \DateTimeImmutable());
        $this->em->flush();
    }

    #[TestDox('Feliz: cria a conversa com o responsável, manda o modelo e devolve o id; a lista e a busca seguintes a enxergam')]
    public function testCriaConversa(): void
    {
        $eu = $this->usuario(primario: false);
        $this->entrar($eu);
        $modelo = $this->modelo($this->escritorio, SituacaoDoModelo::Aprovado);

        $r = $this->json('POST', '/whatsapp/central/nova-conversa', $this->pedido($modelo));

        self::assertResponseStatusCodeSame(200);
        self::assertTrue($r['ok']);
        $conversa = $this->em->getRepository(ConversaDoWhatsapp::class)->find($r['conversaId']);
        self::assertSame($eu->getId(), $conversa?->getResponsavel()?->getId());
        self::assertCount(1, $this->meta->modelosEnviados);
        self::assertSame('5561999998888', $this->meta->modelosEnviados[0]['destino']);

        $achou = $this->json('GET', '/whatsapp/central/nova-conversa/procurar?telefone=' . rawurlencode('(61) 99999-8888'));
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['ok' => true, 'conversaId' => $r['conversaId'], 'visivel' => true, 'existe' => true], $achou);
    }

    #[TestDox('Já existe: 409 com o id para quem vê e sem o id para quem não vê; nada é enviado')]
    public function testJaExiste(): void
    {
        $outraPessoa = $this->usuario(primario: false);
        $conversa = $this->conversa($this->escritorio, '5561999998888');
        $modelo = $this->modelo($this->escritorio, SituacaoDoModelo::Aprovado);
        $this->entrar($this->usuario(primario: false));

        $r = $this->json('POST', '/whatsapp/central/nova-conversa', $this->pedido($modelo));
        self::assertResponseStatusCodeSame(409);
        self::assertFalse($r['ok']);
        self::assertSame($conversa->getId(), $r['conversaId']);

        $this->em->getConnection()->executeStatement('UPDATE whatsapp_conversa SET responsavel_id = ? WHERE id = ?', [$outraPessoa->getId(), $conversa->getId()]);
        $r = $this->json('POST', '/whatsapp/central/nova-conversa', $this->pedido($modelo));
        self::assertResponseStatusCodeSame(409);
        self::assertNull($r['conversaId']);
        $procura = $this->json('GET', '/whatsapp/central/nova-conversa/procurar?telefone=' . rawurlencode(self::TELEFONE));
        self::assertSame(['ok' => true, 'conversaId' => null, 'visivel' => false, 'existe' => true], $procura);
        self::assertSame([], $this->meta->chamadas);
    }

    #[TestDox('422: telefone inválido, nome vazio, modelo de outro escritório, e modelo não aprovado, todos sem criar conversa')]
    public function testRecusas(): void
    {
        $modelo = $this->modelo($this->escritorio, SituacaoDoModelo::Aprovado);
        [$outro] = $this->escritorioConectado('PN-OUTRO-' . uniqid(), 'WABA-OUTRO-' . uniqid());
        $modeloDoOutro = $this->modelo($outro, SituacaoDoModelo::Aprovado);
        $pendente = $this->modelo($this->escritorio, SituacaoDoModelo::Pendente);
        $this->entrar($this->usuario(primario: false));

        $r = $this->json('POST', '/whatsapp/central/nova-conversa', ['telefone' => '123'] + $this->pedido($modelo));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Informe o telefone com DDD, por exemplo +55 61 99999-8888.', $r['erro']);
        $this->json('GET', '/whatsapp/central/nova-conversa/procurar?telefone=123');
        self::assertResponseStatusCodeSame(422);

        $this->json('POST', '/whatsapp/central/nova-conversa', ['nome' => ' '] + $this->pedido($modelo));
        self::assertResponseStatusCodeSame(422);

        $this->json('POST', '/whatsapp/central/nova-conversa', $this->pedido($modeloDoOutro));
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->em->getRepository(ConversaDoWhatsapp::class)->count(['tenant' => $this->escritorio]));

        $r = $this->json('POST', '/whatsapp/central/nova-conversa', $this->pedido($pendente));
        self::assertResponseStatusCodeSame(422);
        self::assertFalse($r['ok']);
        self::assertArrayNotHasKey('conversaId', $r);
        self::assertSame(0, $this->em->getRepository(ConversaDoWhatsapp::class)->count(['tenant' => $this->escritorio]));
        self::assertSame([], $this->meta->chamadas);
    }

    #[TestDox('Cota de destinatários esgotada: 422 com o id da conversa criada, para a tela abri-la')]
    public function testCotaEsgotadaDevolveOId(): void
    {
        $conexao = $this->em->getRepository(ConexaoWhatsapp::class)->findOneBy(['tenant' => $this->escritorio]);
        self::assertNotNull($conexao);
        $conexao->atualizarDaMeta('Escritório', 'GREEN', 0, false);
        $this->em->flush();
        $modelo = $this->modelo($this->escritorio, SituacaoDoModelo::Aprovado);
        $this->entrar($this->usuario(primario: false));

        $r = $this->json('POST', '/whatsapp/central/nova-conversa', $this->pedido($modelo));

        self::assertResponseStatusCodeSame(422);
        self::assertFalse($r['ok']);
        self::assertNotNull($this->em->getRepository(ConversaDoWhatsapp::class)->find($r['conversaId']));
        self::assertSame([], $this->meta->chamadas);
    }

    #[TestDox('Corpo com tipos errados (modeloId texto, valores que não é lista) é recusado com 422, sem erro de servidor')]
    public function testTiposErrados(): void
    {
        $this->entrar($this->usuario(primario: false));
        $modelo = $this->modelo($this->escritorio, SituacaoDoModelo::Aprovado);

        $this->json('POST', '/whatsapp/central/nova-conversa', ['modeloId' => (string) $modelo->getId()] + $this->pedido($modelo));
        self::assertResponseStatusCodeSame(422);
        $this->json('POST', '/whatsapp/central/nova-conversa', ['valores' => 'Ana'] + $this->pedido($modelo));
        self::assertResponseStatusCodeSame(422);
    }

    #[TestDox('Sem o módulo WhatsApp: 403 nas duas rotas')]
    public function testSemModulo(): void
    {
        $this->entrar($this->usuario(primario: false, permissoes: []));
        $modelo = $this->modelo($this->escritorio, SituacaoDoModelo::Aprovado);

        $this->client->request('GET', '/whatsapp/central/nova-conversa/procurar?telefone=' . rawurlencode(self::TELEFONE));
        self::assertResponseStatusCodeSame(403);
        $this->json('POST', '/whatsapp/central/nova-conversa', $this->pedido($modelo, '1'));
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->meta->chamadas);
    }

    #[TestDox('Token CSRF inválido ou ausente: 403 e nada é criado')]
    public function testCsrfInvalido(): void
    {
        $this->entrar($this->usuario(primario: false));
        $modelo = $this->modelo($this->escritorio, SituacaoDoModelo::Aprovado);

        $this->json('POST', '/whatsapp/central/nova-conversa', $this->pedido($modelo, 'errado'));
        self::assertResponseStatusCodeSame(403);
        $this->json('POST', '/whatsapp/central/nova-conversa', ['nome' => 'Ana', 'telefone' => self::TELEFONE, 'modeloId' => $modelo->getId(), 'valores' => ['Ana', '20/12']]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->em->getRepository(ConversaDoWhatsapp::class)->count(['tenant' => $this->escritorio]));
    }

    #[TestDox('B5: o Master que não é membro ativo do escritório recebe 403 nas duas rotas')]
    public function testMasterSemVinculo(): void
    {
        $modelo = $this->modelo($this->escritorio, SituacaoDoModelo::Aprovado);
        $masterDeFora = $this->usuario(primario: false, papeis: [RegraDosMasters::PAPEL_MASTER]);
        $vinculo = $this->em->getRepository(UserTenant::class)->findOneBy(['user' => $masterDeFora, 'tenant' => $this->escritorio]);
        self::assertNotNull($vinculo);
        $vinculo->alterarSituacao(SituacaoNaEquipe::Suspenso);
        $this->em->flush();
        $this->entrar($masterDeFora);

        $this->client->request('GET', '/whatsapp/central/nova-conversa/procurar?telefone=' . rawurlencode(self::TELEFONE));
        self::assertResponseStatusCodeSame(403);
        $this->json('POST', '/whatsapp/central/nova-conversa', $this->pedido($modelo, 'TOKEN_whatsapp_central'));
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->meta->chamadas);
    }

    #[TestDox('Conversa de outro escritório com o mesmo telefone não é achada nem barra a criação aqui')]
    public function testOutroEscritorioNaoAcha(): void
    {
        [$outro] = $this->escritorioConectado('PN-OUTRO-' . uniqid(), 'WABA-OUTRO-' . uniqid());
        $this->conversa($outro, '5561999998888');
        $this->entrar($this->usuario(primario: false));
        $modelo = $this->modelo($this->escritorio, SituacaoDoModelo::Aprovado);

        $r = $this->json('GET', '/whatsapp/central/nova-conversa/procurar?telefone=' . rawurlencode(self::TELEFONE));
        self::assertSame(['ok' => true, 'conversaId' => null, 'visivel' => false, 'existe' => false], $r);

        $this->json('POST', '/whatsapp/central/nova-conversa', $this->pedido($modelo));
        self::assertResponseStatusCodeSame(200);
        self::assertSame(1, $this->em->getRepository(ConversaDoWhatsapp::class)->count(['tenant' => $this->escritorio]));
    }

    /** @return array<string, mixed> */
    private function pedido(ModeloDoWhatsapp $modelo, ?string $token = null): array
    {
        return ['_token' => $token ?? $this->token(), 'nome' => 'Ana Souza', 'telefone' => self::TELEFONE, 'modeloId' => $modelo->getId(), 'valores' => ['Ana', '20/12']];
    }

    private function modelo(Tenant $tenant, SituacaoDoModelo $situacao): ModeloDoWhatsapp
    {
        $modelo = ModeloDoWhatsapp::daMeta($tenant, '777' . random_int(1000, 9999), 'lembrete_' . uniqid(), 'pt_BR', CategoriaDoModelo::Utilidade, $situacao, 'Olá, {{1}}. Sua audiência é em {{2}}.', [], new \DateTimeImmutable());
        $this->em->persist($modelo);
        $this->em->flush();

        return $modelo;
    }

    private function conversa(Tenant $tenant, string $telefone): ConversaDoWhatsapp
    {
        $contato = new ContatoDoWhatsapp($tenant, TelefoneE164::deDigitos($telefone), null, new \DateTimeImmutable());
        $conversa = new ConversaDoWhatsapp($tenant, $contato);
        $this->em->persist($contato);
        $this->em->persist($conversa);
        $this->em->flush();

        return $conversa;
    }

    /**
     * @param list<string> $papeis
     * @param list<string> $permissoes
     */
    private function usuario(bool $primario, array $papeis = ['ROLE_USER'], array $permissoes = ['modules.whatsapp.view']): User
    {
        $this->escritorio = $this->em->getReference(Tenant::class, $this->escritorio->getId());
        $user = UserFactory::createOne(['fullName' => 'Pessoa ' . uniqid(), 'roles' => $papeis])->_real();
        $papel = (new TenantRole())->setTenant($this->escritorio)->setName('Perfil ' . uniqid())->setIsSystem($primario);
        $this->em->persist($papel);
        foreach ($permissoes as $codigo) {
            $permissao = $this->em->getRepository(Permission::class)->findOneBy(['code' => $codigo]);
            if (null === $permissao) {
                $permissao = (new Permission())->setCode($codigo)->setDescription('Acesso ao módulo')->setGroup('modules');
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

    private function token(): string
    {
        $tela = $this->client->request('GET', '/whatsapp');

        return (string) $tela->filter('[data-whatsapp-central]')->attr('data-csrf');
    }

    /**
     * @param array<string, mixed>|null $corpo
     *
     * @return array<string, mixed>
     */
    private function json(string $metodo, string $url, ?array $corpo = null): array
    {
        $this->client->request($metodo, $url, [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], null === $corpo ? null : json_encode($corpo, \JSON_THROW_ON_ERROR));
        $resposta = json_decode((string) $this->client->getResponse()->getContent(), true);

        return \is_array($resposta) ? $resposta : [];
    }
}
