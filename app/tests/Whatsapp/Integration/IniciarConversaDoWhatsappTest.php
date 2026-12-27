<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Entity\Tenant\Tenant;
use App\Shared\Telefone\TelefoneE164;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Tests\Whatsapp\Apoio\PessoasDoEscritorio;
use App\Tests\Whatsapp\Falso\ClienteDaMetaFalso;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\EventoDaTrilhaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Entity\ModeloDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\CategoriaDoModelo;
use App\Whatsapp\Enum\MotivoDaRecusaDoEnvio;
use App\Whatsapp\Enum\SituacaoDoModelo;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Exception\ConversaCriadaSemEnvio;
use App\Whatsapp\Exception\ConversaJaExisteNoWhatsapp;
use App\Whatsapp\Exception\EnvioRecusado;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Repository\ContatoDoWhatsappRepository;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Repository\ModeloDoWhatsappRepository;
use App\Whatsapp\Service\ConexaoAtivaDoWhatsapp;
use App\Whatsapp\Service\GuardaDeEnvioDoWhatsapp;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\TelefoneDaNovaConversa;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use App\Whatsapp\UseCase\EnviarModeloDoWhatsappUseCase;
use App\Whatsapp\UseCase\IniciarConversaDoWhatsappUseCase;
use App\Whatsapp\UseCase\ProcurarConversaPorTelefoneUseCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * A "Nova conversa" da central (PR 2.5c) com o banco de verdade e a Meta falsa: procurar pelo telefone, criar contato e
 * conversa com o responsável e mandar o modelo aprovado, e as recusas que não deixam nada para trás.
 */
#[CoversClass(IniciarConversaDoWhatsappUseCase::class)]
#[CoversClass(ProcurarConversaPorTelefoneUseCase::class)]
#[CoversClass(TelefoneDaNovaConversa::class)]
#[CoversClass(ContatoDoWhatsapp::class)]
final class IniciarConversaDoWhatsappTest extends KernelTestCase
{
    use CenarioDoWhatsapp;
    use PessoasDoEscritorio;

