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
use App\Whatsapp\Controller\MensagensDaCentralController;
use App\Whatsapp\Entity\AtendimentoDoWhatsapp;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Service\AcessoACentral;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\Translation\TranslatorInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * As rotas das ações da mensagem na central (PR 2.4a): arquivos, contato, encaminhar, importante, destaque, apagar,
 * apagar o arquivo e apagar as mensagens de um contato (B6). As mesmas travas da central: token, módulo, liberação e a
 * guarda da B5.
 */
#[CoversClass(MensagensDaCentralController::class)]
#[CoversClass(AcessoACentral::class)]
final class MensagensDaCentralControllerTest extends JusPrimeWebTestCase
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
        [$this->escritorio] = $this->escritorioConectado('PN-CENTRAL-' . uniqid(), 'WABA-CENTRAL-' . uniqid());
        $configuracao = new ConfiguracaoDoWhatsapp($this->escritorio);
        $configuracao->liberarPeloMaster();
        $this->em->persist($configuracao);
        $estado = $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'whatsapp']);
        $estado?->reativar(null, new \DateTimeImmutable());
        $this->em->flush();
    }

    #[TestDox('Arquivos: dois arquivos num envio viram duas mensagens pendentes com o anexo guardado')]
    public function testEnviarArquivos(): void
    {
        $this->entrar($this->usuario(primario: true));
        $conversa = $this->conversa('5561911112222', 'Maria Souza');
        $token = $this->token();

        $this->client->request(
            'POST',
            '/whatsapp/central/conversas/' . $conversa->getId() . '/arquivos',
            ['_token' => $token, 'legenda' => 'Segue'],
            ['arquivos' => [$this->arquivo('peticao.pdf', "%PDF-1.4\n%%EOF\n"), $this->arquivo('nota.txt', "texto simples\n")]],
            ['HTTP_ACCEPT' => 'application/json'],
        );

        self::assertResponseIsSuccessful();
        $resposta = $this->resposta();
        self::assertTrue($resposta['ok']);
        self::assertCount(2, $resposta['mensagens']);
        self::assertSame('documento', $resposta['mensagens'][0]['tipo']);
        self::assertSame('Segue', $resposta['mensagens'][0]['texto']);
        self::assertSame('pendente', $resposta['mensagens'][0]['situacao']);
        self::assertSame('peticao.pdf', $resposta['mensagens'][0]['anexo']['nome']);
        self::assertSame('disponivel', $resposta['mensagens'][0]['anexo']['situacao']);
        self::assertFalse($resposta['mensagens'][0]['encaminhada']);

        $this->client->request('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/arquivos', ['_token' => $token], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(422, 'sem arquivo');
        $this->client->request('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/arquivos', ['_token' => 'errado'], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('Contato e encaminhar: o cartão de outra conversa e o texto com "Encaminhado:"')]
    public function testContatoEEncaminhar(): void
    {
        $this->entrar($this->usuario(primario: true));
        $conversa = $this->conversa('5561922223333', 'Maria Souza');
        $outra = $this->conversa('5561933334444', 'João Lima', 'Segue o RG');
        $token = $this->token();

        $contato = $this->json('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/contato', ['_token' => $token, 'conversaDoContato' => $outra->getId()]);
        self::assertResponseIsSuccessful();
        self::assertSame([['nome' => 'João Lima', 'telefones' => ['+5561933334444']]], $contato['mensagens'][0]['contato']);

        $original = $this->em->getRepository(MensagemDoWhatsapp::class)->findOneBy(['conversa' => $outra->getId()]);
        self::assertNotNull($original);
        $encaminhada = $this->json('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/encaminhar', ['_token' => $token, 'mensagens' => [$original->getId()]]);
        self::assertResponseIsSuccessful();
        self::assertSame('Encaminhado: Segue o RG', $encaminhada['mensagens'][0]['texto']);
        self::assertTrue($encaminhada['mensagens'][0]['encaminhada']);

        $this->json('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/encaminhar', ['_token' => $token, 'mensagens' => [999999999]]);
        self::assertResponseStatusCodeSame(404);
    }

    #[TestDox('Importante, destaque e "Apagar aqui": a mensagem volta como a central a mostra; apagar de novo é 422')]
    public function testMarcarEApagar(): void
    {
        $this->entrar($this->usuario(primario: true));
        $conversa = $this->conversa('5561944445555', 'Maria Souza', 'Prazo amanhã');
        $mensagem = $this->em->getRepository(MensagemDoWhatsapp::class)->findOneBy(['conversa' => $conversa->getId()]);
        self::assertNotNull($mensagem);
        $url = '/whatsapp/central/mensagens/' . $mensagem->getId();
        $token = $this->token();

        self::assertTrue($this->json('POST', $url . '/importante', ['_token' => $token, 'valor' => true])['mensagens'][0]['importante']);
        self::assertTrue($this->json('POST', $url . '/destaque', ['_token' => $token, 'valor' => true])['mensagens'][0]['destacada']);

        $apagada = $this->json('POST', $url . '/apagar', ['_token' => $token]);
        self::assertResponseIsSuccessful();
        self::assertNull($apagada['mensagens'][0]['texto']);
        self::assertNotNull($apagada['mensagens'][0]['apagada']);
        self::assertFalse($apagada['mensagens'][0]['importante']);
        self::assertFalse($apagada['mensagens'][0]['destacada']);

        $this->json('POST', $url . '/apagar', ['_token' => $token]);
        self::assertResponseStatusCodeSame(422);
        $this->json('POST', $url . '/apagar-arquivo', ['_token' => $token]);
        self::assertResponseStatusCodeSame(422, 'sem arquivo');
        $this->json('POST', '/whatsapp/central/mensagens/999999999/apagar', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);
    }

    #[TestDox('B6: o colaborador recebe 403; o primário apaga e recebe quantas mensagens saíram')]
    public function testApagarMensagensDoContato(): void
    {
        $conversa = $this->conversa('5561955556666', 'Maria Souza');
        $url = '/whatsapp/central/conversas/' . $conversa->getId() . '/apagar-mensagens-do-contato';

        $this->entrar($this->usuario(primario: false));
        $this->json('POST', $url, ['_token' => $this->token()]);
        self::assertResponseStatusCodeSame(403);

        $this->entrar($this->usuario(primario: true));
        $resposta = $this->json('POST', $url, ['_token' => $this->token()]);
        self::assertResponseIsSuccessful();
        self::assertSame(['ok' => true, 'mensagens' => 1, 'arquivos' => 0], $resposta);
    }

    #[TestDox('Salvar no sistema: o primário cria o cliente do cartão; sem a permissão de cliente é 403')]
    public function testSalvarContato(): void
    {
        $conversa = $this->conversa('5561912340000', 'Maria Souza');
        $momento = new \DateTimeImmutable('-1 minute');
        $cartao = MensagemDoWhatsapp::recebida($conversa, $conversa->getAtendimentoAtual(), 'wamid.' . uniqid(), TipoDeMensagem::Contato, null, $momento, $momento, null, [['nome' => 'Pedro Alves', 'telefones' => ['+5561977776666']]]);
        $this->em->persist($cartao);
        $this->em->flush();
        $url = '/whatsapp/central/mensagens/' . $cartao->getId() . '/salvar-contato';

        $this->entrar($this->usuario(primario: false));
        $this->json('POST', $url, ['_token' => $this->token()]);
        self::assertResponseStatusCodeSame(403);

        $this->entrar($this->usuario(primario: true));
        $resposta = $this->json('POST', $url, ['_token' => $this->token(), 'cartao' => 0]);
        self::assertResponseIsSuccessful();
        self::assertTrue($resposta['ok']);
        self::assertSame('PEDRO ALVES', $resposta['cliente']['nome']);
        self::assertSame('/clientes/' . $resposta['cliente']['id'] . '/cadastro', $resposta['cliente']['url']);
    }

    #[TestDox('Conversa e mensagem de outro escritório: 404 em todas as rotas, nada muda')]
    public function testOutroEscritorioNaoExiste(): void
    {
        $meu = $this->escritorio;
        [$this->escritorio] = $this->escritorioConectado('PN-OUTRO-' . uniqid(), 'WABA-OUTRO-' . uniqid());
        $alheia = $this->conversa('5561977778888', 'Pessoa de fora', 'Sigiloso');
        $mensagem = $this->em->getRepository(MensagemDoWhatsapp::class)->findOneBy(['conversa' => $alheia->getId()]);
        self::assertNotNull($mensagem);
        $this->escritorio = $meu;
        $minha = $this->conversa('5561988889999', 'Maria Souza');
        $this->entrar($this->usuario(primario: true));
        $token = $this->token();

        $c = '/whatsapp/central/conversas/';
        $m = '/whatsapp/central/mensagens/' . $mensagem->getId();
        $pedidos = [
            [$c . $alheia->getId() . '/contato', ['conversaDoContato' => $minha->getId()]],
            [$c . $minha->getId() . '/contato', ['conversaDoContato' => $alheia->getId()]],
            [$c . $minha->getId() . '/encaminhar', ['mensagens' => [$mensagem->getId()]]],
            [$c . $alheia->getId() . '/apagar-mensagens-do-contato', []],
            [$m . '/importante', ['valor' => true]],
            [$m . '/destaque', ['valor' => true]],
            [$m . '/apagar', []],
            [$m . '/apagar-arquivo', []],
            [$m . '/salvar-contato', []],
        ];
        foreach ($pedidos as [$url, $corpo]) {
            $this->json('POST', $url, ['_token' => $token] + $corpo);
            self::assertResponseStatusCodeSame(404, $url);
        }
        $this->client->request('POST', $c . $alheia->getId() . '/arquivos', ['_token' => $token], ['arquivos' => [$this->arquivo('a.pdf', "%PDF-1.4\n%%EOF\n")]]);
        self::assertResponseStatusCodeSame(404);

        $linha = $this->em->getConnection()->fetchAssociative('SELECT texto, importante, apagada_em FROM whatsapp_mensagem WHERE id = ?', [$mensagem->getId()]);
        self::assertSame(['texto' => 'Sigiloso', 'importante' => false, 'apagada_em' => null], $linha, 'lido sem o filtro do escritório');
    }

    #[TestDox('Pedido maior que o limite do servidor chega vazio: 413 com a frase dos 60 MB, não "sessão expirada"')]
    public function testArquivoMaiorQueOServidorAceita(): void
    {
        $conversa = $this->conversa('5561999990000', 'Maria Souza');
        $this->entrar($this->usuario(primario: true));

        $this->client->request('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/arquivos', [], [], ['CONTENT_LENGTH' => '70000000', 'HTTP_ACCEPT' => 'application/json']);

        self::assertResponseStatusCodeSame(413);
        self::assertSame('O arquivo passa do limite de 60 MB.', $this->resposta()['erro'] ?? null);
    }

    #[TestDox('B5: o Master que não é membro do escritório recebe 403 em todas as rotas novas')]
    public function testMasterDeFora(): void
    {
        $conversa = $this->conversa('5561966667777', 'Maria Souza');
        $masterDeFora = $this->usuario(primario: false, papeis: [RegraDosMasters::PAPEL_MASTER]);
        $vinculo = $this->em->getRepository(UserTenant::class)->findOneBy(['user' => $masterDeFora, 'tenant' => $this->escritorio]);
        self::assertNotNull($vinculo);
        $vinculo->alterarSituacao(SituacaoNaEquipe::Suspenso);
        $this->em->flush();
        $this->entrar($masterDeFora);

        $sessaoExpirada = static::getContainer()->get(TranslatorInterface::class)->trans('whatsapp.recusa.sessao_expirada');
        self::assertNotSame('whatsapp.recusa.sessao_expirada', $sessaoExpirada);
        $c = '/whatsapp/central/conversas/' . $conversa->getId();
        foreach ([$c . '/arquivos', $c . '/contato', $c . '/encaminhar', $c . '/apagar-mensagens-do-contato', '/whatsapp/central/mensagens/1/importante', '/whatsapp/central/mensagens/1/destaque', '/whatsapp/central/mensagens/1/apagar', '/whatsapp/central/mensagens/1/apagar-arquivo', '/whatsapp/central/mensagens/1/salvar-contato'] as $url) {
            $this->client->request('POST', $url, [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], '{}');
            self::assertResponseStatusCodeSame(403, $url);
            self::assertStringNotContainsString($sessaoExpirada, (string) $this->client->getResponse()->getContent(), 'barrado pela guarda da B5, antes do token: ' . $url);
        }
    }

    private function conversa(string $telefone, string $nome, string $texto = 'Bom dia', ?string $wamid = null, string $quando = '-1 minute'): ConversaDoWhatsapp
    {
        $momento = new \DateTimeImmutable($quando);
        $contato = new ContatoDoWhatsapp($this->escritorio, TelefoneE164::deDigitos($telefone), null, $momento);
        $contato->atualizarDoWhatsapp($nome, null, null);
        $conversa = new ConversaDoWhatsapp($this->escritorio, $contato);
        $atendimento = new AtendimentoDoWhatsapp($this->escritorio, $conversa, (int) $momento->format('Y'), random_int(1, 999999), $momento);
        $conversa->comecarAtendimento($atendimento);
        $conversa->receberDoCliente($momento, $texto);
        $mensagem = MensagemDoWhatsapp::recebida($conversa, $atendimento, $wamid ?? 'wamid.' . uniqid(), TipoDeMensagem::Texto, $texto, $momento, $momento);
        foreach ([$contato, $conversa, $atendimento, $mensagem] as $entidade) {
            $this->em->persist($entidade);
        }
        $this->em->flush();

        return $conversa;
    }

    /** @param list<string> $papeis */
    private function usuario(bool $primario, array $papeis = ['ROLE_USER']): User
    {
        $this->escritorio = $this->em->getReference(Tenant::class, $this->escritorio->getId());
        $user = UserFactory::createOne(['fullName' => 'Pessoa ' . uniqid(), 'roles' => $papeis])->_real();
        $papel = (new TenantRole())->setTenant($this->escritorio)->setName('Perfil ' . uniqid())->setIsSystem($primario);
        $this->em->persist($papel);
        $permissao = $this->em->getRepository(Permission::class)->findOneBy(['code' => 'modules.whatsapp.view']);
        if (null === $permissao) {
            $permissao = (new Permission())->setCode('modules.whatsapp.view')->setDescription('Acesso ao módulo WhatsApp')->setGroup('modules');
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

    /** @return array<string, mixed> */
    private function resposta(): array
    {
        $resposta = json_decode((string) $this->client->getResponse()->getContent(), true);

        return \is_array($resposta) ? $resposta : [];
    }

    private function arquivo(string $nome, string $conteudo): UploadedFile
    {
        $caminho = (string) tempnam(sys_get_temp_dir(), 'wa24-');
        file_put_contents($caminho, $conteudo);

        return new UploadedFile($caminho, $nome, null, null, true);
    }
}
