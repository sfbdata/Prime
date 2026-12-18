<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Repository\UserTenantRepository;
use App\Shared\Telefone\NormalizadorDeTelefone;
use App\Shared\Telefone\TelefoneE164;
use App\Tenant\Service\RegraDosPrimarios;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Tests\Whatsapp\Apoio\PessoasDoEscritorio;
use App\Tests\Whatsapp\Falso\BarramentoFalso;
use App\Tests\Whatsapp\Falso\ClienteDaMetaFalso;
use App\Whatsapp\DTO\CampanhaInput;
use App\Whatsapp\Entity\CampanhaDoWhatsapp;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\DestinoDaCampanha;
use App\Whatsapp\Entity\EventoDaTrilhaDoWhatsapp;
use App\Whatsapp\Entity\ModeloDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDoModelo;
use App\Whatsapp\Enum\DiasDeAtendimento;
use App\Whatsapp\Enum\MotivoForaDoEnvio;
use App\Whatsapp\Enum\SituacaoDaCampanha;
use App\Whatsapp\Enum\SituacaoDaMensagem;
use App\Whatsapp\Enum\SituacaoDoDestino;
use App\Whatsapp\Enum\SituacaoDoModelo;
use App\Whatsapp\Enum\TipoDeConsentimento;
use App\Whatsapp\Envio\FilaDaCampanha;
use App\Whatsapp\Envio\PublicoDoEnvio;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Exception\SoOPrimarioConectaOWhatsappException;
use App\Whatsapp\Message\EnviarDestinoDaCampanha;
use App\Whatsapp\Message\IniciarCampanhaDoWhatsapp;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Repository\CampanhaDoWhatsappRepository;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Repository\DestinoDaCampanhaRepository;
use App\Whatsapp\Repository\EventoDaTrilhaDoWhatsappRepository;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Repository\ModeloDoWhatsappRepository;
use App\Whatsapp\Service\ConexaoAtivaDoWhatsapp;
use App\Whatsapp\Service\GuardaDeEnvioDoWhatsapp;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\UseCase\ConsultarCampanhaDoWhatsappUseCase;
use App\Whatsapp\UseCase\ControlarCampanhaDoWhatsappUseCase;
use App\Whatsapp\UseCase\CriarCampanhaDoWhatsappUseCase;
use App\Whatsapp\UseCase\EnviarDestinoDaCampanhaUseCase;
use App\Whatsapp\UseCase\EnviarModeloDoWhatsappUseCase;
use App\Whatsapp\UseCase\EnviarTesteDoModeloDoWhatsappUseCase;
use App\Whatsapp\UseCase\IniciarCampanhaDoWhatsappUseCase;
use App\Whatsapp\UseCase\PreverEnvioDoWhatsappUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * O envio em massa (PR 3.1) com o banco de verdade, a Meta falsa e a fila guardada num barramento falso: quem entra e
 * quem fica fora, o ritmo, o agendamento, a cota, pausar, retomar, cancelar e o envio de teste.
 */
#[CoversClass(CriarCampanhaDoWhatsappUseCase::class)]
#[CoversClass(EnviarDestinoDaCampanhaUseCase::class)]
#[CoversClass(IniciarCampanhaDoWhatsappUseCase::class)]
#[CoversClass(ControlarCampanhaDoWhatsappUseCase::class)]
#[CoversClass(PreverEnvioDoWhatsappUseCase::class)]
#[CoversClass(ConsultarCampanhaDoWhatsappUseCase::class)]
#[CoversClass(EnviarTesteDoModeloDoWhatsappUseCase::class)]
#[CoversClass(FilaDaCampanha::class)]
#[CoversClass(PublicoDoEnvio::class)]
final class EnvioEmMassaTest extends KernelTestCase
{
    use CenarioDoWhatsapp;
    use PessoasDoEscritorio;

    /** Uma quinta-feira, 10h em Brasília (o fuso do sistema: as colunas de data não guardam fuso). */
    private const AGORA = '2026-12-17 10:00:00 America/Sao_Paulo';
    private const CORPO = 'Olá, {{1}}. Temos novidades no {{2}}.';

