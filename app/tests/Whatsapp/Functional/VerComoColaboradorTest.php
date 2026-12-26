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
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Whatsapp\Controller\VerComoColaboradorController;
use App\Whatsapp\Entity\AtendimentoDoWhatsapp;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\DirecaoDaMensagem;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\EventListener\SoLeituraNoVerComoListener;
use App\Whatsapp\Service\VerComoColaborador;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Zenstruck\Foundry\Test\Factories;

/**
 * "Ver como colaborador" da engrenagem (F41, desenho L1308; spec whatsapp-api-oficial-1812 §5): só o primário escolhe
 * um colaborador; a lista, a conversa e a tela passam a ser as que o colaborador vê (B4), e nada se escreve enquanto
 * a visão dura.
 */
#[CoversClass(VerComoColaboradorController::class)]
#[CoversClass(VerComoColaborador::class)]
#[CoversClass(SoLeituraNoVerComoListener::class)]
final class VerComoColaboradorTest extends JusPrimeWebTestCase
{
    use CenarioDoWhatsapp;
    use Factories;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $escritorio;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        [$this->escritorio] = $this->escritorioConectado('PN-VERCOMO-' . uniqid(), 'WABA-VERCOMO-' . uniqid());
        $configuracao = new ConfiguracaoDoWhatsapp($this->escritorio);
        $configuracao->liberarPeloMaster();
        $this->em->persist($configuracao);
        $estado = $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'whatsapp']);
        $estado?->reativar(null, new \DateTimeImmutable());
        $this->em->flush();
    }

    #[TestDox('A lista da janela: só colaboradores ativos com o WhatsApp, sem quem pede, sem primários e sem gente de fora')]
    public function testColaboradoresQuePodemSerEscolhidos(): void
    {
        $primario = $this->usuario(primario: true, nome: 'Primária');
        $this->usuario(primario: true, nome: 'Outro Primário');
        $ana = $this->usuario(primario: false, nome: 'Ana Colaboradora');
        $this->usuario(primario: false, nome: 'Sem WhatsApp', permissoes: ['modules.clientes.view']);

        $this->entrar($primario);
        $resposta = $this->json('GET', '/whatsapp/central/ver-como/colaboradores');

        self::assertResponseIsSuccessful();
        self::assertSame([['id' => $ana->getId(), 'nome' => 'Ana Colaboradora']], $resposta['colaboradores']);
    }

    #[TestDox('O colaborador não vê a lista nem entra na visão de outro: 403')]
    public function testSoOPrimario(): void
    {
        $ana = $this->usuario(primario: false);
        $beto = $this->usuario(primario: false);

        $this->entrar($ana);
        $this->json('GET', '/whatsapp/central/ver-como/colaboradores');
        self::assertResponseStatusCodeSame(403);
        $this->json('POST', '/whatsapp/central/ver-como', ['_token' => $this->token(), 'usuario' => $beto->getId()]);
        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('Na visão, a lista, a conversa e a tela são as do colaborador (B4): a conversa de outro some e dá 404')]
    public function testVeOQueOColaboradorVe(): void
    {
        $primario = $this->usuario(primario: true);
        $ana = $this->usuario(primario: false, nome: 'Ana Colaboradora');
        $beto = $this->usuario(primario: false);
        $livre = $this->conversa('5561911120001', 'Maria Souza');
        $daAna = $this->conversa('5561911120002', 'Ana Paula');
        $daAna->assumirSeLivre($ana, new \DateTimeImmutable());
        $doBeto = $this->conversa('5561911120003', 'João Lima');
        $doBeto->assumirSeLivre($beto, new \DateTimeImmutable());
        $this->em->flush();

        $this->entrar($primario);
        self::assertCount(3, $this->json('GET', '/whatsapp/central/conversas')['conversas']);
        $entrou = $this->json('POST', '/whatsapp/central/ver-como', ['_token' => $this->token(), 'usuario' => $ana->getId()]);
        self::assertResponseIsSuccessful();
        self::assertSame('Ana Colaboradora', $entrou['colaborador']['nome']);

        $lista = $this->json('GET', '/whatsapp/central/conversas');
        self::assertEqualsCanonicalizing([$livre->getId(), $daAna->getId()], array_column($lista['conversas'], 'id'));
        self::assertSame(1, $lista['kpis']['minhas'], '"minhas" são as da Ana');
        $this->json('GET', '/whatsapp/central/conversas/' . $doBeto->getId());
        self::assertResponseStatusCodeSame(404);

        $tela = $this->client->request('GET', '/whatsapp');
        $faixa = $tela->filter('[data-whatsapp-central] > form.waAviso[data-ver-como-faixa]');
        self::assertCount(1, $faixa);
        self::assertStringContainsString('Ana Colaboradora, só para leitura', $faixa->text());
        self::assertCount(0, $tela->filter('[data-aba="con"]'), 'a aba Conexão é do primário');
        $engrenagem = $tela->filter('[data-cfg-menu] > button.waMenuIt');
        self::assertCount(1, $engrenagem->filter('[data-cfg="vercolab"]'), 'vendo como, a engrenagem guarda o item para sair do modo');
        self::assertCount(0, $engrenagem->filter('[data-cfg="conexao"], [data-cfg="horario"]'), 'os outros itens do primário continuam fora');
        $raiz = $tela->filter('[data-whatsapp-central]');
        self::assertSame('1', $raiz->attr('data-ver-como'));
        self::assertSame(['id' => $ana->getId(), 'nome' => 'Ana Colaboradora', 'primario' => false], json_decode((string) $raiz->attr('data-eu'), true));
    }

    #[TestDox('Na visão nada se escreve no WhatsApp (403); "Voltar à minha visão" devolve a central do primário')]
    public function testSoLeituraESair(): void
    {
        $primario = $this->usuario(primario: true);
        $ana = $this->usuario(primario: false);
        $conversa = $this->conversa('5561911130001', 'Maria Souza');

        $this->entrar($primario);
        $token = $this->token();
        $this->json('POST', '/whatsapp/central/ver-como', ['_token' => $token, 'usuario' => $ana->getId()]);
        $recusa = $this->json('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/responder', ['_token' => $token, 'texto' => 'Olá']);
        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString('só para leitura', $recusa['erro']);
        $this->json('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/lida', ['_token' => $token]);
        self::assertResponseStatusCodeSame(403);
        $this->json('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/nota', ['_token' => $token, 'texto' => 'Nota']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->contarSaidas($conversa));

        $this->client->request('POST', '/whatsapp/central/ver-como/sair', ['_token' => $token]);
        self::assertResponseRedirects('/whatsapp');
        $tela = $this->client->request('GET', '/whatsapp');
        self::assertCount(0, $tela->filter('[data-ver-como-faixa]'));
        self::assertSame('', $tela->filter('[data-whatsapp-central]')->attr('data-ver-como'));
        $this->json('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/lida', ['_token' => $token]);
        self::assertResponseIsSuccessful();
    }

    #[TestDox('Não entra na visão de um primário, de alguém sem o WhatsApp, de si mesmo nem de outro escritório (422); sem token, 403')]
    public function testEscolhasRecusadas(): void
    {
        $primario = $this->usuario(primario: true);
        $outroPrimario = $this->usuario(primario: true);
        $semWhatsapp = $this->usuario(primario: false, permissoes: ['modules.clientes.view']);
        $ana = $this->usuario(primario: false);
        $deFora = UserFactory::createOne(['fullName' => 'De Fora'])->_real();

        $this->entrar($primario);
        $token = $this->token();
        foreach ([$outroPrimario->getId(), $semWhatsapp->getId(), $primario->getId(), $deFora->getId(), 'abc'] as $id) {
            $this->json('POST', '/whatsapp/central/ver-como', ['_token' => $token, 'usuario' => $id]);
            self::assertResponseStatusCodeSame(422, 'usuario ' . $id);
        }
        $this->json('POST', '/whatsapp/central/ver-como', ['_token' => 'errado', 'usuario' => $ana->getId()]);
        self::assertResponseStatusCodeSame(403);
        self::assertCount(0, $this->client->request('GET', '/whatsapp')->filter('[data-ver-como-faixa]'));
    }

    #[TestDox('A visão acaba sozinha quando o colaborador vira primário: a central volta a ser a de quem está logado')]
    public function testVisaoQueDeixouDeValer(): void
    {
        $primario = $this->usuario(primario: true);
        $ana = $this->usuario(primario: false);
        $this->conversa('5561911140001', 'Maria Souza');
        $doOutro = $this->conversa('5561911140002', 'João Lima');
        $doOutro->assumirSeLivre($this->usuario(primario: false), new \DateTimeImmutable());
        $this->em->flush();

        $this->entrar($primario);
        $this->json('POST', '/whatsapp/central/ver-como', ['_token' => $this->token(), 'usuario' => $ana->getId()]);
        self::assertCount(1, $this->json('GET', '/whatsapp/central/conversas')['conversas']);

        $vinculo = $this->em->getRepository(UserTenant::class)->findOneBy(['user' => $ana->getId(), 'tenant' => $this->escritorio->getId()]);
        self::assertNotNull($vinculo);
        $vinculo->getTenantRole()?->setIsSystem(true);
        $this->em->flush();

        self::assertCount(2, $this->json('GET', '/whatsapp/central/conversas')['conversas']);
        self::assertCount(0, $this->client->request('GET', '/whatsapp')->filter('[data-ver-como-faixa]'));
    }

    #[TestDox('A visão é do escritório em que começou: no outro escritório da mesma sessão nada fica travado')]
    public function testOutroEscritorioNaoTrava(): void
    {
        $primario = $this->usuario(primario: true);
        $ana = $this->usuario(primario: false);
        $escritorioA = $this->escritorio;
        [$escritorioB] = $this->escritorioConectado('PN-VERCOMO-B-' . uniqid(), 'WABA-VERCOMO-B-' . uniqid());
        $configuracaoB = new ConfiguracaoDoWhatsapp($escritorioB);
        $configuracaoB->liberarPeloMaster();
        $this->em->persist($configuracaoB);
        $this->em->flush();
        $this->escritorio = $escritorioB;
        $this->vincular($primario, primario: true);
        $conversaB = $this->conversa('5561911150001', 'Maria Souza');
        $this->escritorio = $escritorioA;

        $this->entrar($primario);
        $this->json('POST', '/whatsapp/central/ver-como', ['_token' => $this->token(), 'usuario' => $ana->getId()]);
        self::assertResponseIsSuccessful();

        $sessao = $this->client->getSession();
        $sessao->set('current_tenant_id', $escritorioB->getId());
        $sessao->save();
        $this->escritorio = $escritorioB;
        $tela = $this->client->request('GET', '/whatsapp');
        self::assertCount(0, $tela->filter('[data-ver-como-faixa]'), 'no escritório B a central é a do primário');
        $this->json('POST', '/whatsapp/central/conversas/' . $conversaB->getId() . '/lida', ['_token' => $this->token()]);
        self::assertResponseIsSuccessful();
    }

    #[TestDox('O número desconectou durante a visão: a tela volta a ser a do primário e as escritas destravam')]
    public function testSemConexaoAVisaoAcaba(): void
    {
        $primario = $this->usuario(primario: true);
        $ana = $this->usuario(primario: false);
        $conversa = $this->conversa('5561911160001', 'Maria Souza');

        $this->entrar($primario);
        $token = $this->token();
        $this->json('POST', '/whatsapp/central/ver-como', ['_token' => $token, 'usuario' => $ana->getId()]);
        $conexao = $this->em->getRepository(ConexaoWhatsapp::class)->findOneBy(['tenant' => $this->escritorio->getId()]);
        self::assertNotNull($conexao);
        $conexao->desconectar(null);
        $this->em->flush();

        $this->client->request('GET', '/whatsapp');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $this->client->getCrawler()->filter('[data-ver-como-faixa]'));
        $this->json('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/lida', ['_token' => $token]);
        self::assertNotSame(403, $this->client->getResponse()->getStatusCode(), 'a visão acabou: a recusa não é mais a do só leitura');
    }

    private function vincular(User $user, bool $primario): void
    {
        $papel = (new TenantRole())->setTenant($this->escritorio)->setName('Perfil ' . uniqid())->setIsSystem($primario);
        $this->em->persist($papel);
        $permissao = $this->em->getRepository(Permission::class)->findOneBy(['code' => 'modules.whatsapp.view']);
        self::assertNotNull($permissao);
        $concessao = (new TenantRolePermission())->setTenantRole($papel)->setPermission($permissao);
        $this->em->persist($concessao);
        $papel->getTenantRolePermissions()->add($concessao);
        $this->em->persist((new UserTenant($user, $this->escritorio))->setTenantRole($papel));
        $this->em->flush();
    }

    private function contarSaidas(ConversaDoWhatsapp $conversa): int
    {
        return \count($this->em->getRepository(MensagemDoWhatsapp::class)->findBy(['conversa' => $conversa->getId(), 'direcao' => DirecaoDaMensagem::Saida]));
    }

    private function conversa(string $telefone, string $nome): ConversaDoWhatsapp
    {
        $momento = new \DateTimeImmutable('-1 minute');
        $contato = new ContatoDoWhatsapp($this->escritorio, TelefoneE164::deDigitos($telefone), null, $momento);
        $contato->atualizarDoWhatsapp($nome, null, null);
        $conversa = new ConversaDoWhatsapp($this->escritorio, $contato);
        $atendimento = new AtendimentoDoWhatsapp($this->escritorio, $conversa, (int) $momento->format('Y'), random_int(1, 999999), $momento);
        $conversa->comecarAtendimento($atendimento);
        $conversa->receberDoCliente($momento, 'Bom dia');
        $mensagem = MensagemDoWhatsapp::recebida($conversa, $atendimento, 'wamid.' . uniqid(), TipoDeMensagem::Texto, 'Bom dia', $momento, $momento);
        foreach ([$contato, $conversa, $atendimento, $mensagem] as $entidade) {
            $this->em->persist($entidade);
        }
        $this->em->flush();

        return $conversa;
    }

    /** @param list<string> $permissoes */
    private function usuario(bool $primario, string $nome = '', array $permissoes = ['modules.whatsapp.view']): User
    {
        $this->escritorio = $this->em->getReference(Tenant::class, $this->escritorio->getId());
        $user = UserFactory::createOne(['fullName' => '' !== $nome ? $nome : 'Pessoa ' . uniqid(), 'roles' => ['ROLE_USER']])->_real();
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
