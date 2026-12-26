<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Entity\Tenant\Tenant;
use App\Tests\Whatsapp\Apoio\AvisoDaMeta;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Whatsapp\Entity\ConfiguracaoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\DiasDeAtendimento;
use App\Whatsapp\Enum\DirecaoDaMensagem;
use App\Whatsapp\Enum\TipoDeConsentimento;
use App\Whatsapp\Message\EnviarMensagemDoWhatsapp;
use App\Whatsapp\Message\ProcessarAvisoDaMeta;
use App\Whatsapp\MessageHandler\ProcessarAvisoDaMetaHandler;
use App\Whatsapp\Service\MensagensAutomaticas;
use App\Whatsapp\UseCase\ReceberAvisoDaMetaUseCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * As mensagens automáticas disparam no recebimento (C10, C11; correção O7 e decisão A9 da spec
 * whatsapp-api-oficial-1812.md): boas-vindas na primeira mensagem do atendimento, ausência uma vez por atendimento
 * fora do horário.
 */
#[CoversClass(MensagensAutomaticas::class)]
#[CoversClass(ReceberAvisoDaMetaUseCase::class)]
final class MensagensAutomaticasTest extends KernelTestCase
{
    use CenarioDoWhatsapp;

    private const BOAS_VINDAS = 'Olá, {Primeiro_Nome}! Aqui é o {escritorio}. {desconhecida}';
    private const AUSENCIA = 'Fora do horário ({horario}), {nome}.';

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    #[TestDox('Dentro do horário: a primeira mensagem recebe a boas-vindas preenchida e na fila; a segunda, nada')]
    public function testBoasVindasUmaVezPorAtendimento(): void
    {
        [$tenant] = $this->escritorioConectado('PN-A', 'WABA-A');
        $this->configurar($tenant, DiasDeAtendimento::Todos, '00:00', '23:59');
        $hora = self::madrugadaRecente();

        $this->receber('wamid.1', 'Bom dia', $hora);
        $this->receber('wamid.2', 'Tem alguém?', $hora + 60);

        $nomeDoEscritorio = (string) $tenant->getName();
        self::assertSame(['Bom dia', 'Olá, Maria! Aqui é o ' . $nomeDoEscritorio . '. {desconhecida}', 'Tem alguém?'], $this->textos($tenant));
        $saida = $this->saidas($tenant);
        self::assertCount(1, $saida);
        self::assertNull($saida[0]->getAutor());
        self::assertSame([(int) $saida[0]->getId()], $this->naFila());
        self::assertSame([MensagensAutomaticas::BOAS_VINDAS], $this->acoesDaTrilha($tenant));
        self::assertNull($saida[0]->getAtendimento()?->getPrimeiraRespostaEm(), 'a automática não conta como resposta da equipe');
    }

    #[TestDox('Fora do horário: boas-vindas e ausência (nesta ordem) na primeira; a ausência não se repete no mesmo atendimento')]
    public function testAusenciaUmaVezPorAtendimento(): void
    {
        [$tenant] = $this->escritorioConectado('PN-A', 'WABA-A');
        $this->configurar($tenant, DiasDeAtendimento::SegundaASexta, '09:00', '18:00');
        $hora = self::madrugadaRecente();

        $this->receber('wamid.1', 'Oi', $hora);
        $this->receber('wamid.2', 'Oi de novo', $hora + 60);

        self::assertSame(['Oi', 'Olá, Maria! Aqui é o ' . $tenant->getName() . '. {desconhecida}', 'Fora do horário (09:00 às 18:00), Maria Souza.', 'Oi de novo'], $this->textos($tenant));
        self::assertSame([MensagensAutomaticas::BOAS_VINDAS, MensagensAutomaticas::AUSENCIA], $this->acoesDaTrilha($tenant));
        self::assertCount(2, $this->naFila());
        self::assertSame([0, 3000], $this->esperasNaFila(), 'a ausência sai depois da boas-vindas');
    }

