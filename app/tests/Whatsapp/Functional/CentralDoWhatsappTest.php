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
use App\Tests\Auth\Doubles\RateLimiterFactoryEspiao;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Pasta\PastaFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Whatsapp\Controller\CentralDoWhatsappController;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\AtendimentoDoWhatsapp;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Message\EnviarMensagemDoWhatsapp;
use App\Whatsapp\Service\ApresentacaoDaCentral;
use App\Whatsapp\Service\BuscaDaCentral;
use App\Whatsapp\Service\DadosDaCentralParaATela;
use App\Whatsapp\Service\FiltrosDaCentral;
use App\Whatsapp\Service\MasterNaoLeConversas;
use App\Whatsapp\UseCase\AbrirConversaDaCentralUseCase;
use App\Whatsapp\UseCase\EnviarArquivosDaCentralUseCase;
use App\Whatsapp\UseCase\ListarConversasDaCentralUseCase;
use App\Whatsapp\UseCase\MarcarConversaLidaUseCase;
use App\Whatsapp\UseCase\ObterAnexoDaCentralUseCase;
use App\Whatsapp\UseCase\ResponderConversaUseCase;
use App\Whatsapp\Enum\TipoDeMensagem;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Zenstruck\Foundry\Test\Factories;

/**
 * A central de atendimento do WhatsApp (PR 2.2, spec whatsapp-api-oficial-1812 §5): a tela com o arranjo do desenho, a
 * lista em JSON com a visibilidade da B4 e os KPIs, a conversa aberta, responder, nota, marcar lida e a guarda da B5
 * (o Master que não é membro do escritório recebe 403 em toda rota de conversa).
 */
