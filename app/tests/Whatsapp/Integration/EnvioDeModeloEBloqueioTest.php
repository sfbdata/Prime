<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Entity\Tenant\Tenant;
use App\Repository\UserTenantRepository;
use App\Shared\Telefone\TelefoneE164;
use App\Tenant\Service\RegraDosPrimarios;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Tests\Whatsapp\Apoio\PessoasDoEscritorio;
use App\Tests\Whatsapp\Falso\ClienteDaMetaFalso;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Entity\ConsentimentoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\EventoDaTrilhaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Entity\ModeloDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\CategoriaDoModelo;
use App\Whatsapp\Enum\MotivoDaRecusaDoEnvio;
use App\Whatsapp\Enum\SituacaoDaMensagem;
use App\Whatsapp\Enum\SituacaoDoConsentimento;
use App\Whatsapp\Enum\SituacaoDoModelo;
use App\Whatsapp\Exception\EnvioRecusado;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Exception\SoOPrimarioConectaOWhatsappException;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Repository\ModeloDoWhatsappRepository;
use App\Whatsapp\Service\ConexaoAtivaDoWhatsapp;
use App\Whatsapp\Service\GuardaDeEnvioDoWhatsapp;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\RegistroDeConsentimento;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\UseCase\BloquearContatoDoWhatsappUseCase;
use App\Whatsapp\UseCase\EnviarModeloDoWhatsappUseCase;
use App\Whatsapp\UseCase\RegistrarDescadastroDoWhatsappUseCase;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * O envio de modelo, o bloqueio e o descadastro (PR 2.5) com o banco de verdade e a Meta falsa: a guarda decide antes
 * da Meta, a mensagem fica gravada com o resultado e a trilha registra sem o texto.
 */
#[CoversClass(EnviarModeloDoWhatsappUseCase::class)]
#[CoversClass(BloquearContatoDoWhatsappUseCase::class)]
#[CoversClass(RegistrarDescadastroDoWhatsappUseCase::class)]
#[CoversClass(RegistroDeConsentimento::class)]
final class EnvioDeModeloEBloqueioTest extends KernelTestCase
{
    use CenarioDoWhatsapp;
    use PessoasDoEscritorio;

    private const AGORA = '2026-12-18 10:00:00';
    private const CORPO = 'Olá, {{1}}. Sua audiência é em {{2}}.';