    private EntityManagerInterface $em;
    private ClienteDaMetaFalso $meta;
    private BarramentoFalso $fila;
    private MockClock $relogio;
    private Tenant $tenant;
    private ConexaoWhatsapp $conexao;
    private User $primario;
    private int $modelos = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->meta = new ClienteDaMetaFalso();
        $this->fila = new BarramentoFalso();
        $this->relogio = new MockClock(new \DateTimeImmutable(self::AGORA));
        [$this->tenant, $this->conexao] = $this->escritorioConectado('PN-MASSA', 'WABA-MASSA');
        $this->primario = $this->primarioDe($this->tenant);
    }

    #[TestDox('Criar: cada contato vira destino; elegíveis na fila com o ritmo, os outros fora com o motivo, e consentimento não tira ninguém')]
    public function testCriarSeparaQuemEntraEQuemFicaFora(): void
    {
        $ana = $this->contato('5561999990001', 'Ana');
        $bia = $this->contato('5561999990002', 'Bia');
        $this->contato('5561999990003', 'Caio')->mudarConsentimento(TipoDeConsentimento::Retirado);
        $this->contato('5561999990004', 'Davi')->bloquear(null, $this->relogio->now());
        $this->arquivar($this->contato('5561999990005', 'Eva'));
        $this->em->flush();

        $campanha = $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $this->modelo()->getId(), ['{nome}', 'escritório']));

        self::assertSame(SituacaoDaCampanha::Enviando, $campanha->getSituacao());
        self::assertSame(2, $campanha->getTotal());
        self::assertSame([SituacaoDoDestino::NaFila, SituacaoDoDestino::NaFila], array_map(fn (ContatoDoWhatsapp $c) => $this->destino($campanha, $c)->getSituacao(), [$ana, $bia]));
        $fora = $this->em->getRepository(DestinoDaCampanha::class)->findBy(['campanha' => $campanha, 'situacao' => SituacaoDoDestino::Fora], ['id' => 'ASC']);
        self::assertSame([MotivoForaDoEnvio::Descadastrado, MotivoForaDoEnvio::Bloqueado, MotivoForaDoEnvio::ConversaArquivada], array_map(static fn (DestinoDaCampanha $d) => $d->getMotivoFora(), $fora));
        self::assertSame([0, FilaDaCampanha::RITMO_MS], array_column($this->fila->doTipo(EnviarDestinoDaCampanha::class), 'espera'));
        $evento = $this->evento('campanha_criada');
        self::assertNotNull($evento);
        self::assertSame(2, $evento->getDados()['total']);
    }

    #[TestDox('Criar: sem ninguém elegível, recusa com a frase do desenho e não grava nada')]
    public function testNinguemElegivel(): void
    {
        $this->contato('5561999990001', 'Ana')->bloquear(null, $this->relogio->now());
        $this->em->flush();

        $this->assertRecusado(CriarCampanhaDoWhatsappUseCase::NINGUEM_ELEGIVEL, fn () => $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $this->modelo()->getId(), ['Oi', 'mês'])));
        self::assertSame(0, $this->em->getRepository(CampanhaDoWhatsapp::class)->count(['tenant' => $this->tenant]));
        self::assertSame([], $this->fila->enviadas);
    }

    #[TestDox('Criar: só o primário, só modelo aprovado, cada campo preenchido, agendamento no futuro e uma fila por vez')]
    public function testRecusasDoCriar(): void
    {
        $this->contato('5561999990001', 'Ana');
        $modelo = $this->modelo();

        $this->assertRecusado('Só modelo aprovado pela Meta é enviado.', fn () => $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $this->modelo(SituacaoDoModelo::Pendente)->getId(), ['a', 'b'])));
        $this->assertRecusado('Preencha cada campo do modelo.', fn () => $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $modelo->getId(), ['a'])));
        $this->assertRecusado('Escolha uma data e hora no futuro para agendar.', fn () => $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $modelo->getId(), ['a', 'b'], $this->relogio->now()->modify('-1 minute'))));
        $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $modelo->getId(), ['a', 'b']));
        $this->assertRecusado(CriarCampanhaDoWhatsappUseCase::EM_ANDAMENTO, fn () => $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $modelo->getId(), ['a', 'b'])));

        $this->expectException(SoOPrimarioConectaOWhatsappException::class);
        $this->criar()->executar($this->colaboradorDe($this->tenant), $this->tenant, new CampanhaInput((int) $modelo->getId(), ['a', 'b']));
    }

    #[TestDox('Um envio por vez: com uma agendada, criar outra (agendada ou não) é recusado; cancelada, libera; com a fila andando, agendar também é recusado')]
    public function testUmEnvioPorVezComAgendada(): void
    {
        $this->contato('5561999990001', 'Ana');
        $modelo = $this->modelo();
        $daqui = fn (string $quanto): \DateTimeImmutable => $this->relogio->now()->modify($quanto);
        $agendada = $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $modelo->getId(), ['Oi', 'mês'], $daqui('+1 day')));

        $this->assertRecusado(CriarCampanhaDoWhatsappUseCase::JA_AGENDADO, fn () => $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $modelo->getId(), ['Oi', 'mês'])));
        $this->assertRecusado(CriarCampanhaDoWhatsappUseCase::JA_AGENDADO, fn () => $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $modelo->getId(), ['Oi', 'mês'], $daqui('+2 days'))));
        self::assertSame($agendada, static::getContainer()->get(CampanhaDoWhatsappRepository::class)->pendenteDoEscritorio($this->tenant));

        $this->controlar()->cancelar($this->primario, $this->tenant, (int) $agendada->getId());
        $agora = $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $modelo->getId(), ['Oi', 'mês']));
        self::assertSame(SituacaoDaCampanha::Enviando, $agora->getSituacao());

        $this->assertRecusado(CriarCampanhaDoWhatsappUseCase::EM_ANDAMENTO, fn () => $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $modelo->getId(), ['Oi', 'mês'], $daqui('+1 day'))));
        self::assertSame(0, $this->em->getRepository(CampanhaDoWhatsapp::class)->count(['tenant' => $this->tenant, 'situacao' => SituacaoDaCampanha::Agendada]));
    }

    #[TestDox('Worker: o modelo sai com o nome de cada contato; a mensagem fica na conversa e o último da fila conclui a campanha')]
    public function testWorkerEnviaEConclui(): void
    {
        $ana = $this->contato('5561999990001', 'Ana');
        $bia = $this->contato('5561999990002', 'Bia');
        $this->em->flush();
        $campanha = $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $this->modelo()->getId(), ['{nome}', 'escritório']));

        $this->rodarAFila();

        self::assertSame(['Ana', 'Bia'], array_map(static fn (array $e): string => $e['valores'][0], $this->meta->modelosEnviados));
        $destino = $this->destino($campanha, $ana);
        self::assertSame(SituacaoDoDestino::Enviada, $destino->getSituacao());
        self::assertSame('Olá, Ana. Temos novidades no escritório.', $destino->getMensagem()?->getTexto());
        self::assertSame(SituacaoDaMensagem::Enviada, $this->destino($campanha, $bia)->getMensagem()?->getSituacao());
        self::assertSame(SituacaoDaCampanha::Concluida, $campanha->getSituacao());
        self::assertNotNull($this->evento('campanha_concluida'));
        $andamento = $this->consultar()->executar($this->primario, $this->tenant, (int) $campanha->getId());
        self::assertSame([2, 2, 2], [$andamento['feitos'], $andamento['total'], $andamento['numeros']['enviada']]);
    }

    #[TestDox('Worker: a mesma mensagem da fila duas vezes não manda duas vezes')]
    public function testWorkerNaoRepete(): void
    {
        $this->contato('5561999990001', 'Ana');
        $this->em->flush();
        $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $this->modelo()->getId(), ['Oi', 'mês']));
        $id = $this->fila->doTipo(EnviarDestinoDaCampanha::class)[0]['mensagem']->destinoId;

        $this->enviarDestino()->executar($id);
        $this->enviarDestino()->executar($id);

        self::assertCount(1, $this->meta->modelosEnviados);
    }

    #[TestDox('Worker: quem pediu descadastramento ou foi bloqueado depois de criada a campanha sai da lista sem ir à Meta')]
    public function testWorkerConfereDeNovo(): void
    {
        $ana = $this->contato('5561999990001', 'Ana');
        $bia = $this->contato('5561999990002', 'Bia');
        $this->em->flush();
        $campanha = $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $this->modelo()->getId(), ['Oi', 'mês']));
        $ana->mudarConsentimento(TipoDeConsentimento::Retirado);
        $bia->bloquear(null, $this->relogio->now());
        $this->em->flush();

        $this->rodarAFila();

        self::assertSame([], $this->meta->modelosEnviados);
        self::assertSame(MotivoForaDoEnvio::Descadastrado, $this->destino($campanha, $ana)->getMotivoFora());
        self::assertSame(MotivoForaDoEnvio::Bloqueado, $this->destino($campanha, $bia)->getMotivoFora());
        self::assertSame(SituacaoDaCampanha::Concluida, $campanha->getSituacao());
    }

    #[TestDox('Worker: a Meta recusou, o destino fica em falha com a frase simples; sem resposta, com a frase de conferir antes de reenviar')]
    public function testWorkerRegistraFalha(): void
    {
        $ana = $this->contato('5561999990001', 'Ana');
        $this->em->flush();
        $campanha = $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $this->modelo()->getId(), ['Oi', 'mês']));
        $this->meta->falha = new FalhaNaMeta(131026, 'Message undeliverable');

        $this->rodarAFila();

        $destino = $this->destino($campanha, $ana);
        self::assertSame(SituacaoDoDestino::Falha, $destino->getSituacao());
        self::assertSame((new FalhaNaMeta(131026, ''))->textoSimples(), $destino->getMensagem()?->getErroTexto());
        self::assertSame(SituacaoDaCampanha::Concluida, $campanha->getSituacao());
    }

    #[TestDox('Worker: com a cota de 24 horas cheia, o contato volta à fila depois da espera, sem gravar nada')]
    public function testWorkerEsperaACota(): void
    {
        $this->conexao->atualizarDaMeta('Escritório', 'GREEN', 0, false);
        $ana = $this->contato('5561999990001', 'Ana');
        $this->em->flush();
        $campanha = $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $this->modelo()->getId(), ['Oi', 'mês']));
        $id = $this->fila->doTipo(EnviarDestinoDaCampanha::class)[0]['mensagem']->destinoId;
        $this->fila->enviadas = [];

        $this->enviarDestino()->executar($id);

        self::assertSame([], $this->meta->modelosEnviados);
        self::assertSame(SituacaoDoDestino::NaFila, $this->destino($campanha, $ana)->getSituacao());
        self::assertSame([['id' => $id, 'espera' => FilaDaCampanha::ESPERA_DA_COTA_MS + 0 * FilaDaCampanha::RITMO_MS]], array_map(static fn (array $e): array => ['id' => $e['mensagem']->destinoId, 'espera' => $e['espera']], $this->fila->doTipo(EnviarDestinoDaCampanha::class)));
    }

    #[TestDox('Worker: o modelo deixou de estar aprovado, a campanha pausa e a trilha registra; ninguém mais sai')]
    public function testWorkerPausaSemModelo(): void
    {
        $this->contato('5561999990001', 'Ana');
        $this->em->flush();
        $modelo = $this->modelo();
        $campanha = $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $modelo->getId(), ['Oi', 'mês']));
        $modelo->mudarSituacao(SituacaoDoModelo::Pausado, null, $this->relogio->now());
        $this->em->flush();

        $this->rodarAFila();

        self::assertSame([], $this->meta->modelosEnviados);
        self::assertSame(SituacaoDaCampanha::Pausada, $campanha->getSituacao());
        self::assertSame('modelo_indisponivel', $this->evento('campanha_pausada')?->getDados()['motivo']);
    }

    #[TestDox('Worker: a conexão com a Meta expirou no meio da fila, o contato fica em falha e a campanha pausa em vez de queimar a fila')]
    public function testWorkerPausaComTokenInvalido(): void
    {
        $ana = $this->contato('5561999990001', 'Ana');
        $bia = $this->contato('5561999990002', 'Bia');
        $this->em->flush();
        $campanha = $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $this->modelo()->getId(), ['Oi', 'mês']));
        $this->meta->falha = new FalhaNaMeta(FalhaNaMeta::TOKEN_INVALIDO, 'Error validating access token');

        $this->rodarAFila();

        self::assertSame(SituacaoDoDestino::Falha, $this->destino($campanha, $ana)->getSituacao());
        self::assertSame(SituacaoDoDestino::NaFila, $this->destino($campanha, $bia)->getSituacao());
        self::assertSame(SituacaoDaCampanha::Pausada, $campanha->getSituacao());
        self::assertSame('meta_190', $this->evento('campanha_pausada')?->getDados()['motivo']);
    }

    #[TestDox('Worker: erro qualquer antes da resposta da Meta deixa a mensagem em falha com a frase de conferir, e o erro sobe')]
    public function testWorkerErroInesperado(): void
    {
        $ana = $this->contato('5561999990001', 'Ana');
        $this->em->flush();
        $campanha = $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $this->modelo()->getId(), ['Oi', 'mês']));
        $this->meta->depoisDeEnviarModelo = static fn () => throw new \RuntimeException('rede caiu');

        try {
            $this->rodarAFila();
            self::fail('O erro deveria subir.');
        } catch (\RuntimeException $e) {
            self::assertSame('rede caiu', $e->getMessage());
        }

        $destino = $this->destino($campanha, $ana);
        self::assertSame(SituacaoDoDestino::Falha, $destino->getSituacao());
        self::assertSame(EnviarModeloDoWhatsappUseCase::SEM_CONFIRMACAO, $destino->getMensagem()?->getErroTexto());
    }

    #[TestDox('Outro escritório não vê, pausa nem cancela a campanha; quem não é primário não usa a aba Envios')]
    public function testOutroEscritorioENaoPrimario(): void
    {
        $this->contato('5561999990001', 'Ana');
        $this->em->flush();
        $campanha = $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $this->modelo()->getId(), ['Oi', 'mês']));
        [$outro] = $this->escritorioConectado('PN-OUTRO', 'WABA-OUTRO');
        $primarioDoOutro = $this->primarioDe($outro);

        $this->assertRecusado('Envio não encontrado.', fn () => $this->controlar()->cancelar($primarioDoOutro, $outro, (int) $campanha->getId()));
        $this->assertRecusado('Envio não encontrado.', fn () => $this->consultar()->executar($primarioDoOutro, $outro, (int) $campanha->getId()));
        self::assertSame(SituacaoDaCampanha::Enviando, $campanha->getSituacao());

        $colaborador = $this->colaboradorDe($this->tenant);
        foreach ([
            fn () => $this->controlar()->pausar($colaborador, $this->tenant, (int) $campanha->getId()),
            fn () => $this->consultar()->executar($colaborador, $this->tenant, (int) $campanha->getId()),
            fn () => $this->prever()->executar($colaborador, $this->tenant),
            fn () => $this->teste()->executar($colaborador, $this->tenant, 1, ['a', 'b'], '61988887777'),
        ] as $acao) {
            try {
                $acao();
                self::fail('Só o primário.');
            } catch (SoOPrimarioConectaOWhatsappException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[TestDox('Pausar segura a fila; retomar põe de novo quem ficou, e o envio termina')]
    public function testPausarERetomar(): void
    {
        $this->contato('5561999990001', 'Ana');
        $this->contato('5561999990002', 'Bia');
        $this->em->flush();
        $campanha = $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $this->modelo()->getId(), ['Oi', 'mês']));

        $this->controlar()->pausar($this->primario, $this->tenant, (int) $campanha->getId());
        $this->rodarAFila();
        self::assertSame([], $this->meta->modelosEnviados);

        $this->controlar()->retomar($this->primario, $this->tenant, (int) $campanha->getId());
        $this->rodarAFila();

        self::assertCount(2, $this->meta->modelosEnviados);
        self::assertSame(SituacaoDaCampanha::Concluida, $campanha->getSituacao());
        self::assertNotNull($this->evento('campanha_retomada'));
    }

    #[TestDox('Cancelar: o que não saiu não sai mais, e cancelar de novo é recusado')]
    public function testCancelar(): void
    {
        $this->contato('5561999990001', 'Ana');
        $this->em->flush();
        $campanha = $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $this->modelo()->getId(), ['Oi', 'mês']));

        $this->controlar()->cancelar($this->primario, $this->tenant, (int) $campanha->getId());
        $this->rodarAFila();

        self::assertSame([], $this->meta->modelosEnviados);
        self::assertSame(SituacaoDaCampanha::Cancelada, $campanha->getSituacao());
        $this->assertRecusado('Este envio já terminou.', fn () => $this->controlar()->cancelar($this->primario, $this->tenant, (int) $campanha->getId()));
    }

    #[TestDox('Agendar: a mensagem de início espera até a hora; fora do horário de atendimento, até a próxima abertura')]
    public function testAgendarRespeitaOHorario(): void
    {
        $this->contato('5561999990001', 'Ana');
        $configuracao = new ConfiguracaoDoWhatsapp($this->tenant);
        $configuracao->definirHorario(DiasDeAtendimento::SegundaASexta, new \DateTimeImmutable('09:00'), new \DateTimeImmutable('18:00'), null);
        $this->em->persist($configuracao);
        $this->em->flush();
        $modelo = $this->modelo();

        // Quinta, 11h em Brasília: dentro do horário, espera 1 hora.
        $dentro = $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $modelo->getId(), ['Oi', 'mês'], new \DateTimeImmutable('2026-12-17 14:00:00 UTC')));
        self::assertSame(SituacaoDaCampanha::Agendada, $dentro->getSituacao());
        self::assertSame(3_600_000, $this->fila->doTipo(IniciarCampanhaDoWhatsapp::class)[0]['espera']);
        // Um envio por vez: o primeiro agendamento sai antes de marcar o outro.
        $this->controlar()->cancelar($this->primario, $this->tenant, (int) $dentro->getId());

        // Sexta, 20h em Brasília: fora do horário, vai para segunda às 9h.
        $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $modelo->getId(), ['Oi', 'mês'], new \DateTimeImmutable('2026-12-18 23:00:00 UTC')));
        $segunda = new \DateTimeImmutable('2026-12-21 12:00:00 UTC');
        self::assertSame(($segunda->getTimestamp() - $this->relogio->now()->getTimestamp()) * 1000, $this->fila->doTipo(IniciarCampanhaDoWhatsapp::class)[1]['espera']);
    }

    #[TestDox('Início do agendado: antes da hora volta a esperar; com outra campanha na fila espera 5 minutos; na hora, envia')]
    public function testIniciarAgendada(): void
    {
        $this->contato('5561999990001', 'Ana');
        $this->em->flush();
        $modelo = $this->modelo();
        $agendada = $this->criar()->executar($this->primario, $this->tenant, new CampanhaInput((int) $modelo->getId(), ['Oi', 'mês'], $this->relogio->now()->modify('+1 hour')));
        $this->fila->enviadas = [];

        $this->iniciar()->executar((int) $agendada->getId());
        self::assertSame(SituacaoDaCampanha::Agendada, $agendada->getSituacao());
        self::assertSame(3_600_000, $this->fila->doTipo(IniciarCampanhaDoWhatsapp::class)[0]['espera']);

        $this->relogio->modify('+1 hour');
        // Com a agendada pendente o criar recusa outra; a que segura a fila entra direto, como dado antigo.
        $outra = CampanhaDoWhatsapp::nova($this->tenant, $modelo, ['Oi', 'mês'], ['tipo' => CampanhaDoWhatsapp::PUBLICO_TODOS], $this->primario, $this->relogio->now());
        $this->em->persist($outra);
        $this->em->flush();
        $this->fila->enviadas = [];
        $this->iniciar()->executar((int) $agendada->getId());
        self::assertSame(FilaDaCampanha::ESPERA_DA_OUTRA_MS, $this->fila->doTipo(IniciarCampanhaDoWhatsapp::class)[0]['espera']);

        $this->controlar()->cancelar($this->primario, $this->tenant, (int) $outra->getId());
        $this->fila->enviadas = [];
        $this->iniciar()->executar((int) $agendada->getId());
        self::assertSame(SituacaoDaCampanha::Enviando, $agendada->getSituacao());
        self::assertCount(1, $this->fila->doTipo(EnviarDestinoDaCampanha::class));
        self::assertNotNull($this->evento('campanha_iniciada'));
    }

    #[TestDox('Prévia: elegíveis, fora por motivo com o rótulo do desenho, o limite da Meta e o texto com o nome do primeiro contato')]
    public function testPrevia(): void
    {
        $this->conexao->atualizarDaMeta('Escritório', 'GREEN', 250, false);
        $this->contato('5561999990001', 'Ana');
        $this->contato('5561999990002', 'Bia')->bloquear(null, $this->relogio->now());
        $this->em->flush();

        $previa = $this->prever()->executar($this->primario, $this->tenant, (int) $this->modelo()->getId(), ['{nome}', 'escritório']);

        self::assertSame(1, $previa['elegiveis']);
        self::assertSame([['motivo' => 'bloqueado', 'rotulo' => 'Contato bloqueado', 'quantos' => 1]], $previa['fora_por_motivo']);
        self::assertSame(250, $previa['limite']);
        self::assertSame('Olá, Ana. Temos novidades no escritório.', $previa['previa']);
    }

    #[TestDox('Teste: vai ao telefone de quem testa com o nome dele, a trilha não guarda o telefone, e são no máximo 30 por hora')]
    public function testEnvioDeTeste(): void
    {
        $modelo = $this->modelo();
        $this->primario->setFullName('Paula Primária');

        $this->teste()->executar($this->primario, $this->tenant, (int) $modelo->getId(), ['{nome}', 'escritório'], '(61) 98888-7777');

        self::assertSame([['destino' => '5561988887777', 'nome' => 'novidades', 'idioma' => 'pt_BR', 'valores' => ['Paula Primária', 'escritório']]], $this->meta->modelosEnviados);
        self::assertStringNotContainsString('8888', (string) json_encode($this->evento(EnviarTesteDoModeloDoWhatsappUseCase::ACAO)?->getDados()));
        $this->assertRecusado('Confira o telefone do teste: DDD e número.', fn () => $this->teste()->executar($this->primario, $this->tenant, (int) $modelo->getId(), ['a', 'b'], '123'));
        for ($i = 1; $i < EnviarTesteDoModeloDoWhatsappUseCase::TETO_POR_HORA; ++$i) {
            $this->teste()->executar($this->primario, $this->tenant, (int) $modelo->getId(), ['a', 'b'], '61988887777');
        }
        $this->assertRecusado('São no máximo 30 testes por hora. Tente de novo mais tarde.', fn () => $this->teste()->executar($this->primario, $this->tenant, (int) $modelo->getId(), ['a', 'b'], '61988887777'));
    }

    /** Roda no worker o que está na fila, na ordem, até a fila esvaziar (o que o worker põe de novo também roda). */
    private function rodarAFila(): void
    {
        $voltas = 0;
        while ([] !== $this->fila->enviadas && $voltas++ < 50) {
            $proxima = array_shift($this->fila->enviadas)['mensagem'];
            if ($proxima instanceof EnviarDestinoDaCampanha) {
                $this->enviarDestino()->executar($proxima->destinoId);
            }
        }
    }

    private function assertRecusado(string $texto, callable $acao): void
    {
        try {
            $acao();
            self::fail('Deveria recusar: ' . $texto);
        } catch (PedidoRecusadoNoWhatsapp $e) {
            self::assertSame($texto, $e->getMessage());
        }
    }

    private function contato(string $telefone, string $nome): ContatoDoWhatsapp
    {
        $contato = new ContatoDoWhatsapp($this->tenant, TelefoneE164::deDigitos($telefone), null, $this->relogio->now());
        $contato->atualizarDoWhatsapp($nome, null, null);
        $this->em->persist($contato);
        $this->em->flush();

        return $contato;
    }

    private function arquivar(ContatoDoWhatsapp $contato): void
    {
        $conversa = new ConversaDoWhatsapp($this->tenant, $contato);
        $this->em->persist($conversa);
        $this->em->flush();
        $this->em->getConnection()->executeStatement('UPDATE whatsapp_conversa SET arquivada = true WHERE id = ?', [$conversa->getId()]);
        $this->em->refresh($conversa);
    }

    private function modelo(SituacaoDoModelo $situacao = SituacaoDoModelo::Aprovado): ModeloDoWhatsapp
    {
        $modelo = ModeloDoWhatsapp::daMeta($this->tenant, '888' . random_int(10000, 99999), 0 === $this->modelos++ ? 'novidades' : 'novidades_' . $this->modelos, 'pt_BR', CategoriaDoModelo::Marketing, $situacao, self::CORPO, [], $this->relogio->now());
        $this->em->persist($modelo);
        $this->em->flush();

        return $modelo;
    }

    private function destino(CampanhaDoWhatsapp $campanha, ContatoDoWhatsapp $contato): DestinoDaCampanha
    {
        $destino = $this->em->getRepository(DestinoDaCampanha::class)->findOneBy(['campanha' => $campanha, 'contato' => $contato]);
        self::assertNotNull($destino);

        return $destino;
    }

    private function evento(string $acao): ?EventoDaTrilhaDoWhatsapp
    {
        return $this->em->getRepository(EventoDaTrilhaDoWhatsapp::class)->findOneBy(['acao' => $acao, 'tenant' => $this->tenant], ['id' => 'DESC']);
    }

    private function primarioDoWhatsapp(): PrimarioDoWhatsapp
    {
        $c = static::getContainer();

        return new PrimarioDoWhatsapp($c->get(UserTenantRepository::class), $c->get(RegraDosPrimarios::class));
    }

    private function conexaoAtiva(): ConexaoAtivaDoWhatsapp
    {
        return new ConexaoAtivaDoWhatsapp(static::getContainer()->get(ConexaoWhatsappRepository::class), self::cofreDeTeste());
    }

    private function trilha(): TrilhaDoWhatsapp
    {
        return static::getContainer()->get(TrilhaDoWhatsapp::class);
    }

    private function filaDaCampanha(): FilaDaCampanha
    {
        $c = static::getContainer();

        return new FilaDaCampanha($this->fila, $c->get(DestinoDaCampanhaRepository::class), $c->get(ConfiguracaoDoWhatsappRepository::class));
    }

    private function criar(): CriarCampanhaDoWhatsappUseCase
    {
        $c = static::getContainer();

        return new CriarCampanhaDoWhatsappUseCase($this->em, $c->get(ModeloDoWhatsappRepository::class), $c->get(CampanhaDoWhatsappRepository::class), new PublicoDoEnvio($this->em), $this->filaDaCampanha(), $this->conexaoAtiva(), $this->primarioDoWhatsapp(), $this->trilha(), $this->relogio);
    }

    private function enviarDestino(): EnviarDestinoDaCampanhaUseCase
    {
        $c = static::getContainer();
        $guarda = new GuardaDeEnvioDoWhatsapp($c->get(MensagemDoWhatsappRepository::class), $c->get(ConexaoWhatsappRepository::class), $this->relogio);

        return new EnviarDestinoDaCampanhaUseCase($this->em, $c->get(DestinoDaCampanhaRepository::class), $c->get(ConversaDoWhatsappRepository::class), $this->conexaoAtiva(), $this->meta, $guarda, $this->filaDaCampanha(), $this->trilha(), $this->relogio);
    }

    private function iniciar(): IniciarCampanhaDoWhatsappUseCase
    {
        return new IniciarCampanhaDoWhatsappUseCase($this->em, static::getContainer()->get(CampanhaDoWhatsappRepository::class), $this->filaDaCampanha(), $this->trilha(), $this->relogio);
    }

    private function controlar(): ControlarCampanhaDoWhatsappUseCase
    {
        $c = static::getContainer();

        return new ControlarCampanhaDoWhatsappUseCase($this->em, $c->get(CampanhaDoWhatsappRepository::class), $c->get(DestinoDaCampanhaRepository::class), $this->filaDaCampanha(), $this->primarioDoWhatsapp(), $this->trilha(), $this->relogio);
    }

    private function prever(): PreverEnvioDoWhatsappUseCase
    {
        return new PreverEnvioDoWhatsappUseCase(static::getContainer()->get(ModeloDoWhatsappRepository::class), new PublicoDoEnvio($this->em), $this->conexaoAtiva(), $this->primarioDoWhatsapp());
    }

    private function consultar(): ConsultarCampanhaDoWhatsappUseCase
    {
        $c = static::getContainer();

        return new ConsultarCampanhaDoWhatsappUseCase($c->get(CampanhaDoWhatsappRepository::class), $c->get(DestinoDaCampanhaRepository::class), $this->primarioDoWhatsapp());
    }

    private function teste(): EnviarTesteDoModeloDoWhatsappUseCase
    {
        $c = static::getContainer();

        return new EnviarTesteDoModeloDoWhatsappUseCase($this->em, $c->get(ModeloDoWhatsappRepository::class), $c->get(EventoDaTrilhaDoWhatsappRepository::class), $this->conexaoAtiva(), $this->meta, $c->get(NormalizadorDeTelefone::class), $this->primarioDoWhatsapp(), $this->trilha(), $this->relogio);
    }
}
