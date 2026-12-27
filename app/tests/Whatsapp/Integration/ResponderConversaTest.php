<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Pasta\Service\AcessoAPasta;
use App\Service\PermissionChecker;
use App\Shared\Armazenamento\MaterializadorDeArquivo;
use App\Shared\Telefone\TelefoneE164;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Tests\Whatsapp\Falso\ClienteDaMetaFalso;
use App\Whatsapp\Entity\AtendimentoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\EventoDaTrilhaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\DirecaoDaMensagem;
use App\Whatsapp\Enum\SituacaoDaMensagem;
use App\Whatsapp\EventListener\EnvioDesistidoListener;
use App\Whatsapp\Exception\ConversaJaAssumida;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\EnvioRecusado;
use App\Whatsapp\Message\EnviarMensagemDoWhatsapp;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Service\GuardaDeEnvioDoWhatsapp;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use App\Whatsapp\UseCase\EnviarMensagemDoWhatsappUseCase;
use App\Whatsapp\UseCase\EscreverNotaInternaUseCase;
use App\Whatsapp\UseCase\ResponderConversaUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Zenstruck\Foundry\Test\Factories;

/**
 * Responder e anotar na central (PR 2.2, spec whatsapp-api-oficial-1812 §3.2): a resposta nasce `pendente` e vai pela
 * fila `whatsapp`; o worker envia à Meta e o carimbo muda. Quem responde primeiro uma conversa sem responsável vira o
 * responsável (como no desenho). A nota interna só grava a nota. A visibilidade é a da B4.
 */
#[CoversClass(ResponderConversaUseCase::class)]
#[CoversClass(EscreverNotaInternaUseCase::class)]
#[CoversClass(EnviarMensagemDoWhatsappUseCase::class)]
#[CoversClass(EnvioDesistidoListener::class)]
#[CoversClass(VisibilidadeDasConversas::class)]
#[CoversClass(ConversaDoWhatsapp::class)]
#[CoversClass(AtendimentoDoWhatsapp::class)]
final class ResponderConversaTest extends KernelTestCase
{
    use CenarioDoWhatsapp;
    use Factories;