    #[TestDox('No máximo uma de cada tipo por contato a cada 24 horas: o atendimento novo depois do Finalizar não repete; passadas 24 horas, repete')]
    public function testNoMaximoUmaPorContatoEm24Horas(): void
    {
        [$tenant] = $this->escritorioConectado('PN-A', 'WABA-A');
        $this->configurar($tenant, DiasDeAtendimento::SegundaASexta, '09:00', '18:00');
        $hora = self::madrugadaRecente();
        $banco = static::getContainer()->get(Connection::class);
        $finalizar = static fn () => $banco->executeStatement('UPDATE whatsapp_atendimento SET finalizado_em = NOW() WHERE tenant_id = ? AND finalizado_em IS NULL', [$tenant->getId()]);

        $this->receber('wamid.1', 'Oi', $hora);
        $finalizar();
        $this->receber('wamid.2', 'Oi de novo', $hora + 60);

        self::assertSame([MensagensAutomaticas::BOAS_VINDAS, MensagensAutomaticas::AUSENCIA], $this->acoesDaTrilha($tenant), 'o atendimento novo, dentro de 24 horas, não recebe outra');
        self::assertSame(2, (int) $banco->fetchOne('SELECT COUNT(*) FROM whatsapp_atendimento WHERE tenant_id = ?', [$tenant->getId()]));

        $banco->executeStatement("UPDATE whatsapp_trilha SET criado_em = criado_em - INTERVAL '25 hours' WHERE tenant_id = ?", [$tenant->getId()]);
        $finalizar();
        $this->receber('wamid.3', 'Oi, ainda aí?', $hora + 120);

        self::assertSame([MensagensAutomaticas::BOAS_VINDAS, MensagensAutomaticas::AUSENCIA, MensagensAutomaticas::BOAS_VINDAS, MensagensAutomaticas::AUSENCIA], $this->acoesDaTrilha($tenant));
    }

    #[TestDox('Reação como primeira mensagem do atendimento não responde nem gasta a boas-vindas: ela vai com o texto seguinte')]
    public function testReacaoPrimeiroNaoGastaABoasVindas(): void
    {
        [$tenant] = $this->escritorioConectado('PN-A', 'WABA-A');
        $this->configurar($tenant, DiasDeAtendimento::Todos, '00:00', '23:59');
        $hora = self::madrugadaRecente();

        $this->receber('wamid.R', null, $hora);
        self::assertSame([], $this->saidas($tenant));

        $this->receber('wamid.1', 'Bom dia', $hora + 60);

        self::assertSame([MensagensAutomaticas::BOAS_VINDAS], $this->acoesDaTrilha($tenant));
        self::assertCount(1, $this->saidas($tenant));
    }

    #[TestDox('Contato descadastrado recebe a automática: o descadastro só vale para o envio em massa (B15)')]
    public function testDescadastradoRecebe(): void
    {
        [$tenant] = $this->escritorioConectado('PN-A', 'WABA-A');
        $this->configurar($tenant, DiasDeAtendimento::SegundaASexta, '09:00', '18:00', ligadas: false);
        $hora = self::madrugadaRecente();
        $this->receber('wamid.1', 'Oi', $hora);

        $this->configurar($tenant, DiasDeAtendimento::SegundaASexta, '09:00', '18:00');
        $contato = $this->em->getRepository(ContatoDoWhatsapp::class)->findOneBy(['tenant' => $tenant->getId()]);
        self::assertNotNull($contato);
        $contato->mudarConsentimento(TipoDeConsentimento::Retirado);
        $this->em->flush();
        $this->receber('wamid.2', 'Oi de novo', $hora + 60);

        self::assertSame([MensagensAutomaticas::AUSENCIA], $this->acoesDaTrilha($tenant), 'a boas-vindas já passou (primeira mensagem, desligada); a ausência sai');
        self::assertCount(1, $this->saidas($tenant));
    }

    #[TestDox('Desligadas, ou contato bloqueado: nada sai')]
    public function testDesligadasOuContatoBloqueado(): void
    {
        [$tenant] = $this->escritorioConectado('PN-A', 'WABA-A');
        $this->configurar($tenant, DiasDeAtendimento::SegundaASexta, '09:00', '18:00', ligadas: false);
        $hora = self::madrugadaRecente();
        $this->receber('wamid.1', 'Oi', $hora);

        $this->configurar($tenant, DiasDeAtendimento::SegundaASexta, '09:00', '18:00');
        $contato = $this->em->getRepository(ContatoDoWhatsapp::class)->findOneBy(['tenant' => $tenant->getId()]);
        self::assertNotNull($contato);
        $contato->bloquear(null, new \DateTimeImmutable());
        $this->em->flush();
        $this->receber('wamid.2', 'Oi de novo', $hora + 60);

        self::assertSame([], $this->saidas($tenant));
        self::assertSame([], $this->naFila());
    }

    #[TestDox('Mensagem que chega depois da janela de 24 horas (aviso atrasado) não recebe automática')]
    public function testForaDaJanelaNaoResponde(): void
    {
        [$tenant] = $this->escritorioConectado('PN-A', 'WABA-A');
        $this->configurar($tenant, DiasDeAtendimento::SegundaASexta, '09:00', '18:00');

        $this->receber('wamid.1', 'Oi', self::madrugadaRecente() - 2 * 86400);

        self::assertSame([], $this->saidas($tenant));
    }