    private const AGORA = '2026-12-18 10:00:00';
    private const CORPO = 'Olá, {{1}}. Sua audiência é em {{2}}.';
    private const TELEFONE = '+55 61 99999-8888';
    private const DIGITOS = '5561999998888';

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
        [$this->tenant, $this->conexao] = $this->escritorioConectado('PN-NOVA', 'WABA-NOVA');
    }

    #[TestDox('Telefone novo: cria contato e conversa com quem iniciou como responsável, manda o modelo e registra na trilha')]
    public function testCriaEEnvia(): void
    {
        $usuario = $this->colaboradorDe($this->tenant);
        $modelo = $this->modelo(SituacaoDoModelo::Aprovado);

        $r = $this->iniciar()->executar($usuario, $this->tenant, '  Ana Souza ', self::TELEFONE, (int) $modelo->getId(), ['Ana', '20/12']);

        $conversa = $this->em->getRepository(ConversaDoWhatsapp::class)->find($r['conversaId']);
        self::assertNotNull($conversa);
        self::assertSame($usuario->getId(), $conversa->getResponsavel()?->getId());
        self::assertSame('Ana Souza', $conversa->getContato()->getNome());
        self::assertSame(self::DIGITOS, $conversa->getContato()->getTelefoneE164());
        $mensagem = $this->em->getRepository(MensagemDoWhatsapp::class)->find($r['mensagemId']);
        self::assertSame(TipoDeMensagem::Modelo, $mensagem?->getTipo());
        self::assertSame('Olá, Ana. Sua audiência é em 20/12.', $mensagem->getTexto());
        self::assertSame([['destino' => self::DIGITOS, 'nome' => 'lembrete_audiencia', 'idioma' => 'pt_BR', 'valores' => ['Ana', '20/12']]], $this->meta->modelosEnviados);
        $evento = $this->evento('conversa_iniciada');
        self::assertSame(CategoriaDaTrilha::Geral, $evento?->getCategoria());
        self::assertSame($conversa->getId(), $evento->getConversaRef());
        self::assertSame($conversa->getContato()->getId(), $evento->getDados()['contato_id'] ?? null);
    }

    #[TestDox('Contato que já existe sem conversa é reaproveitado, e o nome que ele já tinha não é trocado')]
    public function testReaproveitaContatoSemSobrescreverONome(): void
    {
        $contato = new ContatoDoWhatsapp($this->tenant, TelefoneE164::deDigitos(self::DIGITOS), null, $this->relogio->now());
        $contato->nomearSeSemNome('Nome do escritório');
        $this->em->persist($contato);
        $this->em->flush();
        $modelo = $this->modelo(SituacaoDoModelo::Aprovado);

        $r = $this->iniciar()->executar($this->colaboradorDe($this->tenant), $this->tenant, 'Outro nome', self::TELEFONE, (int) $modelo->getId(), ['Ana', '20/12']);

        $conversa = $this->em->getRepository(ConversaDoWhatsapp::class)->find($r['conversaId']);
        self::assertSame($contato->getId(), $conversa?->getContato()->getId());
        self::assertSame('Nome do escritório', $contato->getNome());
        self::assertSame(1, $this->em->getRepository(ContatoDoWhatsapp::class)->count(['tenant' => $this->tenant]));
    }

    #[TestDox('Contato sem nome ganha o nome digitado')]
    public function testContatoSemNomeGanhaONome(): void
    {
        $contato = new ContatoDoWhatsapp($this->tenant, TelefoneE164::deDigitos(self::DIGITOS), null, $this->relogio->now());
        $this->em->persist($contato);
        $this->em->flush();
        $modelo = $this->modelo(SituacaoDoModelo::Aprovado);

        $this->iniciar()->executar($this->colaboradorDe($this->tenant), $this->tenant, 'Bia', self::TELEFONE, (int) $modelo->getId(), ['Bia', '20/12']);

        self::assertSame('Bia', $contato->getNome());
    }

    #[TestDox('Já existe conversa com o telefone: recusa com o id (quem vê) e não cria nem envia nada')]
    public function testJaExisteVisivel(): void
    {
        $usuario = $this->colaboradorDe($this->tenant);
        $existente = $this->conversaExistente();
        $modelo = $this->modelo(SituacaoDoModelo::Aprovado);

        try {
            $this->iniciar()->executar($usuario, $this->tenant, 'Ana', self::TELEFONE, (int) $modelo->getId(), ['Ana', '20/12']);
            self::fail('Deveria recusar.');
        } catch (ConversaJaExisteNoWhatsapp $e) {
            self::assertSame($existente->getId(), $e->conversaId);
        }
        $this->assertNadaCriadoNemEnviado(1);
    }

    #[TestDox('Já existe conversa que a pessoa não vê: recusa sem o id')]
    public function testJaExisteInvisivel(): void
    {
        $existente = $this->conversaExistente();
        $existente->assumirSeLivre($this->colaboradorDe($this->tenant), $this->relogio->now());
        $this->em->flush();
        $modelo = $this->modelo(SituacaoDoModelo::Aprovado);

        try {
            $this->iniciar()->executar($this->colaboradorDe($this->tenant), $this->tenant, 'Ana', self::TELEFONE, (int) $modelo->getId(), ['Ana', '20/12']);
            self::fail('Deveria recusar.');
        } catch (ConversaJaExisteNoWhatsapp $e) {
            self::assertNull($e->conversaId);
        }
        $this->assertNadaCriadoNemEnviado(1);
    }

    /** @return iterable<string, array{string, string}> */
    public static function dadosInvalidos(): iterable
    {
        yield 'nome vazio' => ['   ', self::TELEFONE];
        yield 'nome longo demais' => [str_repeat('a', 121), self::TELEFONE];
        yield 'telefone sem DDD' => ['Ana', '99999-8888'];
        yield 'telefone vazio' => ['Ana', ''];
        yield 'telefone com letras' => ['Ana', 'abc'];
    }

    #[DataProvider('dadosInvalidos')]
    #[TestDox('Nome ou telefone inválido: recusa antes de criar qualquer coisa')]
    public function testDadosInvalidos(string $nome, string $telefone): void
    {
        $modelo = $this->modelo(SituacaoDoModelo::Aprovado);

        $this->expectException(PedidoRecusadoNoWhatsapp::class);
        try {
            $this->iniciar()->executar($this->colaboradorDe($this->tenant), $this->tenant, $nome, $telefone, (int) $modelo->getId(), ['Ana', '20/12']);
        } finally {
            $this->assertNadaCriadoNemEnviado(0);
        }
    }

    #[TestDox('Modelo de outro escritório (ou que não existe): recusa sem criar contato nem conversa')]
    public function testModeloDeOutroEscritorio(): void
    {
        [$outro] = $this->escritorioConectado('PN-OUTRO', 'WABA-OUTRO');
        $modeloDoOutro = ModeloDoWhatsapp::daMeta($outro, '8001', 'do_outro', 'pt_BR', CategoriaDoModelo::Utilidade, SituacaoDoModelo::Aprovado, self::CORPO, [], $this->relogio->now());
        $this->em->persist($modeloDoOutro);
        $this->em->flush();

        foreach ([(int) $modeloDoOutro->getId(), 999999999] as $modeloId) {
            try {
                $this->iniciar()->executar($this->colaboradorDe($this->tenant), $this->tenant, 'Ana', self::TELEFONE, $modeloId, ['Ana', '20/12']);
                self::fail('Deveria recusar.');
            } catch (PedidoRecusadoNoWhatsapp $e) {
                self::assertSame('Modelo não encontrado.', $e->getMessage());
            }
        }
        $this->assertNadaCriadoNemEnviado(0);
    }

    #[TestDox('Corrida: o contato do mesmo telefone nasce no meio do caminho, o índice único recusa e vira "já existe", sem enviar')]
    public function testCorridaDoContato(): void
    {
        $modelo = $this->modelo(SituacaoDoModelo::Aprovado);
        $conexaoDoBanco = $this->em->getConnection();
        $tenantId = (int) $this->tenant->getId();
        $contatos = new class (static::getContainer()->get(ManagerRegistry::class), $conexaoDoBanco, $tenantId) extends ContatoDoWhatsappRepository {
            public function __construct(ManagerRegistry $registry, private readonly Connection $banco, private readonly int $tenantId)
            {
                parent::__construct($registry);
            }

            public function doEscritorio(Tenant $tenant, ?string $telefoneE164, ?string $bsuid): ?ContatoDoWhatsapp
            {
                $achado = parent::doEscritorio($tenant, $telefoneE164, $bsuid);
                $this->banco->executeStatement(
                    "INSERT INTO whatsapp_contato (tenant_id, telefone_e164, consentimento, criado_em) VALUES (?, ?, 'sem', NOW())",
                    [$this->tenantId, $telefoneE164],
                );

                return $achado;
            }
        };

        try {
            $this->iniciar($contatos)->executar($this->colaboradorDe($this->tenant), $this->tenant, 'Ana', self::TELEFONE, (int) $modelo->getId(), ['Ana', '20/12']);
            self::fail('Deveria recusar.');
        } catch (ConversaJaExisteNoWhatsapp $e) {
            self::assertNull($e->conversaId);
        }
        self::assertSame([], $this->meta->chamadas);
        self::assertSame(0, (int) $conexaoDoBanco->fetchOne('SELECT COUNT(*) FROM whatsapp_conversa WHERE tenant_id = ?', [$tenantId]));
    }

    #[TestDox('Cota de destinatários esgotada: a conversa criada fica, com o responsável, e o erro carrega o id para a tela abri-la')]
    public function testRecusaDoEnvioMantemAConversa(): void
    {
        $this->conexao->atualizarDaMeta('Escritório', 'GREEN', 0, false);
        $usuario = $this->colaboradorDe($this->tenant);
        $modelo = $this->modelo(SituacaoDoModelo::Aprovado);

        try {
            $this->iniciar()->executar($usuario, $this->tenant, 'Ana', self::TELEFONE, (int) $modelo->getId(), ['Ana', '20/12']);
            self::fail('Deveria recusar.');
        } catch (ConversaCriadaSemEnvio $e) {
            $conversa = $this->em->getRepository(ConversaDoWhatsapp::class)->find($e->conversaId);
            self::assertSame($usuario->getId(), $conversa?->getResponsavel()?->getId());
            self::assertInstanceOf(EnvioRecusado::class, $e->getPrevious());
            self::assertSame(MotivoDaRecusaDoEnvio::CotaEsgotada->texto(), $e->getMessage());
        }
        self::assertSame([], $this->meta->chamadas);
    }

    #[TestDox('Modelo não aprovado, valores que não fecham ou contato bloqueado: recusa antes, sem criar contato nem conversa')]
    public function testRecusasDoModeloAntesDeCriar(): void
    {
        $usuario = $this->colaboradorDe($this->tenant);
        $pendente = $this->modelo(SituacaoDoModelo::Pendente);
        $aprovado = $this->modelo(SituacaoDoModelo::Aprovado, 'lembrete_aprovado');
        $casos = [
            'pendente' => [(int) $pendente->getId(), ['Ana', '20/12'], EnvioRecusado::class],
            'falta valor' => [(int) $aprovado->getId(), ['Ana'], PedidoRecusadoNoWhatsapp::class],
            'valor vazio' => [(int) $aprovado->getId(), ['Ana', '  '], PedidoRecusadoNoWhatsapp::class],
            'valor a mais' => [(int) $aprovado->getId(), ['Ana', '20/12', 'x'], PedidoRecusadoNoWhatsapp::class],
        ];
        foreach ($casos as $nome => [$modeloId, $valores, $esperada]) {
            try {
                $this->iniciar()->executar($usuario, $this->tenant, 'Ana', self::TELEFONE, $modeloId, $valores);
                self::fail($nome . ': deveria recusar.');
            } catch (EnvioRecusado|PedidoRecusadoNoWhatsapp $e) {
                self::assertInstanceOf($esperada, $e, $nome);
            }
        }
        $this->assertNadaCriadoNemEnviado(0);

        $bloqueado = new ContatoDoWhatsapp($this->tenant, TelefoneE164::deDigitos(self::DIGITOS), null, $this->relogio->now());
        $bloqueado->bloquear($usuario, $this->relogio->now());
        $this->em->persist($bloqueado);
        $this->em->flush();
        try {
            $this->iniciar()->executar($usuario, $this->tenant, 'Ana', self::TELEFONE, (int) $aprovado->getId(), ['Ana', '20/12']);
            self::fail('contato bloqueado: deveria recusar.');
        } catch (EnvioRecusado $e) {
            self::assertSame(MotivoDaRecusaDoEnvio::Bloqueado->texto(), $e->getMessage());
        }
        self::assertSame(0, $this->em->getRepository(ConversaDoWhatsapp::class)->count(['tenant' => $this->tenant]));
    }

    #[TestDox('Valor do modelo acima de 1.024 caracteres ou número desconectado: recusa antes, sem criar contato nem conversa')]
    public function testValorLongoEConexaoAntesDeCriar(): void
    {
        $usuario = $this->colaboradorDe($this->tenant);
        $modelo = $this->modelo(SituacaoDoModelo::Aprovado);

        try {
            $this->iniciar()->executar($usuario, $this->tenant, 'Ana', self::TELEFONE, (int) $modelo->getId(), ['Ana', str_repeat('a', 1025)]);
            self::fail('valor longo: deveria recusar.');
        } catch (PedidoRecusadoNoWhatsapp $e) {
            self::assertSame('Cada campo do modelo tem de 1 a 1024 caracteres.', $e->getMessage());
        }

        $this->conexao->desconectar(null);
        $this->em->flush();
        try {
            $this->iniciar()->executar($usuario, $this->tenant, 'Ana', self::TELEFONE, (int) $modelo->getId(), ['Ana', '20/12']);
            self::fail('desconectado: deveria recusar.');
        } catch (PedidoRecusadoNoWhatsapp $e) {
            self::assertInstanceOf(\RuntimeException::class, $e->getPrevious());
        }
        $this->assertNadaCriadoNemEnviado(0);
    }

    #[TestDox('Procurar: conversa que a pessoa vê devolve o id; telefone escrito de outro jeito acha a mesma')]
    public function testProcurarVisivel(): void
    {
        $existente = $this->conversaExistente();

        foreach ([self::TELEFONE, '(61) 99999-8888', '61999998888'] as $digitado) {
            $r = $this->procurar()->executar($this->colaboradorDe($this->tenant), $this->tenant, $digitado);
            self::assertSame(['conversaId' => $existente->getId(), 'visivel' => true, 'existe' => true], $r);
        }
    }

    #[TestDox('Procurar: conversa de outra pessoa existe mas não vaza o id; o primário vê')]
    public function testProcurarInvisivel(): void
    {
        $existente = $this->conversaExistente();
        $existente->assumirSeLivre($this->colaboradorDe($this->tenant), $this->relogio->now());
        $this->em->flush();

        $r = $this->procurar()->executar($this->colaboradorDe($this->tenant), $this->tenant, self::TELEFONE);
        self::assertSame(['conversaId' => null, 'visivel' => false, 'existe' => true], $r);
        self::assertStringNotContainsString((string) $existente->getId(), (string) json_encode($r));

        $primario = $this->procurar()->executar($this->primarioDe($this->tenant), $this->tenant, self::TELEFONE);
        self::assertSame($existente->getId(), $primario['conversaId']);
    }

    #[TestDox('Procurar: sem conversa, contato sem conversa e conversa de outro escritório dão "não existe"; telefone ruim é recusado')]
    public function testProcurarInexistente(): void
    {
        $usuario = $this->colaboradorDe($this->tenant);
        self::assertSame(['conversaId' => null, 'visivel' => false, 'existe' => false], $this->procurar()->executar($usuario, $this->tenant, self::TELEFONE));

        $contato = new ContatoDoWhatsapp($this->tenant, TelefoneE164::deDigitos(self::DIGITOS), null, $this->relogio->now());
        $this->em->persist($contato);
        $this->em->flush();
        self::assertFalse($this->procurar()->executar($usuario, $this->tenant, self::TELEFONE)['existe']);

        [$outro] = $this->escritorioConectado('PN-OUTRO', 'WABA-OUTRO');
        $contatoDoOutro = new ContatoDoWhatsapp($outro, TelefoneE164::deDigitos('5561988887777'), null, $this->relogio->now());
        $this->em->persist($contatoDoOutro);
        $this->em->persist(new ConversaDoWhatsapp($outro, $contatoDoOutro));
        $this->em->flush();
        self::assertFalse($this->procurar()->executar($usuario, $this->tenant, '+55 61 98888-7777')['existe']);

        $this->expectExceptionMessage(TelefoneDaNovaConversa::INVALIDO);
        $this->procurar()->executar($usuario, $this->tenant, '123');
    }

    private function assertNadaCriadoNemEnviado(int $conversasEsperadas): void
    {
        self::assertSame([], $this->meta->chamadas);
        self::assertSame($conversasEsperadas, $this->em->getRepository(ConversaDoWhatsapp::class)->count(['tenant' => $this->tenant]));
        self::assertSame($conversasEsperadas, $this->em->getRepository(ContatoDoWhatsapp::class)->count(['tenant' => $this->tenant]));
        self::assertSame(0, $this->em->getRepository(MensagemDoWhatsapp::class)->count([]));
    }

    private function conversaExistente(): ConversaDoWhatsapp
    {
        $contato = new ContatoDoWhatsapp($this->tenant, TelefoneE164::deDigitos(self::DIGITOS), null, $this->relogio->now());
        $conversa = new ConversaDoWhatsapp($this->tenant, $contato);
        $conversa->receberDoCliente($this->relogio->now()->modify('-1 hour'), 'Oi');
        $this->em->persist($contato);
        $this->em->persist($conversa);
        $this->em->flush();

        return $conversa;
    }

    private function modelo(SituacaoDoModelo $situacao, string $nome = 'lembrete_audiencia'): ModeloDoWhatsapp
    {
        $modelo = ModeloDoWhatsapp::daMeta($this->tenant, '777' . random_int(1000, 9999), $nome, 'pt_BR', CategoriaDoModelo::Utilidade, $situacao, self::CORPO, [], $this->relogio->now());
        $this->em->persist($modelo);
        $this->em->flush();

        return $modelo;
    }

    private function evento(string $acao): ?EventoDaTrilhaDoWhatsapp
    {
        return $this->em->getRepository(EventoDaTrilhaDoWhatsapp::class)->findOneBy(['acao' => $acao, 'tenant' => $this->tenant], ['id' => 'DESC']);
    }

    private function procurar(): ProcurarConversaPorTelefoneUseCase
    {
        $c = static::getContainer();

        return new ProcurarConversaPorTelefoneUseCase($c->get(TelefoneDaNovaConversa::class), $c->get(ContatoDoWhatsappRepository::class), $c->get(ConversaDoWhatsappRepository::class), $c->get(VisibilidadeDasConversas::class));
    }

    private function iniciar(?ContatoDoWhatsappRepository $contatos = null): IniciarConversaDoWhatsappUseCase
    {
        $c = static::getContainer();
        $trilha = $c->get(TrilhaDoWhatsapp::class);
        $guarda = new GuardaDeEnvioDoWhatsapp($c->get(MensagemDoWhatsappRepository::class), $c->get(ConexaoWhatsappRepository::class), $this->relogio);
        $conexaoAtiva = new ConexaoAtivaDoWhatsapp($c->get(ConexaoWhatsappRepository::class), self::cofreDeTeste());
        $envio = new EnviarModeloDoWhatsappUseCase($this->em, $c->get(ConversaDoWhatsappRepository::class), $c->get(ModeloDoWhatsappRepository::class), $conexaoAtiva, $this->meta, $guarda, $trilha, $this->relogio);

        return new IniciarConversaDoWhatsappUseCase(
            $this->em,
            $c->get(TelefoneDaNovaConversa::class),
            $contatos ?? $c->get(ContatoDoWhatsappRepository::class),
            $c->get(ConversaDoWhatsappRepository::class),
            $c->get(ModeloDoWhatsappRepository::class),
            $c->get(VisibilidadeDasConversas::class),
            $envio,
            $conexaoAtiva,
            $trilha,
            $c->get(PapelNaTrilha::class),
            $this->relogio,
        );
    }
}