    private EntityManagerInterface $em;
    private ClienteDaMetaFalso $meta;
    private MockClock $relogio;
    private Tenant $tenant;
    private ConexaoWhatsapp $conexao;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->meta = new ClienteDaMetaFalso();
        $this->relogio = new MockClock(new \DateTimeImmutable(self::AGORA));
        [$this->tenant, $this->conexao] = $this->escritorioConectado('PN-ENV', 'WABA-ENV');
    }

    #[TestDox('Dentro da janela, o modelo aprovado vai à Meta com os valores; a mensagem fica enviada, ligada ao modelo, e a trilha não guarda o texto')]
    public function testEnviaModeloAprovado(): void
    {
        $usuario = $this->colaboradorDe($this->tenant);
        $conversa = $this->conversa('-1 hour');
        $modelo = $this->modelo(SituacaoDoModelo::Aprovado);

        $mensagem = $this->enviar()->executar($usuario, $this->tenant, (int) $conversa->getId(), (int) $modelo->getId(), [' Ana ', '20/12']);

        self::assertSame(SituacaoDaMensagem::Enviada, $mensagem->getSituacao());
        self::assertSame('wamid.falso.1', $mensagem->getWamid());
        self::assertSame('Olá, Ana. Sua audiência é em 20/12.', $mensagem->getTexto());
        self::assertSame($modelo->getId(), $mensagem->getModelo()?->getId());
        self::assertSame([['destino' => '5561999990000', 'nome' => 'lembrete_audiencia', 'idioma' => 'pt_BR', 'valores' => ['Ana', '20/12']]], $this->meta->modelosEnviados);
        $evento = $this->evento('modelo_enviado');
        self::assertNotNull($evento);
        self::assertSame(CategoriaDaTrilha::Envio, $evento->getCategoria());
        self::assertStringNotContainsString('Ana', (string) json_encode($evento->getDados()));
        // A conversa sobe na lista da central com o texto preenchido, como na resposta de texto.
        $this->em->refresh($conversa);
        self::assertSame('Olá, Ana. Sua audiência é em 20/12.', $conversa->getUltimaMensagemResumo());
        self::assertEquals($mensagem->getCriadaEm(), $conversa->getUltimaMensagemEm());
        self::assertFalse($conversa->isNaoRespondida());
    }

    #[TestDox('Fora da janela, o modelo aprovado ainda sai: é ele que reabre a conversa')]
    public function testModeloForaDaJanela(): void
    {
        $conversa = $this->conversa('-3 days');
        $modelo = $this->modelo(SituacaoDoModelo::Aprovado);

        $mensagem = $this->enviar()->executar($this->colaboradorDe($this->tenant), $this->tenant, (int) $conversa->getId(), (int) $modelo->getId(), ['Ana', '20/12']);

        self::assertSame(SituacaoDaMensagem::Enviada, $mensagem->getSituacao());
    }

    #[TestDox('Fora da janela e com a cota do dia cheia, a guarda recusa antes da Meta')]
    public function testCotaEsgotada(): void
    {
        $this->conexao->atualizarDaMeta('Escritório', 'GREEN', 1, false);
        $modelo = $this->modelo(SituacaoDoModelo::Aprovado);
        $usuario = $this->colaboradorDe($this->tenant);
        $this->enviar()->executar($usuario, $this->tenant, (int) $this->conversa('-3 days', '5561999990001')->getId(), (int) $modelo->getId(), ['Ana', '20/12']);

        $this->assertRecusado(MotivoDaRecusaDoEnvio::CotaEsgotada, fn () => $this->enviar()->executar($usuario, $this->tenant, (int) $this->conversa('-3 days', '5561999990002')->getId(), (int) $modelo->getId(), ['Bia', '21/12']));
        self::assertCount(1, $this->meta->modelosEnviados);
    }

    #[TestDox('B5: a vaga da cota é conferida de novo sob a trava; um envio que entrou antes dela ocupa a última vaga e este recusa sem gravar')]
    public function testCotaConferidaDentroDaTrava(): void
    {
        $this->conexao->atualizarDaMeta('Escritório', 'GREEN', 1, false);
        $modelo = $this->modelo(SituacaoDoModelo::Aprovado);
        $usuario = $this->colaboradorDe($this->tenant);
        $conversa = $this->conversa('-3 days', '5561999990001');
        $outra = $this->conversa('-3 days', '5561999990002');
        // O envio concorrente grava a pendente dele depois da primeira conferência da guarda e antes da trava: o gancho
        // roda quando o UseCase lê a conexão para chamar a Meta, entre uma coisa e outra.
        $concorrente = function () use ($outra, $modelo, $usuario): void {
            $this->em->persist(MensagemDoWhatsapp::modeloEnviado($outra, null, $modelo, 'Olá, Bia.', $usuario, $this->relogio->now()));
            $this->em->flush();
        };

        $this->assertRecusado(MotivoDaRecusaDoEnvio::CotaEsgotada, fn () => $this->enviar($this->conexaoAtiva($concorrente))->executar($usuario, $this->tenant, (int) $conversa->getId(), (int) $modelo->getId(), ['Ana', '20/12']));

        self::assertSame([], $this->meta->modelosEnviados);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM whatsapp_mensagem WHERE conversa_id = ?', [$conversa->getId()]), 'a recusa dentro da trava não grava a pendente');
    }

    #[TestDox('B5: o envio de modelo espera a trava da cota do escritório antes de gravar a pendente')]
    public function testEnvioEsperaATravaDaCota(): void
    {
        $conversa = $this->conversa('-3 days');
        $modelo = $this->modelo(SituacaoDoModelo::Aprovado);
        $usuario = $this->colaboradorDe($this->tenant);
        $parametros = array_intersect_key($this->em->getConnection()->getParams(), array_flip(['driver', 'host', 'port', 'dbname', 'user', 'password', 'charset', 'serverVersion']));
        $fora = DriverManager::getConnection($parametros);
        try {
            // Outro envio do mesmo escritório segura a trava (de sessão, para a conexão de fora não precisar de transação).
            $fora->executeQuery('SELECT pg_advisory_lock(?, ?)', [MensagemDoWhatsappRepository::CLASSE_TRAVA_DA_COTA, $this->tenant->getId()]);
            $this->em->getConnection()->executeStatement("SET LOCAL lock_timeout = '400ms'");

            try {
                $this->enviar()->executar($usuario, $this->tenant, (int) $conversa->getId(), (int) $modelo->getId(), ['Ana', '20/12']);
                self::fail('o envio passou sem esperar a trava da cota');
            } catch (DriverException $erro) {
                self::assertSame('55P03', $erro->getSQLState(), 'só o lock_not_available prova que o envio esperou a trava');
            }
        } finally {
            $fora->executeQuery('SELECT pg_advisory_unlock_all()');
            $fora->close();
        }
        self::assertSame([], $this->meta->chamadas);
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM whatsapp_mensagem WHERE conversa_id = ? AND direcao = ?', [$conversa->getId(), 'saida']));
    }

    #[TestDox('B5: a trava da cota segura só o escritório dela, até o fim da transação')]
    public function testTravaDaCotaPorEscritorio(): void
    {
        $repositorio = static::getContainer()->get(MensagemDoWhatsappRepository::class);
        $conexao = $this->em->getConnection();
        $outra = DriverManager::getConnection(array_intersect_key($conexao->getParams(), array_flip(['driver', 'host', 'port', 'dbname', 'user', 'password', 'charset', 'serverVersion'])));
        try {
            $conexao->beginTransaction();
            $repositorio->travarACotaDoEscritorio($this->tenant);
            self::assertFalse((bool) $outra->fetchOne('SELECT pg_try_advisory_lock(?, ?)', [MensagemDoWhatsappRepository::CLASSE_TRAVA_DA_COTA, $this->tenant->getId()]), 'outra conexão não pega a trava do mesmo escritório');
            self::assertTrue((bool) $outra->fetchOne('SELECT pg_try_advisory_lock(?, ?)', [MensagemDoWhatsappRepository::CLASSE_TRAVA_DA_COTA, (int) $this->tenant->getId() + 1_000_000]), 'outro escritório não espera');
            $conexao->rollBack();
            self::assertTrue((bool) $outra->fetchOne('SELECT pg_try_advisory_lock(?, ?)', [MensagemDoWhatsappRepository::CLASSE_TRAVA_DA_COTA, $this->tenant->getId()]), 'o fim da transação solta a trava');
        } finally {
            $outra->executeQuery('SELECT pg_advisory_unlock_all()');
            $outra->close();
        }
    }

    #[TestDox('Modelo que a Meta ainda não aprovou não sai, e nada fica gravado')]
    public function testModeloNaoAprovado(): void
    {
        $conversa = $this->conversa('-1 hour');
        $modelo = $this->modelo(SituacaoDoModelo::Pendente);

        $this->assertRecusado(MotivoDaRecusaDoEnvio::ModeloNaoAprovado, fn () => $this->enviar()->executar($this->colaboradorDe($this->tenant), $this->tenant, (int) $conversa->getId(), (int) $modelo->getId(), ['Ana', '20/12']));
        self::assertSame([], $this->meta->chamadas);
        self::assertSame(0, $this->em->getRepository(MensagemDoWhatsapp::class)->count(['conversa' => $conversa]));
    }

    #[TestDox('Contato bloqueado pelo escritório não recebe modelo')]
    public function testContatoBloqueado(): void
    {
        $conversa = $this->conversa('-1 hour');
        $conversa->getContato()->bloquear(null, $this->relogio->now());
        $this->em->flush();
        $modelo = $this->modelo(SituacaoDoModelo::Aprovado);

        $this->assertRecusado(MotivoDaRecusaDoEnvio::Bloqueado, fn () => $this->enviar()->executar($this->colaboradorDe($this->tenant), $this->tenant, (int) $conversa->getId(), (int) $modelo->getId(), ['Ana', '20/12']));
        self::assertSame([], $this->meta->chamadas);
    }

    #[TestDox('Recusa da Meta: a mensagem fica em falha com a frase simples e a trilha guarda o código')]
    public function testMetaRecusaEnvio(): void
    {
        $conversa = $this->conversa('-1 hour');
        $modelo = $this->modelo(SituacaoDoModelo::Aprovado);
        $this->meta->falha = new FalhaNaMeta(131026, 'undeliverable', 400);

        $mensagem = $this->enviar()->executar($this->colaboradorDe($this->tenant), $this->tenant, (int) $conversa->getId(), (int) $modelo->getId(), ['Ana', '20/12']);

        self::assertSame(SituacaoDaMensagem::Falha, $mensagem->getSituacao());
        self::assertSame(131026, $mensagem->getErroCodigo());
        self::assertSame((new FalhaNaMeta(131026, 'x'))->textoSimples(), $mensagem->getErroTexto());
        self::assertSame(131026, $this->evento('modelo_nao_enviado')?->getDados()['erro'] ?? null);
    }

    #[TestDox('Contato sem telefone, só com o identificador do WhatsApp (BSUID): o modelo vai pelo identificador')]
    public function testDestinoPeloBsuid(): void
    {
        $conversa = $this->conversa('-1 hour', null, 'BR.BSUID123');
        $modelo = $this->modelo(SituacaoDoModelo::Aprovado);

        $this->enviar()->executar($this->colaboradorDe($this->tenant), $this->tenant, (int) $conversa->getId(), (int) $modelo->getId(), ['Ana', '20/12']);

        self::assertSame('BR.BSUID123', $this->meta->modelosEnviados[0]['destino']);
    }

    #[TestDox('Cada variável precisa de um valor: faltou um, o pedido volta antes da guarda e da Meta')]
    public function testValoresIncompletos(): void
    {
        $conversa = $this->conversa('-1 hour');
        $modelo = $this->modelo(SituacaoDoModelo::Aprovado);

        $this->expectException(PedidoRecusadoNoWhatsapp::class);
        try {
            $this->enviar()->executar($this->colaboradorDe($this->tenant), $this->tenant, (int) $conversa->getId(), (int) $modelo->getId(), ['Ana', '  ']);
        } finally {
            self::assertSame([], $this->meta->chamadas);
        }
    }

    #[TestDox('Conversa de outro escritório não é achada')]
    public function testConversaDeOutroEscritorio(): void
    {
        $conversa = $this->conversa('-1 hour');
        $modelo = $this->modelo(SituacaoDoModelo::Aprovado);
        [$outro] = $this->escritorioConectado('PN-OUTRO', 'WABA-OUTRO');

        $this->expectException(PedidoRecusadoNoWhatsapp::class);
        $this->enviar()->executar($this->colaboradorDe($outro), $outro, (int) $conversa->getId(), (int) $modelo->getId(), ['Ana', '20/12']);
    }

    #[TestDox('Descadastro: registra uma vez só, tira do envio em massa e não trava a conversa individual (B15)')]
    public function testDescadastroNaoTravaAConversa(): void
    {
        $usuario = $this->colaboradorDe($this->tenant);
        $conversa = $this->conversa('-1 hour');
        $modelo = $this->modelo(SituacaoDoModelo::Aprovado);

        self::assertTrue($this->descadastro()->executar($usuario, $this->tenant, (int) $conversa->getId()));
        self::assertFalse($this->descadastro()->executar($usuario, $this->tenant, (int) $conversa->getId()));

        $contato = $conversa->getContato();
        self::assertSame(SituacaoDoConsentimento::Retirado, $contato->getConsentimento());
        self::assertTrue($contato->estaDescadastrado());
        self::assertSame(1, $this->em->getRepository(ConsentimentoDoWhatsapp::class)->count(['contato' => $contato]));
        self::assertSame(CategoriaDaTrilha::Bloqueio, $this->evento('descadastro_registrado')?->getCategoria());

        $mensagem = $this->enviar()->executar($usuario, $this->tenant, (int) $conversa->getId(), (int) $modelo->getId(), ['Ana', '20/12']);
        self::assertSame(SituacaoDaMensagem::Enviada, $mensagem->getSituacao());
    }

    #[TestDox('O primário bloqueia dentro da janela: a Meta recebe o pedido, o contato fica bloqueado e a trilha registra')]
    public function testPrimarioBloqueiaEDesbloqueia(): void
    {
        $primario = $this->primarioDe($this->tenant);
        $conversa = $this->conversa('-1 hour');

        $this->bloqueio()->bloquear($primario, $this->tenant, (int) $conversa->getId());

        $contato = $conversa->getContato();
        self::assertTrue($contato->estaBloqueado());
        self::assertSame($primario->getId(), $contato->getBloqueadoPor()?->getId());
        self::assertSame(['5561999990000'], $this->meta->bloqueados);
        self::assertSame(CategoriaDaTrilha::Bloqueio, $this->evento('contato_bloqueado')?->getCategoria());

        $this->bloqueio()->desbloquear($primario, $this->tenant, (int) $conversa->getId());

        self::assertFalse($contato->estaBloqueado());
        self::assertSame([], $this->meta->bloqueados);
        self::assertNotNull($this->evento('contato_desbloqueado'));
    }

    #[TestDox('Só o primário bloqueia')]
    public function testSoOPrimarioBloqueia(): void
    {
        $conversa = $this->conversa('-1 hour');

        $this->expectException(SoOPrimarioConectaOWhatsappException::class);
        $this->bloqueio()->bloquear($this->colaboradorDe($this->tenant), $this->tenant, (int) $conversa->getId());
    }

    #[TestDox('Fora da janela, a Meta não deixa bloquear: o pedido volta com a alternativa do desenho, sem chamar a Meta')]
    public function testBloqueioForaDaJanela(): void
    {
        $conversa = $this->conversa('-3 days');

        try {
            $this->bloqueio()->bloquear($this->primarioDe($this->tenant), $this->tenant, (int) $conversa->getId());
            self::fail('Deveria recusar fora da janela.');
        } catch (PedidoRecusadoNoWhatsapp $e) {
            self::assertSame(BloquearContatoDoWhatsappUseCase::FORA_DA_JANELA, $e->getMessage());
        }
        self::assertSame([], $this->meta->chamadas);
        self::assertFalse($conversa->getContato()->estaBloqueado());
    }

    #[TestDox('Se a Meta responder 131047 (janela fechada), a tela mostra a mesma frase e o contato não fica bloqueado')]
    public function testMetaRecusaBloqueioPelaJanela(): void
    {
        $conversa = $this->conversa('-1 hour');
        $this->meta->falha = new FalhaNaMeta(131047, 'Re-engagement message', 400);

        try {
            $this->bloqueio()->bloquear($this->primarioDe($this->tenant), $this->tenant, (int) $conversa->getId());
            self::fail('Deveria recusar.');
        } catch (PedidoRecusadoNoWhatsapp $e) {
            self::assertSame(BloquearContatoDoWhatsappUseCase::FORA_DA_JANELA, $e->getMessage());
        }
        self::assertFalse($conversa->getContato()->estaBloqueado());
    }

    #[TestDox('Modelo de outro escritório não é achado, mesmo com a conversa do próprio')]
    public function testModeloDeOutroEscritorio(): void
    {
        $conversa = $this->conversa('-1 hour');
        [$outro] = $this->escritorioConectado('PN-OUTRO', 'WABA-OUTRO');
        $modelo = ModeloDoWhatsapp::daMeta($outro, '8001', 'do_outro', 'pt_BR', CategoriaDoModelo::Utilidade, SituacaoDoModelo::Aprovado, self::CORPO, [], $this->relogio->now());
        $this->em->persist($modelo);
        $this->em->flush();

        $this->expectException(PedidoRecusadoNoWhatsapp::class);
        $this->enviar()->executar($this->colaboradorDe($this->tenant), $this->tenant, (int) $conversa->getId(), (int) $modelo->getId(), ['Ana', '20/12']);
    }

    #[TestDox('A Meta não respondeu: a mensagem fica em falha com a frase que manda conferir antes de reenviar')]
    public function testSemRespostaDaMeta(): void
    {
        $conversa = $this->conversa('-1 hour');
        $modelo = $this->modelo(SituacaoDoModelo::Aprovado);
        $this->meta->falha = new FalhaNaMeta(FalhaNaMeta::SEM_RESPOSTA, 'timeout');

        $mensagem = $this->enviar()->executar($this->colaboradorDe($this->tenant), $this->tenant, (int) $conversa->getId(), (int) $modelo->getId(), ['Ana', '20/12']);

        self::assertSame(SituacaoDaMensagem::Falha, $mensagem->getSituacao());
        self::assertSame(EnviarModeloDoWhatsappUseCase::SEM_CONFIRMACAO, $mensagem->getErroTexto());

        $this->meta->falha = new FalhaNaMeta(131000, 'Something went wrong', 502);
        $outra = $this->enviar()->executar($this->colaboradorDe($this->tenant), $this->tenant, (int) $conversa->getId(), (int) $modelo->getId(), ['Ana', '20/12']);
        self::assertSame(EnviarModeloDoWhatsappUseCase::SEM_CONFIRMACAO, $outra->getErroTexto(), 'erro 5xx também pode ter saído');
    }

    #[TestDox('Modelo que falhou na Meta não ocupa vaga na cota do dia')]
    public function testFalhaNaoOcupaACota(): void
    {
        $this->conexao->atualizarDaMeta('Escritório', 'GREEN', 1, false);
        $modelo = $this->modelo(SituacaoDoModelo::Aprovado);
        $usuario = $this->colaboradorDe($this->tenant);
        $this->meta->falha = new FalhaNaMeta(131026, 'undeliverable', 400);
        $this->enviar()->executar($usuario, $this->tenant, (int) $this->conversa('-3 days', '5561999990001')->getId(), (int) $modelo->getId(), ['Ana', '20/12']);
        $this->meta->falha = null;

        $mensagem = $this->enviar()->executar($usuario, $this->tenant, (int) $this->conversa('-3 days', '5561999990002')->getId(), (int) $modelo->getId(), ['Bia', '21/12']);

        self::assertSame(SituacaoDaMensagem::Enviada, $mensagem->getSituacao());
    }

    #[TestDox('Conversa de outro escritório não é bloqueada nem desbloqueada')]
    public function testBloqueioDeOutroEscritorio(): void
    {
        $conversa = $this->conversa('-1 hour');
        [$outro] = $this->escritorioConectado('PN-OUTRO', 'WABA-OUTRO');
        $primarioDoOutro = $this->primarioDe($outro);

        foreach (['bloquear', 'desbloquear'] as $acao) {
            try {
                $this->bloqueio()->{$acao}($primarioDoOutro, $outro, (int) $conversa->getId());
                self::fail('Deveria recusar: ' . $acao);
            } catch (PedidoRecusadoNoWhatsapp) {
            }
        }
        self::assertSame([], $this->meta->chamadas);
        self::assertFalse($conversa->getContato()->estaBloqueado());
    }

    #[TestDox('A Meta aceitou e a gravação falhou: o erro sobe, mas o wamid e a situação enviada ficam no banco')]
    public function testMetaAceitouEAGravacaoFalhou(): void
    {
        $conversa = $this->conversa('-1 hour');
        $modelo = $this->modelo(SituacaoDoModelo::Aprovado);
        // Um modelo repetido (mesmo nome e idioma) faz o flush da conclusão bater no índice único.
        $this->meta->depoisDeEnviarModelo = fn () => $this->em->persist(ModeloDoWhatsapp::daMeta($this->tenant, '9999', 'lembrete_audiencia', 'pt_BR', CategoriaDoModelo::Utilidade, SituacaoDoModelo::Aprovado, self::CORPO, [], $this->relogio->now()));
        $ids = $this->em->getConnection()->fetchFirstColumn('SELECT id FROM whatsapp_mensagem WHERE conversa_id = ?', [$conversa->getId()]);
        self::assertSame([], $ids);

        try {
            $this->enviar()->executar($this->colaboradorDe($this->tenant), $this->tenant, (int) $conversa->getId(), (int) $modelo->getId(), ['Ana', '20/12']);
            self::fail('A falha da gravação tem de subir.');
        } catch (UniqueConstraintViolationException) {
        }

        $linha = $this->em->getConnection()->fetchAssociative('SELECT wamid, situacao FROM whatsapp_mensagem WHERE conversa_id = ?', [$conversa->getId()]);
        self::assertSame(['wamid' => 'wamid.falso.1', 'situacao' => 'enviada'], $linha);
    }

    private function assertRecusado(MotivoDaRecusaDoEnvio $motivo, callable $envio): void
    {
        try {
            $envio();
            self::fail('Deveria recusar: ' . $motivo->name);
        } catch (EnvioRecusado $e) {
            self::assertSame($motivo, $e->motivo);
        }
    }

    private function conversa(string $ultimaDoCliente, ?string $telefone = '5561999990000', ?string $bsuid = null): ConversaDoWhatsapp
    {
        $agora = $this->relogio->now();
        $contato = new ContatoDoWhatsapp($this->tenant, null !== $telefone ? TelefoneE164::deDigitos($telefone) : null, $bsuid, $agora);
        $conversa = new ConversaDoWhatsapp($this->tenant, $contato);
        $conversa->receberDoCliente($agora->modify($ultimaDoCliente), 'Oi');
        $this->em->persist($contato);
        $this->em->persist($conversa);
        $this->em->flush();

        return $conversa;
    }

    private function modelo(SituacaoDoModelo $situacao): ModeloDoWhatsapp
    {
        $modelo = ModeloDoWhatsapp::daMeta($this->tenant, '777' . random_int(1000, 9999), 'lembrete_audiencia', 'pt_BR', CategoriaDoModelo::Utilidade, $situacao, self::CORPO, [], $this->relogio->now());
        $this->em->persist($modelo);
        $this->em->flush();

        return $modelo;
    }

    private function evento(string $acao): ?EventoDaTrilhaDoWhatsapp
    {
        return $this->em->getRepository(EventoDaTrilhaDoWhatsapp::class)->findOneBy(['acao' => $acao, 'tenant' => $this->tenant], ['id' => 'DESC']);
    }

    private function guarda(): GuardaDeEnvioDoWhatsapp
    {
        $c = static::getContainer();

        return new GuardaDeEnvioDoWhatsapp($c->get(MensagemDoWhatsappRepository::class), $c->get(ConexaoWhatsappRepository::class), $this->relogio);
    }

    /** @param (\Closure(): void)|null $aoLer roda uma vez, quando o UseCase lê a conexão (simula o que acontece entre a guarda e a trava) */
    private function conexaoAtiva(?\Closure $aoLer = null): ConexaoAtivaDoWhatsapp
    {
        $repositorio = static::getContainer()->get(ConexaoWhatsappRepository::class);
        if (null !== $aoLer) {
            $repositorio = new class(static::getContainer()->get('doctrine'), $aoLer) extends ConexaoWhatsappRepository {
                public function __construct(ManagerRegistry $registry, private ?\Closure $aoLer)
                {
                    parent::__construct($registry);
                }

                public function doEscritorio(Tenant $tenant): ?ConexaoWhatsapp
                {
                    $aoLer = $this->aoLer;
                    $this->aoLer = null;
                    if (null !== $aoLer) {
                        $aoLer();
                    }

                    return parent::doEscritorio($tenant);
                }
            };
        }

        return new ConexaoAtivaDoWhatsapp($repositorio, self::cofreDeTeste());
    }

    private function trilha(): TrilhaDoWhatsapp
    {
        return static::getContainer()->get(TrilhaDoWhatsapp::class);
    }

    private function enviar(?ConexaoAtivaDoWhatsapp $conexao = null): EnviarModeloDoWhatsappUseCase
    {
        $c = static::getContainer();

        return new EnviarModeloDoWhatsappUseCase($this->em, $c->get(ConversaDoWhatsappRepository::class), $c->get(ModeloDoWhatsappRepository::class), $conexao ?? $this->conexaoAtiva(), $this->meta, $this->guarda(), $this->trilha(), $this->relogio);
    }

    private function bloqueio(): BloquearContatoDoWhatsappUseCase
    {
        $c = static::getContainer();
        $primario = new PrimarioDoWhatsapp($c->get(UserTenantRepository::class), $c->get(RegraDosPrimarios::class));

        return new BloquearContatoDoWhatsappUseCase($this->em, $c->get(ConversaDoWhatsappRepository::class), $this->conexaoAtiva(), $this->meta, $this->guarda(), $primario, $this->trilha(), $this->relogio);
    }

    private function descadastro(): RegistrarDescadastroDoWhatsappUseCase
    {
        return new RegistrarDescadastroDoWhatsappUseCase($this->em, static::getContainer()->get(ConversaDoWhatsappRepository::class), new RegistroDeConsentimento($this->em, $this->trilha(), $this->relogio));
    }
}