#[CoversClass(CentralDoWhatsappController::class)]
#[CoversClass(ListarConversasDaCentralUseCase::class)]
#[CoversClass(AbrirConversaDaCentralUseCase::class)]
#[CoversClass(MarcarConversaLidaUseCase::class)]
#[CoversClass(ApresentacaoDaCentral::class)]
#[CoversClass(BuscaDaCentral::class)]
#[CoversClass(DadosDaCentralParaATela::class)]
#[CoversClass(MasterNaoLeConversas::class)]
#[CoversClass(FiltrosDaCentral::class)]
#[CoversClass(ObterAnexoDaCentralUseCase::class)]
final class CentralDoWhatsappTest extends JusPrimeWebTestCase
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

    #[TestDox('Com o número conectado, a tela mostra a central do desenho: KPIs e, na moldura, lista, divisor e conversa como filhos diretos')]
    public function testArranjoDoDesenho(): void
    {
        $this->entrar($this->usuario(primario: true));

        $tela = $this->client->request('GET', '/whatsapp');

        self::assertResponseIsSuccessful();
        $raiz = $tela->filter('.wa-tela > [data-whatsapp-central]');
        self::assertCount(1, $raiz);
        self::assertSame('/whatsapp/central/conversas', $raiz->attr('data-url-conversas'));
        self::assertSame('/whatsapp/central/conversas/__ID__/responder', $raiz->attr('data-url-responder'));
        self::assertCount(1, $tela->filter('[data-aba-painel="at"] > .waC.waKpis + .waC.waCentral'));
        foreach (['.waLista', '.waDiv', '.waChat'] as $coluna) {
            self::assertCount(1, $tela->filter('.waCentral > ' . $coluna), $coluna . ' é filho direto da moldura');
        }
        self::assertCount(4, $tela->filter('.waKpis > .waKpi'));
        self::assertCount(7, $tela->filter('.waFil > .waF'));
        self::assertCount(0, $tela->filter('.wa-tela .card, .wa-tela .modal, .wa-tela .btn'), 'nada de componente do sistema');
        self::assertCount(0, $tela->filter('.wa-conectar'), 'conectado, a tela Conectar sai');
    }

    #[TestDox('2.4a: a raiz traz as URLs novas e o limite do arquivo, e o compositor tem emoji e "+" como filhos diretos')]
    public function testTelasDoPr24a(): void
    {
        $this->entrar($this->usuario(primario: true));

        $tela = $this->client->request('GET', '/whatsapp');

        self::assertResponseIsSuccessful();
        $raiz = $tela->filter('.wa-tela > [data-whatsapp-central]');
        self::assertSame('/whatsapp/central/conversas/__ID__/arquivos', $raiz->attr('data-url-arquivos'));
        self::assertSame('/whatsapp/central/conversas/__ID__/contato', $raiz->attr('data-url-contato'));
        self::assertSame('/whatsapp/central/conversas/__ID__/encaminhar', $raiz->attr('data-url-encaminhar'));
        self::assertSame('/whatsapp/central/mensagens/__ID__/importante', $raiz->attr('data-url-importante'));
        self::assertSame('/whatsapp/central/mensagens/__ID__/destaque', $raiz->attr('data-url-destaque'));
        self::assertSame('/whatsapp/central/mensagens/__ID__/apagar', $raiz->attr('data-url-apagar'));
        self::assertSame('/whatsapp/central/mensagens/__ID__/salvar-contato', $raiz->attr('data-url-salvar-contato'));
        self::assertSame('/whatsapp/central/mensagens/__ID__/apagar-arquivo', $raiz->attr('data-url-apagar-arquivo'));
        self::assertSame((string) EnviarArquivosDaCentralUseCase::LIMITE_DOCUMENTO, $raiz->attr('data-limite-arquivo'), 'o limite vem da constante do servidor');
        self::assertCount(1, $tela->filter('.waEnv > .waEnvB > .waMaisW > .waIc[data-emoji][aria-label="Emoji"]'));
        self::assertCount(1, $tela->filter('.waEnv > .waEnvB > .waMaisW > .waIc[data-mais][aria-label="Mais ações"]'));
        self::assertCount(1, $tela->filter('.waEnv > [data-barra-sel]'));
        self::assertStringNotContainsString('Apagar no celular do contato', (string) $this->client->getResponse()->getContent());
    }

    #[TestDox('2.4a: o JS da central não tem "Apagar no celular do contato" nem usa a rota de apagar do contato, e não fixa o limite em MB')]
    public function testJsSemApagarNoCelular(): void
    {
        $js = (string) file_get_contents(\dirname(__DIR__, 3) . '/public/js/whatsapp/central.js');

        self::assertNotSame('', $js);
        self::assertStringNotContainsString('Apagar no celular do contato', $js);
        self::assertStringNotContainsString('apagar-mensagens-do-contato', $js);
        self::assertStringNotContainsString('apagar_do_contato', $js);
        self::assertStringNotContainsString('60 MB', $js, 'o limite vem do data-limite-arquivo');
        self::assertSame(1, preg_match('/dataset\.limiteArquivo/', $js));
        self::assertSame(0, preg_match('/[—–]/u', $js), 'sem travessão no texto da tela');
        self::assertSame(96, preg_match_all("/\['[^'\[\]]+','[^']+'\]/u", (string) preg_replace('/^.*const EMO = \[(.*?)\n  \];.*$/su', '$1', $js)), 'os 96 emojis do desenho');
    }

    #[TestDox('Lista: o colaborador vê as livres e as dele; o primário vê todas; KPIs e contadores contam o que cada um vê')]
    public function testListaPelaVisibilidade(): void
    {
        $primario = $this->usuario(primario: true);
        $colaborador = $this->usuario(primario: false);
        $outro = $this->usuario(primario: false);
        $livre = $this->conversa('5561911110001', 'Maria Souza');
        $doOutro = $this->conversa('5561911110002', 'João Lima');
        $doOutro->assumirSeLivre($outro, new \DateTimeImmutable());
        $minha = $this->conversa('5561911110003', 'Ana Paula');
        $minha->assumirSeLivre($colaborador, new \DateTimeImmutable());
        $this->em->flush();

        $this->entrar($colaborador);
        $lista = $this->json('GET', '/whatsapp/central/conversas');
        self::assertResponseIsSuccessful();
        self::assertEqualsCanonicalizing([$livre->getId(), $minha->getId()], array_column($lista['conversas'], 'id'));
        self::assertSame(['abertas' => 2, 'naoresp' => 2, 'sem' => 1, 'minhas' => 1], $lista['kpis']);
        self::assertSame(2, $lista['contadores']['nlidas']);
        self::assertSame(1, $lista['contadores']['atend'], 'só a minha tem responsável');
        self::assertSame(0, $lista['contadores']['aguard'], 'a última da minha é do cliente');
        $item = $this->itemDe($lista, (int) $livre->getId());
        self::assertSame('Maria Souza', $item['nome']);
        self::assertSame('MS', $item['iniciais']);
        self::assertSame('cli', $item['ultimaDe']);
        self::assertSame(1, $item['naoLidas']);
        self::assertSame(['texto' => 'Sem responsável', 'fundo' => '#fff3cd', 'cor' => '#7a5200'], $item['situacao']);
        self::assertNull($lista['busca']);

        $this->entrar($primario);
        $todas = $this->json('GET', '/whatsapp/central/conversas');
        self::assertCount(3, $todas['conversas']);
    }

    #[TestDox('Busca: conversas pelo nome e pelos dígitos do telefone, mensagens pelo texto, só no que a pessoa vê')]
    public function testBusca(): void
    {
        $this->entrar($this->usuario(primario: true));
        $this->conversa('5561922223333', 'Maria Souza', 'Preciso da certidão de casamento');

        $porNome = $this->json('GET', '/whatsapp/central/conversas?busca=maria');
        self::assertSame(1, $porNome['busca']['conversas']['total']);
        $porTelefone = $this->json('GET', '/whatsapp/central/conversas?busca=' . rawurlencode('2222-3333'));
        self::assertSame(1, $porTelefone['busca']['conversas']['total']);
        $porTexto = $this->json('GET', '/whatsapp/central/conversas?busca=certid');
        self::assertSame(1, $porTexto['busca']['mensagens']['total']);
        self::assertSame('Maria Souza', $porTexto['busca']['mensagens']['itens'][0]['titulo']);
        self::assertStringContainsString('certidão', $porTexto['busca']['mensagens']['itens'][0]['sub']);
    }

    #[TestDox('Abrir a conversa: mensagens com a reação no balão, compositor liberado na janela; marcar lida zera o contador')]
    public function testAbrirEMarcarLida(): void
    {
        $this->entrar($this->usuario(primario: true));
        $conversa = $this->conversa('5561933334444', 'Maria Souza', 'Bom dia', 'wamid.CLI1');
        $reacao = MensagemDoWhatsapp::recebida($conversa, $conversa->getAtendimentoAtual(), 'wamid.REA1', TipoDeMensagem::Reacao, '👍', new \DateTimeImmutable(), new \DateTimeImmutable(), reageAWamid: 'wamid.CLI1');
        $this->em->persist($reacao);
        $this->em->flush();

        $aberta = $this->json('GET', '/whatsapp/central/conversas/' . $conversa->getId());
        self::assertResponseIsSuccessful();
        self::assertCount(1, $aberta['mensagens'], 'a reação não vira linha');
        self::assertSame([['emoji' => '👍', 'n' => 1]], $aberta['mensagens'][0]['reacoes']);
        self::assertNull($aberta['conversa']['bloqueio']);
        self::assertTrue($aberta['conversa']['podeEnviar']);
        self::assertSame(0, $aberta['conversa']['horasDesdeCliente']);
        self::assertIsBool($aberta['conversa']['foraDoHorario'], 'o aviso V5 depende do relógio; aqui só o contrato');

        $this->json('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/lida', ['_token' => $this->token()]);
        self::assertResponseIsSuccessful();
        $lista = $this->json('GET', '/whatsapp/central/conversas');
        self::assertSame(0, $this->itemDe($lista, (int) $conversa->getId())['naoLidas']);
    }

    #[TestDox('Responder: 200 com a mensagem pendente e o envio na fila; fora da janela 422; token inválido 403')]
    public function testResponder(): void
    {
        $this->entrar($this->usuario(primario: true));
        $conversa = $this->conversa('5561944445555', 'Maria Souza');
        $antiga = $this->conversa('5561944446666', 'José Antigo', 'Oi', null, '-2 days');

        $resposta = $this->json('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/responder', ['_token' => $this->token(), 'texto' => 'Bom dia, Maria']);
        self::assertResponseIsSuccessful();
        self::assertTrue($resposta['ok']);
        self::assertSame('pendente', $resposta['mensagem']['situacao']);
        self::assertSame('saida', $resposta['mensagem']['direcao']);
        $fila = static::getContainer()->get('messenger.transport.whatsapp');
        self::assertInstanceOf(InMemoryTransport::class, $fila);
        self::assertInstanceOf(EnviarMensagemDoWhatsapp::class, $fila->getSent()[0]->getMessage());

        $fora = $this->json('POST', '/whatsapp/central/conversas/' . $antiga->getId() . '/responder', ['_token' => $this->token(), 'texto' => 'Oi']);
        self::assertResponseStatusCodeSame(422);
        self::assertFalse($fora['ok']);

        $nota = $this->json('POST', '/whatsapp/central/conversas/' . $antiga->getId() . '/nota', ['_token' => $this->token(), 'texto' => 'Ligar amanhã']);
        self::assertResponseIsSuccessful();
        self::assertSame('nota', $nota['mensagem']['direcao']);

        $this->json('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/responder', ['_token' => 'errado', 'texto' => 'Oi']);
        self::assertResponseStatusCodeSame(403);
    }

    #[TestDox('Conversa de outro responsável: o colaborador que a vê pela pasta tem o compositor travado e recebe 403; o primário responde e a nota do desenho entra')]
    public function testConversaDeOutroResponsavel(): void
    {
        $primario = $this->usuario(primario: true);
        $outro = $this->usuario(primario: false);
        $conversa = $this->conversa('5561955556666', 'Maria Souza');
        $conversa->assumirSeLivre($outro, new \DateTimeImmutable());
        $this->em->flush();

        $this->entrar($primario);
        $aberta = $this->json('GET', '/whatsapp/central/conversas/' . $conversa->getId());
        self::assertNull($aberta['conversa']['bloqueio']);
        self::assertSame(['responsavel' => (string) $outro->getFullName()], $aberta['conversa']['trava']);
        $this->json('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/responder', ['_token' => $this->token(), 'texto' => 'Oi']);
        self::assertResponseIsSuccessful();
        $depois = $this->json('GET', '/whatsapp/central/conversas/' . $conversa->getId());
        $ultima = end($depois['mensagens']);
        self::assertSame('nota', $ultima['direcao']);
        self::assertSame(\sprintf(ResponderConversaUseCase::NOTA_DO_PRIMARIO, $outro->getFullName()), $ultima['texto']);

        $colaborador = $this->usuario(primario: false);
        $this->entrar($colaborador);
        $this->json('GET', '/whatsapp/central/conversas/' . $conversa->getId());
        self::assertResponseStatusCodeSame(404, 'sem pasta, o colaborador nem vê a conversa de outro (B4)');
    }

    #[TestDox('O colaborador que vê a conversa de outro responsável pela pasta tem o compositor travado e recebe 403 ao responder e ao anotar')]
    public function testColaboradorQueVePelaPastaNaoEscreve(): void
    {
        $outro = $this->usuario(primario: false);
        $colaborador = $this->usuario(primario: false, permissoes: ['modules.whatsapp.view', 'modules.pastas.view', 'resources.pasta.view']);
        $conversa = $this->conversa('5561955557777', 'Maria Souza');
        $conversa->assumirSeLivre($outro, new \DateTimeImmutable());
        $this->em->flush();
        $pasta = PastaFactory::createOne(['tenant' => $this->escritorio])->_real();
        $this->em->getConnection()->executeStatement('UPDATE whatsapp_conversa SET pasta_id = ? WHERE id = ?', [$pasta->getId(), $conversa->getId()]);
        $this->em->refresh($conversa);

        $this->entrar($colaborador);
        $aberta = $this->json('GET', '/whatsapp/central/conversas/' . $conversa->getId());
        self::assertResponseIsSuccessful();
        self::assertSame(['responsavel' => (string) $outro->getFullName()], $aberta['conversa']['trava']);
        foreach (['responder', 'nota'] as $acao) {
            $this->json('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/' . $acao, ['_token' => $this->token(), 'texto' => 'Oi']);
            self::assertResponseStatusCodeSame(403, $acao);
        }
    }

    #[TestDox('Entradas ruins: token inválido em lida e nota dá 403, texto que não é string dá 422, anexo pendente ou de mensagem apagada dá 404')]
    public function testEntradasRuins(): void
    {
        $this->entrar($this->usuario(primario: true));
        $conversa = $this->conversa('5561955558888', 'Maria Souza');
        foreach (['lida', 'nota'] as $acao) {
            $this->json('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/' . $acao, ['_token' => 'errado', 'texto' => 'Oi']);
            self::assertResponseStatusCodeSame(403, $acao);
        }
        $this->json('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/responder', ['_token' => $this->token(), 'texto' => ['Oi']]);
        self::assertResponseStatusCodeSame(422);

        $mensagem = $this->em->getRepository(MensagemDoWhatsapp::class)->findOneBy(['conversa' => $conversa]);
        self::assertNotNull($mensagem);
        $pendente = new AnexoDoWhatsapp($mensagem->getTenant(), $mensagem, 'MID-' . uniqid(), 'application/pdf', 'peticao.pdf');
        $apagado = new AnexoDoWhatsapp($mensagem->getTenant(), $mensagem, 'MID-' . uniqid(), 'application/pdf', 'contrato.pdf');
        $apagado->disponibilizar('chave-que-nao-existe.pdf', 10, 'application/pdf', str_repeat('a', 64));
        $this->em->persist($pendente);
        $this->em->persist($apagado);
        $this->em->flush();
        $this->client->request('GET', '/whatsapp/central/anexos/' . $pendente->getId());
        self::assertResponseStatusCodeSame(404, 'anexo ainda não baixado');
        $this->em->getConnection()->executeStatement('UPDATE whatsapp_anexo SET apagado_em = NOW() WHERE id = ?', [$apagado->getId()]);
        $this->client->request('GET', '/whatsapp/central/anexos/' . $apagado->getId());
        self::assertResponseStatusCodeSame(404, 'anexo apagado não é entregue');
        $this->em->getConnection()->executeStatement('UPDATE whatsapp_anexo SET apagado_em = NULL WHERE id = ?', [$apagado->getId()]);
        $this->em->getConnection()->executeStatement('UPDATE whatsapp_mensagem SET apagada_em = NOW() WHERE id = ?', [$mensagem->getId()]);
        $this->client->request('GET', '/whatsapp/central/anexos/' . $apagado->getId());
        self::assertResponseStatusCodeSame(404, 'mensagem apagada não entrega o anexo');
    }

    #[TestDox('Limite de respostas: a chave é a pessoa e a conversa')]
    public function testLimiteDeRespostasUsaPessoaEConversa(): void
    {
        $espiao = new RateLimiterFactoryEspiao(aceita: true);
        static::getContainer()->set('limiter.whatsapp_responder', $espiao);
        $eu = $this->usuario(primario: true);
        $this->entrar($eu);
        $conversa = $this->conversa('5561955559999', 'Maria Souza');
        $this->json('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/responder', ['_token' => $this->token(), 'texto' => 'Oi']);
        self::assertResponseIsSuccessful();
        self::assertSame([$eu->getId() . '-' . $conversa->getId()], $espiao->chavesConsumidas);
    }

    #[TestDox('Limite de respostas: acima do limite, 429 e nada vai para a fila')]
    public function testLimiteDeRespostasRecusa(): void
    {
        static::getContainer()->set('limiter.whatsapp_responder', new RateLimiterFactoryEspiao(aceita: false));
        $eu = $this->usuario(primario: true);
        $this->entrar($eu);
        $conversa = $this->conversa('5561955559999', 'Maria Souza');
        $recusa = $this->json('POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/responder', ['_token' => $this->token(), 'texto' => 'Oi']);
        self::assertResponseStatusCodeSame(429);
        self::assertSame('Muitas respostas seguidas nesta conversa. Aguarde um instante e tente de novo.', $recusa['erro']);
        $fila = static::getContainer()->get('messenger.transport.whatsapp');
        self::assertInstanceOf(InMemoryTransport::class, $fila);
        self::assertCount(0, $fila->getSent(), 'a resposta recusada não vai para a fila');
    }

    #[TestDox('B5: o Master membro do escritório usa a central; o Master que não é membro recebe 403 em toda rota de conversa')]
    public function testMasterSoComVinculo(): void
    {
        $conversa = $this->conversa('5561966667777', 'Maria Souza');
        $masterMembro = $this->usuario(primario: true, papeis: [RegraDosMasters::PAPEL_MASTER]);
        $this->entrar($masterMembro);
        $this->json('GET', '/whatsapp/central/conversas');
        self::assertResponseIsSuccessful();

        // Sem vínculo nenhum, a barreira do escritório já devolve o Master à seleção. O caminho real até a central sem
        // ser membro é o vínculo suspenso, que o passe do Master atravessa no navegador: é aí que a B5 recusa.
        $masterDeFora = $this->usuario(primario: false, papeis: [RegraDosMasters::PAPEL_MASTER]);
        $vinculo = $this->em->getRepository(UserTenant::class)->findOneBy(['user' => $masterDeFora, 'tenant' => $this->escritorio]);
        self::assertNotNull($vinculo);
        $vinculo->alterarSituacao(SituacaoNaEquipe::Suspenso);
        $this->em->flush();
        $this->entrar($masterDeFora);
        $rotas = [
            ['GET', '/whatsapp/central/conversas'],
            ['GET', '/whatsapp/central/conversas/' . $conversa->getId()],
            ['POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/lida'],
            ['POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/responder'],
            ['POST', '/whatsapp/central/conversas/' . $conversa->getId() . '/nota'],
            ['GET', '/whatsapp/central/anexos/1'],
        ];
        foreach ($rotas as [$metodo, $url]) {
            $this->client->request($metodo, $url, [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], '{"texto":"Oi"}');
            self::assertResponseStatusCodeSame(403, $metodo . ' ' . $url);
        }
        $this->client->request('GET', '/whatsapp');
        self::assertResponseStatusCodeSame(403, 'a área inteira, com a aba Conexão: o Master de fora usa o painel do Master');
        $this->client->request('POST', '/whatsapp/aceite');
        self::assertResponseStatusCodeSame(403, 'nem o aceite dos termos');
    }

    #[TestDox('Outro escritório: a conversa não existe (404), nem para o primário de lá')]
    public function testOutroEscritorio(): void
    {
        $conversa = $this->conversa('5561977778888', 'Maria Souza');
        [$outro] = $this->escritorioConectado('PN-OUTRO-' . uniqid(), 'WABA-OUTRO-' . uniqid());
        $configuracao = new ConfiguracaoDoWhatsapp($outro);
        $configuracao->liberarPeloMaster();
        $this->em->persist($configuracao);
        $this->em->flush();
        $this->escritorio = $outro;
        $this->entrar($this->usuario(primario: true));

        $this->json('GET', '/whatsapp/central/conversas/' . $conversa->getId());
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->json('GET', '/whatsapp/central/conversas')['conversas']);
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

    /**
     * @param array<string, mixed> $lista
     *
     * @return array<string, mixed>
     */
    private function itemDe(array $lista, int $id): array
    {
        foreach ($lista['conversas'] as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }
        self::fail('Conversa ' . $id . ' fora da lista.');
    }
}