    private EntityManagerInterface $em;
    private ClienteDaMetaFalso $meta;
    private Tenant $tenant;
    private ConversaDoWhatsapp $conversa;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->meta = new ClienteDaMetaFalso();
        [$this->tenant] = $this->escritorioConectado('PN-RESP', 'WABA-RESP');
        $this->conversa = $this->conversaComOCliente('-1 hour');
    }

    #[TestDox('Responder na janela: mensagem pendente, conversa respondida, assumida por quem respondeu e envio na fila')]
    public function testResponderNaJanela(): void
    {
        $colaborador = $this->usuario(primario: false);

        $mensagem = $this->responder()->executar($colaborador, $this->tenant, (int) $this->conversa->getId(), '  Bom dia, Maria  ');

        self::assertSame(SituacaoDaMensagem::Pendente, $mensagem->getSituacao());
        self::assertSame('Bom dia, Maria', $mensagem->getTexto());
        self::assertSame(DirecaoDaMensagem::Saida, $mensagem->getDirecao());
        self::assertSame($colaborador, $mensagem->getAutor());
        self::assertFalse($this->conversa->isNaoRespondida());
        self::assertSame('Bom dia, Maria', $this->conversa->getUltimaMensagemResumo());
        self::assertSame($colaborador, $this->conversa->getResponsavel(), 'quem responde primeiro vira o responsável');
        $atendimento = $this->conversa->getAtendimentoAtual();
        self::assertSame($colaborador, $atendimento?->getResponsavel());
        self::assertNotNull($atendimento?->getAssumidoEm());
        self::assertNotNull($atendimento?->getPrimeiraRespostaEm());

        $assumida = $this->evento('conversa_assumida');
        self::assertSame('geral', $assumida?->getCategoria()->value, 'no desenho, "Responsável alterado" fica em Geral');
        $respondida = $this->evento('mensagem_respondida');
        self::assertSame('resp', $respondida?->getCategoria()->value, 'no desenho, "resp" é "Mensagens respondidas"; "env" é o envio em massa');
        self::assertSame(['mensagem_id' => $mensagem->getId()], $respondida?->getDados(), 'a trilha não guarda o texto');

        $enviados = $this->fila()->getSent();
        self::assertCount(1, $enviados);
        $pedido = $enviados[0]->getMessage();
        self::assertInstanceOf(EnviarMensagemDoWhatsapp::class, $pedido);
        self::assertSame($mensagem->getId(), $pedido->mensagemId);
    }

    #[TestDox('Conversa que já tem responsável: quem responde não a toma para si')]
    public function testResponderNaoTomaAConversaDeOutro(): void
    {
        $primario = $this->usuario(primario: true);
        $outro = $this->usuario(primario: false);
        $this->conversa->assumirSeLivre($outro, new \DateTimeImmutable());
        $this->em->flush();

        $this->responder()->executar($primario, $this->tenant, (int) $this->conversa->getId(), 'Oi');

        self::assertSame($outro, $this->conversa->getResponsavel());
        self::assertNull($this->evento('conversa_assumida'));
    }

    #[TestDox('Corrida ao assumir: outra pessoa assumiu entre a leitura e a resposta; a segunda recebe a recusa e nada é gravado nem enviado')]
    public function testCorridaAoAssumir(): void
    {
        $primeira = $this->usuario(primario: false);
        $segunda = $this->usuario(primario: false);
        self::assertNull($this->conversa->getResponsavel(), 'a segunda pessoa leu a conversa ainda livre');
        // A primeira assumiu e confirmou por fora desta unidade de trabalho, como numa outra requisição.
        $conexao = $this->em->getConnection();
        $conexao->executeStatement('UPDATE whatsapp_conversa SET responsavel_id = ? WHERE id = ?', [$primeira->getId(), $this->conversa->getId()]);

        try {
            $this->responder()->executar($segunda, $this->tenant, (int) $this->conversa->getId(), 'Oi');
            self::fail('A segunda resposta deveria ser recusada.');
        } catch (ConversaJaAssumida $e) {
            self::assertStringStartsWith('Outra pessoa já assumiu este atendimento.', $e->getMessage());
        }

        self::assertSame($primeira->getId(), (int) $conexao->fetchOne('SELECT responsavel_id FROM whatsapp_conversa WHERE id = ?', [$this->conversa->getId()]));
        self::assertSame(0, (int) $conexao->fetchOne("SELECT COUNT(*) FROM whatsapp_mensagem WHERE conversa_id = ? AND direcao = 'saida'", [$this->conversa->getId()]));
        self::assertSame(0, (int) $conexao->fetchOne("SELECT COUNT(*) FROM whatsapp_trilha WHERE conversa_ref = ? AND acao = 'conversa_assumida'", [$this->conversa->getId()]));
        self::assertCount(0, $this->fila()->getSent());
    }

    #[TestDox('Fora da janela de 24 horas: recusa da guarda e nada gravado')]
    public function testForaDaJanela(): void
    {
        $conversa = $this->conversaComOCliente('-25 hours', '5561988887777');

        try {
            $this->responder()->executar($this->usuario(primario: true), $this->tenant, (int) $conversa->getId(), 'Oi');
            self::fail('A guarda deveria recusar.');
        } catch (EnvioRecusado) {
        }

        self::assertSame([], $this->mensagensDe($conversa));
        self::assertCount(0, $this->fila()->getSent());
    }

    #[TestDox('B4: o colaborador não responde nem anota na conversa atribuída a outro e sem pasta')]
    public function testColaboradorNaoVeConversaDeOutro(): void
    {
        $this->conversa->assumirSeLivre($this->usuario(primario: false), new \DateTimeImmutable());
        $this->em->flush();
        $intruso = $this->usuario(primario: false);

        foreach ([fn () => $this->responder()->executar($intruso, $this->tenant, (int) $this->conversa->getId(), 'Oi'), fn () => $this->nota()->executar($intruso, $this->tenant, (int) $this->conversa->getId(), 'Anotação')] as $acao) {
            try {
                $acao();
                self::fail('A conversa de outro não aparece para o colaborador.');
            } catch (ConversaNaoEncontrada) {
            }
        }
        self::assertSame([], $this->mensagensDe($this->conversa));
    }

    #[TestDox('Conversa de outro escritório: não encontrada, nem para o primário')]
    public function testOutroEscritorio(): void
    {
        [$outroEscritorio] = $this->escritorioConectado('PN-OUTRO', 'WABA-OUTRO');
        $primarioDeLa = $this->usuario(primario: true, tenant: $outroEscritorio);

        $this->expectException(ConversaNaoEncontrada::class);
        $this->responder()->executar($primarioDeLa, $outroEscritorio, (int) $this->conversa->getId(), 'Oi');
    }

    #[TestDox('B4: lista do colaborador tem as livres, as dele e as das pastas que ele vê; o primário vê todas')]
    public function testListaPelaVisibilidade(): void
    {
        $colaborador = $this->usuario(primario: false);
        $outro = $this->usuario(primario: false);
        $deOutro = $this->conversaComOCliente('-1 hour', '5561977776666');
        $deOutro->assumirSeLivre($outro, new \DateTimeImmutable());
        $dele = $this->conversaComOCliente('-1 hour', '5561966665555');
        $dele->assumirSeLivre($colaborador, new \DateTimeImmutable());
        $this->em->flush();

        self::assertEqualsCanonicalizing([$this->conversa->getId(), $dele->getId()], $this->idsVisiveis($colaborador));
        self::assertEqualsCanonicalizing([$this->conversa->getId(), $dele->getId(), $deOutro->getId()], $this->idsVisiveis($this->usuario(primario: true)));
        self::assertFalse($this->visibilidade()->podeVer($colaborador, $this->tenant, $deOutro));
        self::assertTrue($this->visibilidade()->podeVer($colaborador, $this->tenant, $dele));
    }

    #[TestDox('Nota interna: só a nota, sem fila, sem assumir e sem mudar o "não respondida"; vale fora da janela')]
    public function testNotaInterna(): void
    {
        $conversa = $this->conversaComOCliente('-3 days', '5561955554444');
        $colaborador = $this->usuario(primario: false);

        $nota = $this->nota()->executar($colaborador, $this->tenant, (int) $conversa->getId(), 'Cliente pediu retorno amanhã');

        self::assertSame(DirecaoDaMensagem::Nota, $nota->getDirecao());
        self::assertSame('Cliente pediu retorno amanhã', $nota->getTexto());
        self::assertTrue($conversa->isNaoRespondida());
        self::assertNull($conversa->getResponsavel());
        self::assertCount(0, $this->fila()->getSent());
        self::assertSame(['mensagem_id' => $nota->getId()], $this->evento('nota_interna')?->getDados());
    }

    #[TestDox('Texto vazio: recusado antes de gravar')]
    public function testTextoVazio(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->responder()->executar($this->usuario(primario: true), $this->tenant, (int) $this->conversa->getId(), "  \n ");
    }

    #[TestDox('Worker: a Meta aceita, a mensagem fica enviada com o wamid; o pedido repetido não envia de novo')]
    public function testWorkerEnvia(): void
    {
        $mensagem = $this->responder()->executar($this->usuario(primario: true), $this->tenant, (int) $this->conversa->getId(), 'Olá');

        $this->enviar()->executar((int) $mensagem->getId());
        $this->enviar()->executar((int) $mensagem->getId());

        $mensagem = $this->recarregar($mensagem);
        self::assertSame(SituacaoDaMensagem::Enviada, $mensagem->getSituacao());
        self::assertSame('wamid.enviada.1', $mensagem->getWamid());
        self::assertCount(1, $this->meta->textosEnviados);
    }

    #[TestDox('Worker: recusa definitiva da Meta vira falha com a frase simples')]
    public function testWorkerFalhaDefinitiva(): void
    {
        $mensagem = $this->responder()->executar($this->usuario(primario: true), $this->tenant, (int) $this->conversa->getId(), 'Olá');
        $this->meta->falha = new FalhaNaMeta(131026, 'Message undeliverable', 400);

        $this->enviar()->executar((int) $mensagem->getId());

        $mensagem = $this->recarregar($mensagem);
        self::assertSame(SituacaoDaMensagem::Falha, $mensagem->getSituacao());
        self::assertSame(131026, $mensagem->getErroCodigo());
        self::assertSame((new FalhaNaMeta(131026, 'x'))->textoSimples(), $mensagem->getErroTexto());
    }

    #[TestDox('Worker: falha passageira sobe para a fila tentar de novo; quando a fila desiste, a mensagem vira falha')]
    public function testWorkerFalhaPassageiraEDesistencia(): void
    {
        $mensagem = $this->responder()->executar($this->usuario(primario: true), $this->tenant, (int) $this->conversa->getId(), 'Olá');
        $this->meta->falha = new FalhaNaMeta(130429, 'Rate limit', 400);

        try {
            $this->enviar()->executar((int) $mensagem->getId());
            self::fail('A falha passageira deveria subir.');
        } catch (FalhaNaMeta) {
        }
        self::assertSame(SituacaoDaMensagem::Pendente, $this->recarregar($mensagem)->getSituacao());

        $listener = new EnvioDesistidoListener($this->enviar(), static::getContainer()->get('doctrine'), new NullLogger());
        $envelope = new Envelope(new EnviarMensagemDoWhatsapp((int) $mensagem->getId()));
        $tentaDeNovo = new WorkerMessageFailedEvent($envelope, 'whatsapp', new \RuntimeException('x'));
        $tentaDeNovo->setForRetry();
        $listener($tentaDeNovo);
        self::assertSame(SituacaoDaMensagem::Pendente, $this->recarregar($mensagem)->getSituacao(), 'com nova tentativa, nada muda');

        $listener(new WorkerMessageFailedEvent($envelope, 'whatsapp', new \RuntimeException('x')));
        $mensagem = $this->recarregar($mensagem);
        self::assertSame(SituacaoDaMensagem::Falha, $mensagem->getSituacao());
        self::assertSame(EnviarMensagemDoWhatsappUseCase::DESISTIU, $mensagem->getErroTexto());
    }

    #[TestDox('Worker: a janela fechou entre o clique e a fila, a guarda recusa e nada vai para a Meta')]
    public function testWorkerJanelaFechou(): void
    {
        $mensagem = $this->responder()->executar($this->usuario(primario: true), $this->tenant, (int) $this->conversa->getId(), 'Olá');
        $this->conversa->getContato()->bloquear(null, new \DateTimeImmutable());
        $this->em->flush();

        $this->enviar()->executar((int) $mensagem->getId());

        self::assertSame(SituacaoDaMensagem::Falha, $this->recarregar($mensagem)->getSituacao());
        self::assertSame([], $this->meta->textosEnviados);
    }

    private function conversaComOCliente(string $haQuanto, string $telefone = '5561999998888'): ConversaDoWhatsapp
    {
        $momento = new \DateTimeImmutable($haQuanto);
        $contato = new ContatoDoWhatsapp($this->tenant, TelefoneE164::deDigitos($telefone), null, $momento);
        $conversa = new ConversaDoWhatsapp($this->tenant, $contato);
        $atendimento = new AtendimentoDoWhatsapp($this->tenant, $conversa, (int) $momento->format('Y'), random_int(1, 999999), $momento);
        $conversa->comecarAtendimento($atendimento);
        $conversa->receberDoCliente($momento, 'Bom dia');
        $this->em->persist($contato);
        $this->em->persist($conversa);
        $this->em->persist($atendimento);
        $this->em->flush();

        return $conversa;
    }

    private function usuario(bool $primario, ?Tenant $tenant = null): User
    {
        $tenant ??= $this->tenant;
        $user = UserFactory::createOne(['roles' => ['ROLE_USER']])->_real();
        $papel = (new TenantRole())->setTenant($tenant)->setName('Perfil ' . uniqid())->setIsSystem($primario);
        $this->em->persist($papel);
        $this->em->persist((new UserTenant($user, $tenant))->setTenantRole($papel));
        $this->em->flush();

        return $user;
    }

    /** @return list<int|null> */
    private function idsVisiveis(User $usuario): array
    {
        $qb = $this->em->createQueryBuilder()->select('c')->from(ConversaDoWhatsapp::class, 'c')
            ->andWhere('c.tenant = :tenant')->setParameter('tenant', $this->tenant);
        $this->visibilidade()->restringir($qb, 'c', $usuario, $this->tenant);

        return array_map(static fn (ConversaDoWhatsapp $c): ?int => $c->getId(), $qb->getQuery()->getResult());
    }

    /** @return list<MensagemDoWhatsapp> */
    private function mensagensDe(ConversaDoWhatsapp $conversa): array
    {
        return $this->em->getRepository(MensagemDoWhatsapp::class)->findBy(['conversa' => $conversa]);
    }

    private function evento(string $acao): ?EventoDaTrilhaDoWhatsapp
    {
        return $this->em->getRepository(EventoDaTrilhaDoWhatsapp::class)->findOneBy(['acao' => $acao, 'tenant' => $this->tenant]);
    }

    private function recarregar(MensagemDoWhatsapp $mensagem): MensagemDoWhatsapp
    {
        $id = $mensagem->getId();
        $this->em->clear();
        $recarregada = $this->em->find(MensagemDoWhatsapp::class, $id);
        self::assertInstanceOf(MensagemDoWhatsapp::class, $recarregada);

        return $recarregada;
    }

    private function fila(): InMemoryTransport
    {
        $fila = static::getContainer()->get('messenger.transport.whatsapp');
        self::assertInstanceOf(InMemoryTransport::class, $fila);

        return $fila;
    }

    private function visibilidade(): VisibilidadeDasConversas
    {
        $c = static::getContainer();

        return new VisibilidadeDasConversas($this->primario(), $c->get(PermissionChecker::class), $c->get(AcessoAPasta::class), $this->em);
    }

    private function primario(): PrimarioDoWhatsapp
    {
        return static::getContainer()->get(PrimarioDoWhatsapp::class);
    }

    private function guarda(): GuardaDeEnvioDoWhatsapp
    {
        $c = static::getContainer();

        return new GuardaDeEnvioDoWhatsapp($c->get(MensagemDoWhatsappRepository::class), $c->get(ConexaoWhatsappRepository::class), $this->relogio());
    }

    private function relogio(): ClockInterface
    {
        return new NativeClock();
    }

    private function responder(): ResponderConversaUseCase
    {
        $c = static::getContainer();

        return new ResponderConversaUseCase(
            $this->em,
            $c->get(ConversaDoWhatsappRepository::class),
            $this->visibilidade(),
            $this->guarda(),
            $c->get(TrilhaDoWhatsapp::class),
            new PapelNaTrilha($this->primario()),
            $c->get(MessageBusInterface::class),
            $this->relogio(),
        );
    }

    private function nota(): EscreverNotaInternaUseCase
    {
        $c = static::getContainer();

        return new EscreverNotaInternaUseCase(
            $this->em,
            $c->get(ConversaDoWhatsappRepository::class),
            $this->visibilidade(),
            $c->get(TrilhaDoWhatsapp::class),
            new PapelNaTrilha($this->primario()),
            $this->relogio(),
        );
    }

    private function enviar(): EnviarMensagemDoWhatsappUseCase
    {
        $c = static::getContainer();

        return new EnviarMensagemDoWhatsappUseCase(
            $this->em,
            $c->get(ConexaoWhatsappRepository::class),
            self::cofreDeTeste(),
            $this->meta,
            $this->guarda(),
            new NullLogger(),
            $c->get(MensagemDoWhatsappRepository::class),
            $c->get(MaterializadorDeArquivo::class),
        );
    }
}
