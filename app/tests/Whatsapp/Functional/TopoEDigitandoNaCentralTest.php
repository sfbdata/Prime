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
use App\Whatsapp\Controller\CentralDoWhatsappController;
use App\Whatsapp\DTO\TopoDoWhatsappOutput;
use App\Whatsapp\Entity\AtendimentoDoWhatsapp;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Service\DigitandoNaCentral;
use App\Whatsapp\UseCase\MarcarDigitandoUseCase;
use App\Whatsapp\UseCase\ObterTelaDoWhatsappUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Zenstruck\Foundry\Test\Factories;

/**
 * O topo da tela com o número conectado (selos "Conectado · número", conta verificada e expediente; desenho 22, linhas
 * 271 e 272) e o "{quem} digitando…" dos colegas na central (F18, F52, F74).
 */
#[CoversClass(ObterTelaDoWhatsappUseCase::class)]
#[CoversClass(TopoDoWhatsappOutput::class)]
#[CoversClass(MarcarDigitandoUseCase::class)]
#[CoversClass(CentralDoWhatsappController::class)]
final class TopoEDigitandoNaCentralTest extends JusPrimeWebTestCase
{
    use CenarioDoWhatsapp;
    use Factories;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $escritorio;
    private ConfiguracaoDoWhatsapp $configuracao;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        // A marca fica num cache só deste teste: o do disco é dividido entre processos, que repetem os ids.
        $container = static::getContainer();
        $container->set(DigitandoNaCentral::class, new DigitandoNaCentral(new ArrayAdapter(), $container->get(ClockInterface::class)));
        $this->em = $container->get(EntityManagerInterface::class);
        [$this->escritorio] = $this->escritorioConectado('PN-TOPO-' . uniqid(), 'WABA-TOPO-' . uniqid());
        $this->configuracao = new ConfiguracaoDoWhatsapp($this->escritorio);
        $this->configuracao->liberarPeloMaster();
        $this->em->persist($this->configuracao);
        $estado = $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'whatsapp']);
        $estado?->reativar(null, new \DateTimeImmutable());
        $this->em->flush();
    }

    #[TestDox('Primário e colaborador veem os três selos do topo, filhos diretos do topo, com os textos e as dicas do desenho')]
    public function testSelosDoTopo(): void
    {
        $aberto = $this->configuracao->estaNoHorario(new \DateTimeImmutable());
        foreach ([true, false] as $primario) {
            $this->entrar($this->usuario($primario));

            $tela = $this->client->request('GET', '/whatsapp');

            self::assertResponseIsSuccessful();
            $on = $tela->filter('.wa-tela > .waTopo > .waOn');
            self::assertCount(1, $on);
            self::assertSame('Conectado · +55 61 3000-0000', trim($on->text()));
            self::assertCount(1, $on->filter('i.bi.bi-circle-fill'));
            self::assertSame('Número conectado pela API oficial da Meta. Quem responde é identificado no sistema, sem compartilhar o aparelho.', $on->attr('data-tip'));
            $selo = $tela->filter('.wa-tela > .waTopo > .waSelo');
            self::assertSame('Verificação pendente', trim($selo->text()));
            self::assertCount(1, $selo->filter('i.bi.bi-patch-check-fill'));
            self::assertStringStartsWith('Pendente. A Conta Comercial Oficial', (string) $selo->attr('data-tip'));
            $exp = $tela->filter('.wa-tela > .waTopo > .waExp');
            self::assertCount(1, $exp->filter('i.bi.bi-clock'));
            if ($aberto) {
                self::assertSame('Atendimento aberto', trim($exp->text()));
                self::assertSame('Segunda a sexta, das 09:00 às 18:00. O expediente está aberto agora.', $exp->attr('data-tip'));
                self::assertStringContainsString('waExpAb', (string) $exp->attr('class'));
            } else {
                self::assertSame('Fora do horário', trim($exp->text()));
                self::assertSame('Segunda a sexta, das 09:00 às 18:00. Fora desse período, quem escrever recebe o aviso de ausência, se estiver ligado.', $exp->attr('data-tip'));
                self::assertStringContainsString('waExpFe', (string) $exp->attr('class'));
            }
        }
    }

    #[TestDox('Conta verificada pela Meta: o selo diz "Conta verificada" com o texto da A3 na dica')]
    public function testContaVerificada(): void
    {
        $conexao = $this->em->getRepository(ConexaoWhatsapp::class)->findOneBy(['tenant' => $this->escritorio]);
        self::assertNotNull($conexao);
        $conexao->atualizarDaMeta('Escritório', null, null, true);
        $this->em->flush();
        $this->entrar($this->usuario(true));

        $selo = $this->client->request('GET', '/whatsapp')->filter('.waTopo > .waSelo');

        self::assertSame('Conta verificada', trim($selo->text()));
        self::assertStringStartsWith('Sim. A Meta reconheceu o número', (string) $selo->attr('data-tip'));
    }

    #[TestDox('Digitando: o colega vê o nome na lista e na conversa aberta; quem digita não vê a si mesmo; resposta 204')]
    public function testDigitando(): void
    {
        $ana = $this->usuario(true, 'Ana Lima');
        $bruno = $this->usuario(true, 'Bruno Reis');
        $conversa = $this->conversa('5561911112222', 'Maria Souza');
        $id = (int) $conversa->getId();

        $this->entrar($ana);
        $this->json('POST', '/whatsapp/central/conversas/' . $id . '/digitando', ['_token' => $this->token()]);
        self::assertResponseStatusCodeSame(204);
        self::assertNull($this->json('GET', '/whatsapp/central/conversas')['conversas'][0]['digitando']);
        self::assertNull($this->json('GET', '/whatsapp/central/conversas/' . $id)['conversa']['digitando']);

        $this->entrar($bruno);
        self::assertSame('Ana Lima', $this->json('GET', '/whatsapp/central/conversas')['conversas'][0]['digitando']);
        self::assertSame('Ana Lima', $this->json('GET', '/whatsapp/central/conversas/' . $id)['conversa']['digitando']);
    }

    #[TestDox('Digitando recusa token ruim (403), conversa que a pessoa não vê e conversa de outro escritório (404)')]
    public function testDigitandoRecusas(): void
    {
        $outro = $this->usuario(false, 'Outro Colaborador');
        $colaborador = $this->usuario(false, 'Colaborador');
        $doOutro = $this->conversa('5561911113333', 'João Lima');
        $doOutro->assumirSeLivre($outro, new \DateTimeImmutable());
        $this->em->flush();

        $this->entrar($colaborador);
        $token = $this->token();
        $this->json('POST', '/whatsapp/central/conversas/' . $doOutro->getId() . '/digitando', ['_token' => 'ruim']);
        self::assertResponseStatusCodeSame(403);
        $this->json('POST', '/whatsapp/central/conversas/' . $doOutro->getId() . '/digitando', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);

        [$outroEscritorio] = $this->escritorioConectado('PN-TOPO-B-' . uniqid(), 'WABA-TOPO-B-' . uniqid());
        $daquela = $this->conversa('5561911114444', 'Pedro Alves', $outroEscritorio);
        $this->json('POST', '/whatsapp/central/conversas/' . $daquela->getId() . '/digitando', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);
    }

    private function conversa(string $telefone, string $nome, ?Tenant $escritorio = null): ConversaDoWhatsapp
    {
        $escritorio ??= $this->escritorio;
        $momento = new \DateTimeImmutable('-1 minute');
        $contato = new ContatoDoWhatsapp($escritorio, TelefoneE164::deDigitos($telefone), null, $momento);
        $contato->atualizarDoWhatsapp($nome, null, null);
        $conversa = new ConversaDoWhatsapp($escritorio, $contato);
        $atendimento = new AtendimentoDoWhatsapp($escritorio, $conversa, (int) $momento->format('Y'), random_int(1, 999999), $momento);
        $conversa->comecarAtendimento($atendimento);
        $conversa->receberDoCliente($momento, 'Bom dia');
        $mensagem = MensagemDoWhatsapp::recebida($conversa, $atendimento, 'wamid.' . uniqid(), TipoDeMensagem::Texto, 'Bom dia', $momento, $momento);
        foreach ([$contato, $conversa, $atendimento, $mensagem] as $entidade) {
            $this->em->persist($entidade);
        }
        $this->em->flush();

        return $conversa;
    }

    private function usuario(bool $primario, ?string $nome = null): User
    {
        $this->escritorio = $this->em->getReference(Tenant::class, $this->escritorio->getId());
        $user = UserFactory::createOne(['fullName' => $nome ?? 'Pessoa ' . uniqid(), 'roles' => ['ROLE_USER']])->_real();
        $papel = (new TenantRole())->setTenant($this->escritorio)->setName('Perfil ' . uniqid())->setIsSystem($primario);
        $this->em->persist($papel);
        $permissao = $this->em->getRepository(Permission::class)->findOneBy(['code' => 'modules.whatsapp.view']);
        if (null === $permissao) {
            $permissao = (new Permission())->setCode('modules.whatsapp.view')->setDescription('Acesso ao módulo')->setGroup('modules');
            $this->em->persist($permissao);
        }
        $concessao = (new TenantRolePermission())->setTenantRole($papel)->setPermission($permissao);
        $this->em->persist($concessao);
        $papel->getTenantRolePermissions()->add($concessao);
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
        return (string) $this->client->request('GET', '/whatsapp')->filter('[data-whatsapp-central]')->attr('data-csrf');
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