    #[TestDox('As chaves (C12) trocam sem diferença de maiúsculas e a desconhecida fica como está')]
    public function testPreencher(): void
    {
        self::assertSame('Oi, Ana. {outra} Ana', MensagensAutomaticas::preencher('Oi, {NOME}. {outra} { nome }', ['nome' => 'Ana']));
    }

    /** A última madrugada (03:00 em Brasília): fora do horário comercial e dentro das últimas 24 horas. */
    private static function madrugadaRecente(): int
    {
        $sp = new \DateTimeZone('America/Sao_Paulo');
        $tres = (new \DateTimeImmutable('now', $sp))->setTime(3, 0);
        if ($tres > new \DateTimeImmutable('now', $sp)) {
            $tres = $tres->modify('-1 day');
        }

        return $tres->getTimestamp();
    }

    private function configurar(Tenant $tenant, DiasDeAtendimento $dias, string $inicio, string $fim, bool $ligadas = true): void
    {
        $tenant = $this->em->getReference(Tenant::class, $tenant->getId());
        $configuracao = $this->em->getRepository(ConfiguracaoDoWhatsapp::class)->findOneBy(['tenant' => $tenant]) ?? new ConfiguracaoDoWhatsapp($tenant);
        $configuracao->definirHorario($dias, new \DateTimeImmutable($inicio), new \DateTimeImmutable($fim), null);
        $configuracao->definirAutomaticas($ligadas, self::BOAS_VINDAS, $ligadas, self::AUSENCIA, null);
        $this->em->persist($configuracao);
        $this->em->flush();
        $this->em->clear();
    }

    /** Recebe um texto de Maria; sem texto, uma reação dela a uma mensagem qualquer. */
    private function receber(string $wamid, ?string $texto, int $timestamp): void
    {
        $mensagem = null !== $texto
            ? AvisoDaMeta::texto($wamid, '5561999998888', $texto, $timestamp)
            : ['from' => '5561999998888', 'timestamp' => (string) $timestamp, 'id' => $wamid, 'type' => 'reaction', 'reaction' => ['message_id' => 'wamid.X', 'emoji' => '❤️']];
        $corpo = AvisoDaMeta::corpo([AvisoDaMeta::entrada('WABA-A', 'PN-A', [$mensagem], contatos: [AvisoDaMeta::contato('5561999998888', 'Maria Souza')])]);
        static::getContainer()->get(ProcessarAvisoDaMetaHandler::class)(new ProcessarAvisoDaMeta($corpo));
        $this->em->clear();
    }

    /** @return list<string|null> */
    private function textos(Tenant $tenant): array
    {
        return array_map(
            static fn (MensagemDoWhatsapp $m): ?string => $m->getTexto(),
            $this->em->getRepository(MensagemDoWhatsapp::class)->findBy(['tenant' => $tenant->getId()], ['id' => 'ASC']),
        );
    }

    /** @return list<MensagemDoWhatsapp> */
    private function saidas(Tenant $tenant): array
    {
        return $this->em->getRepository(MensagemDoWhatsapp::class)->findBy(['tenant' => $tenant->getId(), 'direcao' => DirecaoDaMensagem::Saida], ['id' => 'ASC']);
    }

    /** @return list<int> os ids das mensagens na fila de envio */
    private function naFila(): array
    {
        $fila = static::getContainer()->get('messenger.transport.whatsapp');
        self::assertInstanceOf(InMemoryTransport::class, $fila);
        $ids = [];
        foreach ($fila->getSent() as $envelope) {
            $mensagem = $envelope->getMessage();
            if ($mensagem instanceof EnviarMensagemDoWhatsapp) {
                $ids[] = $mensagem->mensagemId;
            }
        }

        return $ids;
    }

    /** @return list<int> a espera de cada envio na fila, em milissegundos (0 sem espera) */
    private function esperasNaFila(): array
    {
        $fila = static::getContainer()->get('messenger.transport.whatsapp');
        self::assertInstanceOf(InMemoryTransport::class, $fila);
        $esperas = [];
        foreach ($fila->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof EnviarMensagemDoWhatsapp) {
                $esperas[] = $envelope->last(DelayStamp::class)?->getDelay() ?? 0;
            }
        }

        return $esperas;
    }

    /** @return list<string> */
    private function acoesDaTrilha(Tenant $tenant): array
    {
        /** @var list<string> */
        return static::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT acao FROM whatsapp_trilha WHERE tenant_id = ? ORDER BY id',
            [$tenant->getId()],
        );
    }
}
