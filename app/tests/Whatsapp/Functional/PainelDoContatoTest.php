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
use App\Pasta\Armazenamento\ChavesDePasta;
use App\Pasta\Entity\CadeadoDaPasta;
use App\Pasta\Entity\ModoDoCadeado;
use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\PastaDocumento;
use App\Pasta\Entity\PastaMensagem;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Shared\Armazenamento\FonteDeConteudo;
use App\Shared\Telefone\NormalizadorDeTelefone;
use App\Shared\Telefone\TelefoneE164;
use App\Tenant\Enum\SituacaoNaEquipe;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Pasta\PastaFactory;
use App\Tests\Functional\JusPrimeWebTestCase;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\Controller\ContatoDoWhatsappController;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\AtendimentoDoWhatsapp;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\EventoDaTrilhaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\DirecaoDaMensagem;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Repository\ContatoDoWhatsappRepository;
use App\Whatsapp\Service\ApresentacaoDaCentral;
use App\Whatsapp\Service\ConversaDoPainelDoContato;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\PastaDaConversa;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\UseCase\BuscarPastasParaAConversaUseCase;
use App\Whatsapp\UseCase\EditarContatoDoWhatsappUseCase;
use App\Whatsapp\UseCase\GuardarArquivoNaPastaUseCase;
use App\Whatsapp\UseCase\ObterFotoDoContatoUseCase;
use App\Whatsapp\UseCase\ObterPainelDoContatoUseCase;
use App\Whatsapp\UseCase\RegistrarMensagemNaPastaUseCase;
use App\Whatsapp\UseCase\SalvarObservacoesDoContatoUseCase;
use App\Whatsapp\UseCase\TrocarFotoDoContatoUseCase;
use App\Whatsapp\UseCase\VincularConversaAPastaUseCase;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Zenstruck\Foundry\Test\Factories;

/**
 * O painel "Dados do contato" da central (PR 2.4b, desenho 22 L432-485): a tela com o arranjo do desenho, os dados, a
 * edição de nome e telefone, a foto, as observações e a pasta (vincular, registrar mensagem e guardar arquivo), com as
 * travas de toda rota da central: 404 de outro escritório e de conversa que a pessoa não vê (B4), 403 do Master de fora
 * (B5), 403 sem o token, 403 do colaborador na conversa de outra pessoa (V4) e a pasta com cadeado recusada.
 */
#[CoversClass(ContatoDoWhatsappController::class)]
#[CoversClass(ObterPainelDoContatoUseCase::class)]
#[CoversClass(EditarContatoDoWhatsappUseCase::class)]
#[CoversClass(SalvarObservacoesDoContatoUseCase::class)]
#[CoversClass(TrocarFotoDoContatoUseCase::class)]
#[CoversClass(ObterFotoDoContatoUseCase::class)]
#[CoversClass(BuscarPastasParaAConversaUseCase::class)]
#[CoversClass(VincularConversaAPastaUseCase::class)]
#[CoversClass(RegistrarMensagemNaPastaUseCase::class)]
#[CoversClass(GuardarArquivoNaPastaUseCase::class)]
#[CoversClass(ConversaDoPainelDoContato::class)]
#[CoversClass(PastaDaConversa::class)]
final class PainelDoContatoTest extends JusPrimeWebTestCase
{
    use CenarioDoWhatsapp;
    use Factories;

    private const JPEG_1X1 = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';
    private const COLABORADOR_DE_PASTAS = ['modules.whatsapp.view', 'modules.pastas.view', 'resources.pasta.view', 'resources.pasta.edit'];

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $escritorio;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        [$this->escritorio] = $this->escritorioConectado('PN-PAINEL-' . uniqid(), 'WABA-PAINEL-' . uniqid());
        $configuracao = new ConfiguracaoDoWhatsapp($this->escritorio);
        $configuracao->liberarPeloMaster();
        $this->em->persist($configuracao);
        $estado = $this->em->getRepository(RecursoEstado::class)->findOneBy(['chave' => 'whatsapp']);
        $estado?->reativar(null, new \DateTimeImmutable());
        $this->em->flush();
    }

    #[TestDox('Tela: o painel fechado é filho direto da moldura, com os textos do desenho; o cabeçalho ganha Nomear contato, pasta e três pontinhos')]
    public function testArranjoDoDesenho(): void
    {
        $this->entrar($this->usuario(primario: true));

        $tela = $this->client->request('GET', '/whatsapp');

        self::assertResponseIsSuccessful();
        $painel = $tela->filter('.waCentral > aside.waInfo[data-painel-contato]');
        self::assertCount(1, $painel);
        self::assertNotNull($painel->attr('hidden'), 'fechado no começo, como no desenho');
        self::assertSame('/whatsapp/central/conversas/__ID__/painel', $painel->attr('data-url-painel'));
        self::assertSame('Dados do contato', trim($tela->filter('.waInfo > .waInfoX > span')->text()));
        self::assertSame('Corrigir nome ou telefone', $tela->filter('.waInfoX > [data-painel-editar]')->attr('data-tip'));
        self::assertSame('Fechar painel', $tela->filter('.waInfoX > [data-painel-fechar]')->attr('aria-label'));
        $titulos = $tela->filter('.waInfo > .waSec > .waSecT')->each(static fn ($n): string => trim($n->text()));
        self::assertSame(['Pasta do BlueJus', 'Observações internas', 'Mídia, links e docs0', 'Ações'], $titulos);
        self::assertSame('Visível apenas para a equipe', $tela->filter('.waInfo > .waSec > textarea.waTa')->attr('placeholder'));
        self::assertSame('Nenhum arquivo nesta conversa.', trim($tela->filter('[data-painel-arq-vazio]')->text()));
        self::assertSame('A correção fica registrada na conversa, com autor e horário, para constar na auditoria.', trim($tela->filter('[data-painel-edicao] > .waNota')->first()->text()));
        self::assertSame('Nome do contato', $tela->filter('[data-painel-nome]')->attr('placeholder'));
        self::assertSame('+55 61 90000-0000', $tela->filter('[data-painel-tel]')->attr('placeholder'));
        self::assertSame('Usar uma foto do computador para este contato', $tela->filter('.waInfoH > label.waB2')->attr('data-tip'));
        self::assertStringContainsString('Vincular a uma pasta', $tela->filter('.waInfo > .waSec > .waAcBt')->text());
        self::assertSame('Nomear contato', trim($tela->filter('.waChatH > button.waB2[data-painel-nomear]')->text()));
        self::assertSame('Vincular a uma pasta', $tela->filter('.waChatH > .waIc[data-painel-pasta-abrir]')->attr('aria-label'));
        self::assertSame(
            ['data-painel-nomear', 'data-wa-seg-abrir', 'data-topo-transferir', 'data-painel-pasta-abrir', 'data-topo-finalizar', 'data-keb-abrir'],
            $tela->filter('.waChatH > button:not(.waChatBtn)')->each(static function ($n): string {
                foreach (['data-painel-nomear', 'data-wa-seg-abrir', 'data-topo-transferir', 'data-painel-pasta-abrir', 'data-topo-finalizar', 'data-keb-abrir'] as $atributo) {
                    if (null !== $n->attr($atributo)) {
                        return $atributo;
                    }
                }

                return '?';
            }),
            'a ordem do cabeçalho do desenho (L357-364): Nomear, escudo, Transferir, pasta, Finalizar, três pontinhos',
        );
        self::assertSame('Dados do contato', trim($tela->filter('.waChat > .waMenu[data-keb-menu] > .waMenuIt')->first()->text()));
        self::assertCount(1, $tela->filter('.waChat > .waMenu[data-keb-menu] > .waMenuIt[data-keb="dados"] > i.bi-person-vcard'));
        self::assertCount(0, $tela->filter('[data-painel-kebab]'), 'um só menu dos três pontinhos');
        self::assertCount(0, $tela->filter('.wa-tela .card, .wa-tela .modal, .wa-tela .btn'), 'nada de componente do sistema');
    }

    #[TestDox('GET do painel: nome, telefone, primeiro contato, protocolo, observações, pasta e arquivos; sem nome, a lista marca semNome')]
    public function testPainel(): void
    {
        $this->entrar($this->usuario(primario: true));
        $conversa = $this->conversa('5561988880001', 'Maria Souza');

        $painel = $this->json('GET', $this->url($conversa));

        self::assertResponseIsSuccessful();
        self::assertSame('Maria Souza', $painel['contato']['nome']);
        self::assertSame('', $painel['contato']['nomeDado'], 'o nome veio do WhatsApp, não da equipe');
        self::assertSame('(61) 98888-0001', $painel['contato']['telefone']);
        self::assertSame($conversa->getContato()->getCriadoEm()->format('d/m/Y'), $painel['contato']['desde']);
        self::assertSame($conversa->getAtendimentoAtual()?->getProtocolo(), $painel['contato']['protocolo']);
        self::assertNull($painel['contato']['foto']);
        self::assertNull($painel['pasta']);
        self::assertTrue($painel['podeMudar']);
        self::assertTrue($painel['podePasta']);
        self::assertSame(['total' => 0, 'itens' => []], $painel['arquivos']);
    }

    #[TestDox('Guardar na pasta com o arquivo sumido do armazenamento: 422 com a frase da tela, sem documento novo na pasta')]
    public function testGuardarArquivoQueSumiu(): void
    {
        $this->entrar($this->usuario(primario: true));
        $conversa = $this->conversa('5561988880019', 'Maria Souza');
        $anexo = $this->anexo($conversa, 'sumiu.pdf');
        $pasta = $this->pasta('1364', 'Execução');
        $this->json('POST', $this->url($conversa, '/pasta'), ['_token' => $this->token(), 'pastaId' => $pasta->getId()]);
        static::getContainer()->get(ArmazenamentoDeArquivos::class)->excluir(ChavesDeWhatsapp::anexo($anexo));

        $erro = $this->json('POST', $this->url($conversa, '/guardar'), ['_token' => $this->token(), 'anexoId' => $anexo->getId()]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Este arquivo não está mais disponível para guardar na pasta.', $erro['erro']);
        self::assertNull($this->em->getRepository(PastaDocumento::class)->findOneBy(['pasta' => $pasta, 'nomeOriginal' => 'sumiu.pdf']));
    }

    #[TestDox('Telefone dado a dois contatos ao mesmo tempo: quem perde no índice único recebe a frase de telefone de outro contato, não erro 500')]
    public function testTelefoneAoMesmoTempo(): void
    {
        $primario = $this->usuario(primario: true);
        $conversa = $this->conversa('5561988880021', 'Maria Souza');
        $this->conversa('5561977770021', 'Outra pessoa');
        // A outra tela gravou o telefone depois que esta consultou: a consulta não vê e o índice recusa a gravação.
        $consultaAtrasada = new class (static::getContainer()->get(ManagerRegistry::class)) extends ContatoDoWhatsappRepository {
            public function doEscritorio(Tenant $tenant, ?string $telefoneE164, ?string $bsuid): ?ContatoDoWhatsapp
            {
                return null;
            }
        };
        $c = static::getContainer();
        $editar = new EditarContatoDoWhatsappUseCase($this->em, $c->get(ConversaDoPainelDoContato::class), $consultaAtrasada, $c->get(NormalizadorDeTelefone::class), $c->get(ApresentacaoDaCentral::class), $c->get(TrilhaDoWhatsapp::class), $c->get(PapelNaTrilha::class), $c->get(ClockInterface::class));

        try {
            $editar->executar($primario, $this->escritorio, (int) $conversa->getId(), 'Maria Souza', '+55 61 97777-0021');
            self::fail('O telefone de outro contato é recusado.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Este telefone já é de outro contato do escritório.', $e->getMessage());
            self::assertInstanceOf(UniqueConstraintViolationException::class, $e->getPrevious());
        }
    }

    #[TestDox('Editar contato: nome e telefone mudam, a correção vira nota na conversa e a trilha guarda só os campos')]
    public function testEditarContato(): void
    {
        $this->entrar($this->usuario(primario: true));
        $conversa = $this->conversa('5561988880002', '5561988880002');

        $r = $this->json('POST', $this->url($conversa, '/contato'), ['_token' => $this->token(), 'nome' => 'Helena Prado', 'telefone' => '(61) 99630-1177']);

        self::assertResponseIsSuccessful();
        self::assertSame('Helena Prado', $r['painel']['contato']['nome']);
        self::assertSame('(61) 99630-1177', $r['painel']['contato']['telefone']);
        $nota = $this->em->getRepository(MensagemDoWhatsapp::class)->findOneBy(['conversa' => $conversa, 'direcao' => DirecaoDaMensagem::Nota]);
        self::assertNotNull($nota);
        self::assertSame('Cadastro do contato corrigido: nome de "5561988880002" para "Helena Prado" e telefone de (61) 98888-0002 para (61) 99630-1177.', $nota->getTexto());
        $evento = $this->ultimoEvento('contato_corrigido');
        self::assertSame(['nome', 'telefone'], $evento->getDados()['campos']);
        self::assertStringNotContainsString('Helena', json_encode($evento->getDados(), \JSON_THROW_ON_ERROR), 'a trilha não guarda o nome');

        $this->json('POST', $this->url($conversa, '/contato'), ['_token' => $this->token(), 'nome' => 'Helena Prado', 'telefone' => '123']);
        self::assertResponseStatusCodeSame(422, 'telefone que não vira E.164');
        $this->conversa('5561977770000', 'Outra pessoa');
        $erro = $this->json('POST', $this->url($conversa, '/contato'), ['_token' => $this->token(), 'nome' => '', 'telefone' => '+55 61 97777-0000']);
        self::assertResponseStatusCodeSame(422, 'telefone de outro contato do escritório');
        self::assertSame('Este telefone já é de outro contato do escritório.', $erro['erro']);
    }

    #[TestDox('Observações internas: gravam, e a trilha registra que mudaram sem o texto')]
    public function testObservacoes(): void
    {
        $this->entrar($this->usuario(primario: true));
        $conversa = $this->conversa('5561988880003', 'Maria Souza');

        $r = $this->json('POST', $this->url($conversa, '/observacoes'), ['_token' => $this->token(), 'observacoes' => 'Prefere atendimento depois das 14h.']);

        self::assertResponseIsSuccessful();
        self::assertSame('Prefere atendimento depois das 14h.', $r['painel']['contato']['observacoes']);
        $evento = $this->ultimoEvento('observacoes_do_contato');
        self::assertSame(['contato_id' => $conversa->getContato()->getId()], $evento->getDados());
    }

    #[TestDox('Foto: a imagem enviada vira a foto do contato, servida só a quem vê a conversa; o que não é imagem dá 422')]
    public function testFoto(): void
    {
        $this->entrar($this->usuario(primario: true));
        $conversa = $this->conversa('5561988880004', 'Maria Souza');

        $this->client->request('POST', $this->url($conversa, '/foto'), [], ['foto' => $this->upload(base64_decode(self::JPEG_1X1, true) ?: '', 'foto.jpg')], ['HTTP_X_CSRF_TOKEN' => $this->token(), 'HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        $painel = json_decode((string) $this->client->getResponse()->getContent(), true)['painel'];
        self::assertStringStartsWith('/whatsapp/central/painel/contatos/' . $conversa->getContato()->getId() . '/foto?v=', $painel['contato']['foto']);
        $this->client->request('GET', $painel['contato']['foto']);
        self::assertResponseIsSuccessful();
        self::assertSame(['contato_id' => $conversa->getContato()->getId()], $this->ultimoEvento('foto_do_contato')->getDados());

        $this->client->request('POST', $this->url($conversa, '/foto'), [], ['foto' => $this->upload('não sou imagem', 'foto.txt')], ['HTTP_X_CSRF_TOKEN' => $this->token(), 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(422);
    }

    #[TestDox('Pasta: a busca exige a permissão de pastas; vincular grava a pasta, o cartão "whatsapp" no Registro e a trilha')]
    public function testVincularPasta(): void
    {
        $colaborador = $this->usuario(primario: false, permissoes: self::COLABORADOR_DE_PASTAS);
        $conversa = $this->conversa('5561988880005', 'Maria Souza');
        $pasta = $this->pasta('1361', 'Indenizatória');
        $this->entrar($colaborador);

        $busca = $this->json('GET', '/whatsapp/central/painel/pastas?q=1361');
        self::assertResponseIsSuccessful();
        self::assertContains('1361 · INDENIZATÓRIA', array_column($busca['pastas'], 'titulo'));

        $r = $this->json('POST', $this->url($conversa, '/pasta'), ['_token' => $this->token(), 'pastaId' => $pasta->getId()]);

        self::assertResponseIsSuccessful();
        self::assertSame(['id' => $pasta->getId(), 'numero' => '1361', 'texto' => '1361 · INDENIZATÓRIA', 'url' => '/pasta/' . $pasta->getId()], $r['painel']['pasta']);
        $cartao = $this->em->getRepository(PastaMensagem::class)->findOneBy(['pasta' => $pasta, 'sistema' => 'whatsapp']);
        self::assertNotNull($cartao);
        self::assertStringContainsString('Conversa do WhatsApp com Maria Souza ((61) 98888-0005) vinculada a esta pasta.', (string) $cartao->getConteudo());
        self::assertSame('pasta', $this->ultimoEvento('pasta_vinculada')->getCategoria()->value);

        $this->entrar($this->usuario(primario: false));
        $this->json('GET', '/whatsapp/central/painel/pastas?q=1361');
        self::assertResponseStatusCodeSame(403, 'sem a permissão de pastas, nada de busca');
    }

    #[TestDox('Pasta com cadeado: fora da busca e recusada no vínculo (404, como se não existisse); de outro escritório também')]
    public function testPastaComCadeado(): void
    {
        $colaborador = $this->usuario(primario: false, permissoes: self::COLABORADOR_DE_PASTAS);
        $conversa = $this->conversa('5561988880006', 'Maria Souza');
        $trancada = $this->pasta('1399', 'Trancada');
        $this->em->persist(new CadeadoDaPasta($this->escritorio, $trancada, ModoDoCadeado::Todos, null, new \DateTimeImmutable()));
        $this->em->flush();
        [$outroEscritorio] = $this->escritorioConectado('PN-PASTA-' . uniqid(), 'WABA-PASTA-' . uniqid());
        $deFora = PastaFactory::createOne(['tenant' => $outroEscritorio, 'nup' => '1398'])->_real();
        $this->entrar($colaborador);

        $busca = $this->json('GET', '/whatsapp/central/painel/pastas?q=139');
        self::assertNotContains($trancada->getId(), array_column($busca['pastas'], 'id'));
        foreach ([$trancada, $deFora] as $pasta) {
            $this->json('POST', $this->url($conversa, '/pasta'), ['_token' => $this->token(), 'pastaId' => $pasta->getId()]);
            self::assertResponseStatusCodeSame(404);
        }
        $this->em->clear();
        self::assertNull($this->em->find(ConversaDoWhatsapp::class, $conversa->getId())?->getPasta());
    }

    #[TestDox('Registrar na pasta: a mensagem vai ao Registro da pasta, a nota do desenho entra na conversa; sem pasta, 422; mensagem de outra conversa, 404')]
    public function testRegistrarNaPasta(): void
    {
        $this->entrar($this->usuario(primario: true));
        $conversa = $this->conversa('5561988880007', 'Maria Souza', 'Envio o contrato amanhã.');
        $outra = $this->conversa('5561988880008', 'João Lima');
        $mensagem = $this->mensagemDe($conversa);

        $this->json('POST', $this->url($conversa, '/registrar'), ['_token' => $this->token(), 'mensagemId' => $mensagem->getId()]);
        self::assertResponseStatusCodeSame(422, 'sem pasta vinculada');

        $pasta = $this->pasta('1360', 'Contrato de locação');
        $this->json('POST', $this->url($conversa, '/pasta'), ['_token' => $this->token(), 'pastaId' => $pasta->getId()]);
        $this->json('POST', $this->url($conversa, '/registrar'), ['_token' => $this->token(), 'mensagemId' => $mensagem->getId()]);

        self::assertResponseIsSuccessful();
        $cartoes = $this->em->getRepository(PastaMensagem::class)->findBy(['pasta' => $pasta, 'sistema' => 'whatsapp']);
        self::assertCount(2, $cartoes, 'o do vínculo e o da mensagem');
        self::assertStringContainsString('Envio o contrato amanhã.', implode(' ', array_map(static fn (PastaMensagem $m): string => (string) $m->getConteudo(), $cartoes)));
        $notas = $this->em->getRepository(MensagemDoWhatsapp::class)->findBy(['conversa' => $conversa, 'direcao' => DirecaoDaMensagem::Nota]);
        self::assertSame(['Registrado na pasta 1360 · CONTRATO DE LOCAÇÃO: "Envio o contrato amanhã."'], array_map(static fn (MensagemDoWhatsapp $m): ?string => $m->getTexto(), $notas));

        $this->json('POST', $this->url($conversa, '/registrar'), ['_token' => $this->token(), 'mensagemId' => $this->mensagemDe($outra)->getId()]);
        self::assertResponseStatusCodeSame(404);
    }

    #[TestDox('Guardar na pasta: o arquivo da conversa vira documento da pasta, com cópia própria, cartão no Registro e nota na conversa')]
    public function testGuardarArquivoNaPasta(): void
    {
        $this->entrar($this->usuario(primario: true));
        $conversa = $this->conversa('5561988880009', 'Maria Souza');
        $anexo = $this->anexo($conversa, 'peticao.pdf');
        $pasta = $this->pasta('1363', 'Cumprimento de sentença');
        $this->json('POST', $this->url($conversa, '/pasta'), ['_token' => $this->token(), 'pastaId' => $pasta->getId()]);

        $painel = $this->json('GET', $this->url($conversa));
        self::assertSame(1, $painel['arquivos']['total']);
        self::assertSame('peticao.pdf', $painel['arquivos']['itens'][0]['nome']);
        self::assertSame('Maria Souza', $painel['arquivos']['itens'][0]['quem']);
        self::assertIsInt($painel['arquivos']['itens'][0]['mensagemId'], 'o "Apagar" da janela do arquivo (2.4a) usa o id da mensagem');

        $this->json('POST', $this->url($conversa, '/guardar'), ['_token' => $this->token(), 'anexoId' => $anexo->getId()]);

        self::assertResponseIsSuccessful();
        $documento = $this->em->getRepository(PastaDocumento::class)->findOneBy(['pasta' => $pasta, 'nomeOriginal' => 'peticao.pdf']);
        self::assertNotNull($documento);
        self::assertNotSame($anexo->getChave(), $documento->getCaminhoArquivo(), 'a pasta tem a própria cópia');
        self::assertSame('%PDF-1.4 teste', static::getContainer()->get(ArmazenamentoDeArquivos::class)->ler(ChavesDePasta::documento($documento)));
        self::assertNotNull($this->em->getRepository(MensagemDoWhatsapp::class)->findOneBy(['conversa' => $conversa, 'texto' => 'Arquivo peticao.pdf guardado na pasta 1363 · CUMPRIMENTO DE SENTENÇA.']));
        self::assertSame(['pasta_id', 'anexo_id', 'documento_id'], array_keys($this->ultimoEvento('arquivo_guardado_na_pasta')->getDados()));
    }

    #[TestDox('V4: o colaborador que vê pela pasta a conversa de outra pessoa abre o painel sem poder mudar e recebe 403 nas escritas')]
    public function testColaboradorNaConversaDeOutro(): void
    {
        $outro = $this->usuario(primario: false);
        $colaborador = $this->usuario(primario: false, permissoes: self::COLABORADOR_DE_PASTAS);
        $conversa = $this->conversa('5561988880010', 'Maria Souza');
        $conversa->assumirSeLivre($outro, new \DateTimeImmutable());
        $pasta = $this->pasta('1365', 'Revisional');
        $conversa->vincularPasta($pasta);
        $this->em->flush();
        $this->entrar($colaborador);

        $painel = $this->json('GET', $this->url($conversa));
        self::assertResponseIsSuccessful();
        self::assertFalse($painel['podeMudar']);
        foreach (['/contato' => ['nome' => 'X'], '/observacoes' => ['observacoes' => 'X'], '/pasta' => ['pastaId' => $pasta->getId()]] as $acao => $corpo) {
            $this->json('POST', $this->url($conversa, $acao), ['_token' => $this->token()] + $corpo);
            self::assertResponseStatusCodeSame(403, $acao);
        }
    }

    #[TestDox('B4 e outro escritório: conversa de outra pessoa sem pasta e conversa de outro escritório dão 404 em toda rota')]
    public function testNaoVe(): void
    {
        $outro = $this->usuario(primario: false);
        $colaborador = $this->usuario(primario: false);
        $deOutro = $this->conversa('5561988880011', 'Maria Souza');
        $deOutro->assumirSeLivre($outro, new \DateTimeImmutable());
        $this->em->flush();
        $this->entrar($colaborador);
        $this->json('GET', $this->url($deOutro));
        self::assertResponseStatusCodeSame(404, 'conversa de outro, sem pasta: não vê (B4)');
        $this->json('POST', $this->url($deOutro, '/contato'), ['_token' => $this->token(), 'nome' => 'X']);
        self::assertResponseStatusCodeSame(404);

        $conversa = $this->conversa('5561988880012', 'João Lima');
        [$this->escritorio] = $this->escritorioConectado('PN-OUTRO-' . uniqid(), 'WABA-OUTRO-' . uniqid());
        $configuracao = new ConfiguracaoDoWhatsapp($this->escritorio);
        $configuracao->liberarPeloMaster();
        $this->em->persist($configuracao);
        $this->em->flush();
        $this->entrar($this->usuario(primario: true));
        $this->json('GET', $this->url($conversa));
        self::assertResponseStatusCodeSame(404);
        $this->json('POST', $this->url($conversa, '/observacoes'), ['_token' => $this->token(), 'observacoes' => 'X']);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/whatsapp/central/painel/contatos/' . $conversa->getContato()->getId() . '/foto');
        self::assertResponseStatusCodeSame(404);
    }

    #[TestDox('CSRF: sem o token, toda escrita do painel dá 403 e nada muda')]
    public function testSemToken(): void
    {
        $this->entrar($this->usuario(primario: true));
        $conversa = $this->conversa('5561988880013', 'Maria Souza');
        foreach (['/contato', '/observacoes', '/foto', '/pasta', '/registrar', '/guardar'] as $acao) {
            $this->json('POST', $this->url($conversa, $acao), ['_token' => 'errado', 'nome' => 'X', 'observacoes' => 'X']);
            self::assertResponseStatusCodeSame(403, $acao);
        }
        $this->em->clear();
        $contato = $this->em->find(ContatoDoWhatsapp::class, $conversa->getContato()->getId());
        self::assertNotNull($contato);
        self::assertNull($contato->getNome());
        self::assertNull($contato->getObservacoes());
    }

    #[TestDox('B5: o Master que não é membro do escritório recebe 403 em toda rota do painel')]
    public function testMasterDeFora(): void
    {
        $conversa = $this->conversa('5561988880014', 'Maria Souza');
        $master = $this->usuario(primario: false, papeis: [RegraDosMasters::PAPEL_MASTER]);
        $vinculo = $this->em->getRepository(UserTenant::class)->findOneBy(['user' => $master, 'tenant' => $this->escritorio]);
        self::assertNotNull($vinculo);
        $vinculo->alterarSituacao(SituacaoNaEquipe::Suspenso);
        $this->em->flush();
        $this->entrar($master);
        $rotas = [['GET', $this->url($conversa)], ['GET', '/whatsapp/central/painel/pastas'], ['GET', '/whatsapp/central/painel/contatos/' . $conversa->getContato()->getId() . '/foto']];
        foreach (['/contato', '/observacoes', '/foto', '/pasta', '/registrar', '/guardar'] as $acao) {
            $rotas[] = ['POST', $this->url($conversa, $acao)];
        }
        foreach ($rotas as [$metodo, $url]) {
            $this->client->request($metodo, $url, [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], '{"nome":"X"}');
            self::assertResponseStatusCodeSame(403, $metodo . ' ' . $url);
        }
    }

    private function url(ConversaDoWhatsapp $conversa, string $acao = ''): string
    {
        return '/whatsapp/central/conversas/' . $conversa->getId() . '/painel' . $acao;
    }

    private function conversa(string $telefone, string $nome, string $texto = 'Bom dia'): ConversaDoWhatsapp
    {
        $momento = new \DateTimeImmutable('-1 minute');
        $this->escritorio = $this->em->getReference(Tenant::class, $this->escritorio->getId());
        $contato = new ContatoDoWhatsapp($this->escritorio, TelefoneE164::deDigitos($telefone), null, $momento);
        $contato->atualizarDoWhatsapp($nome, null, null);
        $conversa = new ConversaDoWhatsapp($this->escritorio, $contato);
        $atendimento = new AtendimentoDoWhatsapp($this->escritorio, $conversa, (int) $momento->format('Y'), random_int(1, 999999), $momento);
        $conversa->comecarAtendimento($atendimento);
        $conversa->receberDoCliente($momento, $texto);
        $mensagem = MensagemDoWhatsapp::recebida($conversa, $atendimento, 'wamid.' . uniqid(), TipoDeMensagem::Texto, $texto, $momento, $momento);
        foreach ([$contato, $conversa, $atendimento, $mensagem] as $entidade) {
            $this->em->persist($entidade);
        }
        $this->em->flush();

        return $conversa;
    }

    private function mensagemDe(ConversaDoWhatsapp $conversa): MensagemDoWhatsapp
    {
        $mensagem = $this->em->getRepository(MensagemDoWhatsapp::class)->findOneBy(['conversa' => $conversa, 'direcao' => DirecaoDaMensagem::Entrada]);
        self::assertNotNull($mensagem);

        return $mensagem;
    }

    private function anexo(ConversaDoWhatsapp $conversa, string $nome): AnexoDoWhatsapp
    {
        $mensagem = $this->mensagemDe($conversa);
        $anexo = new AnexoDoWhatsapp($this->escritorio, $mensagem, 'MID-' . uniqid(), 'application/pdf', $nome);
        $gravado = static::getContainer()->get(ArmazenamentoDeArquivos::class)->gravar(ChavesDeWhatsapp::novoAnexo($anexo, 'pdf'), FonteDeConteudo::deTexto('%PDF-1.4 teste'));
        $anexo->disponibilizar($gravado->chave->nome, $gravado->tamanhoBytes, 'application/pdf', str_repeat('a', 64));
        $this->em->persist($anexo);
        $this->em->flush();

        return $anexo;
    }

    private function pasta(string $nup, string $acao): Pasta
    {
        return PastaFactory::createOne(['tenant' => $this->escritorio, 'nup' => $nup, 'nomeAcao' => $acao])->_real();
    }

    private function ultimoEvento(string $acao): EventoDaTrilhaDoWhatsapp
    {
        $evento = $this->em->getRepository(EventoDaTrilhaDoWhatsapp::class)->findOneBy(['tenant' => $this->escritorio, 'acao' => $acao], ['id' => 'DESC']);
        self::assertNotNull($evento, 'evento ' . $acao . ' na trilha');

        return $evento;
    }

    private function upload(string $conteudo, string $nome): UploadedFile
    {
        $caminho = tempnam(sys_get_temp_dir(), 'foto');
        file_put_contents((string) $caminho, $conteudo);

        return new UploadedFile((string) $caminho, $nome, null, null, true);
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
                $permissao = (new Permission())->setCode($codigo)->setDescription('Acesso')->setGroup('modules');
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
