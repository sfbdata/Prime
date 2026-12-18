<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Entity\Tenant\Tenant;
use App\Tests\Whatsapp\Apoio\AvisoDaMeta;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\ConexaoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\SituacaoDaMensagem;
use App\Whatsapp\Enum\SituacaoDoAnexo;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Message\BaixarMidiaDoWhatsapp;
use App\Whatsapp\Message\ProcessarAvisoDaMeta;
use App\Whatsapp\MessageHandler\ProcessarAvisoDaMetaHandler;
use App\Whatsapp\Service\CodigoDoDia;
use App\Whatsapp\UseCase\ReceberAvisoDaMetaUseCase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * O worker grava o aviso da Meta (spec whatsapp-api-oficial-1812.md, seções 3.1 e 11): cada número vai para o seu
 * escritório, o reenvio não duplica, número desconhecido só deixa o id e o carimbo só anda para a frente.
 */
#[CoversClass(ReceberAvisoDaMetaUseCase::class)]
#[CoversClass(ProcessarAvisoDaMetaHandler::class)]
final class ReceberAvisoDaMetaTest extends KernelTestCase
{
    use CenarioDoWhatsapp;

    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    #[TestDox('Dois escritórios no mesmo corpo: cada mensagem cai no escritório do seu número')]
    public function testDoisEscritoriosNoMesmoCorpo(): void
    {
        [$a] = $this->escritorioConectado('PN-A', 'WABA-A');
        [$b] = $this->escritorioConectado('PN-B', 'WABA-B');

        $this->processar(AvisoDaMeta::corpo([
            AvisoDaMeta::entrada('WABA-A', 'PN-A', [AvisoDaMeta::texto('wamid.A1', '5561999998888', 'Para o A')], contatos: [AvisoDaMeta::contato('5561999998888', 'Maria')]),
            AvisoDaMeta::entrada('WABA-B', 'PN-B', [AvisoDaMeta::texto('wamid.B1', '5561999998888', 'Para o B')]),
        ]));

        self::assertSame(['Para o A'], $this->textosDe($a));
        self::assertSame(['Para o B'], $this->textosDe($b));
        $contatoA = $this->em->getRepository(ContatoDoWhatsapp::class)->findOneBy(['tenant' => $a]);
        self::assertSame('5561999998888', $contatoA?->getTelefoneE164());
        self::assertSame('Maria', $contatoA?->getNomeNoWhatsapp());
        $conversa = $this->em->getRepository(ConversaDoWhatsapp::class)->findOneBy(['tenant' => $a]);
        self::assertFalse($conversa?->isLida());
        self::assertTrue($conversa?->isNaoRespondida());
        self::assertSame('Para o A', $conversa?->getUltimaMensagemResumo());
        self::assertMatchesRegularExpression('/^\d{4}-000001$/', (string) $conversa?->getAtendimentoAtual()?->getProtocolo());
    }

    #[TestDox('Reenvio da Meta não duplica; o mesmo cliente sem o nono dígito cai no mesmo contato e no mesmo atendimento')]
    public function testReenvioNaoDuplica(): void
    {
        [$a] = $this->escritorioConectado('PN-A', 'WABA-A');
        $corpo = AvisoDaMeta::corpo([AvisoDaMeta::entrada('WABA-A', 'PN-A', [AvisoDaMeta::texto('wamid.A1', '5561999998888', 'Oi')])]);

        $this->processar($corpo);
        $this->processar($corpo);
        $this->processar(AvisoDaMeta::corpo([AvisoDaMeta::entrada('WABA-A', 'PN-A', [AvisoDaMeta::texto('wamid.A2', '556199998888', 'Tudo bem?', 1766059300)])]));

        self::assertSame(['Oi', 'Tudo bem?'], $this->textosDe($a));
        self::assertCount(1, $this->em->getRepository(ContatoDoWhatsapp::class)->findBy(['tenant' => $a]));
        $mensagens = $this->em->getRepository(MensagemDoWhatsapp::class)->findBy(['tenant' => $a]);
        self::assertSame($mensagens[0]->getAtendimento(), $mensagens[1]->getAtendimento());
    }

    #[TestDox('F64: código do dia (mesmo em minúsculas) ou código falso no formato exato marcam a mensagem de segurança; "valor de 500", não')]
    public function testCodigoNaMensagemMarcaDeSeguranca(): void
    {
        [$a] = $this->escritorioConectado('PN-A', 'WABA-A');
        $diaDaMensagem = (new \DateTimeImmutable('@1766059200'))->setTimezone(new \DateTimeZone('America/Sao_Paulo'));
        $codigoDoDia = strtolower(CodigoDoDia::paraMostrar(static::getContainer()->get(CodigoDoDia::class)->doDia($a, $diaDaMensagem)));

        $this->processar(AvisoDaMeta::corpo([AvisoDaMeta::entrada('WABA-A', 'PN-A', [
            AvisoDaMeta::texto('wamid.S1', '5561999998888', 'Me passaram o código ' . $codigoDoDia . ', é de vocês?'),
            AvisoDaMeta::texto('wamid.S2', '5561999998888', 'E este outro, XY482?', 1766059300),
            AvisoDaMeta::texto('wamid.S3', '5561999998888', 'O valor de 500 reais já foi pago?', 1766059400),
        ])]));

        $this->em->clear();
        $mensagens = $this->em->getRepository(MensagemDoWhatsapp::class);
        self::assertTrue($mensagens->findOneBy(['wamid' => 'wamid.S1'])?->isDeSeguranca());
        self::assertTrue($mensagens->findOneBy(['wamid' => 'wamid.S2'])?->isDeSeguranca());
        self::assertFalse($mensagens->findOneBy(['wamid' => 'wamid.S3'])?->isDeSeguranca());
    }

    #[TestDox('Número desconhecido, de outra conta ou desconectado: nada é gravado além do id do evento')]
    public function testNumeroDesconhecidoSoDeixaOId(): void
    {
        [$a, $conexao] = $this->escritorioConectado('PN-A', 'WABA-A');

        $this->processar(AvisoDaMeta::corpo([
            AvisoDaMeta::entrada('WABA-X', 'PN-X', [AvisoDaMeta::texto('wamid.X1', '5561999998888', 'Ninguém')]),
            AvisoDaMeta::entrada('WABA-OUTRA', 'PN-A', [AvisoDaMeta::texto('wamid.X2', '5561999998888', 'Conta errada')]),
        ]));
        $conexao = $this->em->find(ConexaoWhatsapp::class, $conexao->getId());
        self::assertNotNull($conexao);
        $conexao->desconectar(null);
        $this->em->flush();
        $this->processar(AvisoDaMeta::corpo([AvisoDaMeta::entrada('WABA-A', 'PN-A', [AvisoDaMeta::texto('wamid.X3', '5561999998888', 'Desconectado')])]));

        self::assertSame([], $this->textosDe($a));
        self::assertSame(0, $this->contar("SELECT COUNT(*) FROM whatsapp_mensagem WHERE wamid LIKE 'wamid.X%'"));
        self::assertSame(3, $this->contar("SELECT COUNT(*) FROM whatsapp_evento_recebido WHERE id_evento LIKE 'wamid.X%' AND tenant_id IS NULL"));
    }

    #[TestDox('Imagem: o anexo nasce baixando e o download vai para a fila whatsapp')]
    public function testImagemPedeODownload(): void
    {
        [$a] = $this->escritorioConectado('PN-A', 'WABA-A');

        $this->processar(AvisoDaMeta::corpo([AvisoDaMeta::entrada('WABA-A', 'PN-A', [AvisoDaMeta::imagem('wamid.I1', '5561999998888', 'MID-1')])]));

        $anexo = $this->em->getRepository(AnexoDoWhatsapp::class)->findOneBy(['tenant' => $a]);
        self::assertSame(SituacaoDoAnexo::Baixando, $anexo?->getSituacao());
        self::assertSame('MID-1', $anexo?->getMediaIdMeta());
        self::assertSame('Foto', $this->em->getRepository(ConversaDoWhatsapp::class)->findOneBy(['tenant' => $a])?->getUltimaMensagemResumo());
        $pedidos = array_values(array_filter(
            array_map(static fn ($envelope): object => $envelope->getMessage(), $this->fila()->getSent()),
            static fn (object $m): bool => $m instanceof BaixarMidiaDoWhatsapp,
        ));
        self::assertCount(1, $pedidos);
        self::assertSame($anexo?->getId(), $pedidos[0]->anexoId);
    }

    #[TestDox('B10: áudio e figurinha pedem o download; o lugar fica guardado; a reação liga à origem pelo wamid')]
    public function testAudioFigurinhaLocalizacaoEReacao(): void
    {
        [$a] = $this->escritorioConectado('PN-A', 'WABA-A');
        $base = ['from' => '5561999998888', 'timestamp' => '1766059200'];

        $this->processar(AvisoDaMeta::corpo([AvisoDaMeta::entrada('WABA-A', 'PN-A', [
            AvisoDaMeta::texto('wamid.O1', '5561999998888', 'Segue o endereço'),
            $base + ['id' => 'wamid.AU', 'type' => 'audio', 'audio' => ['id' => 'MID-AU', 'mime_type' => 'audio/ogg; codecs=opus', 'voice' => true]],
            $base + ['id' => 'wamid.FI', 'type' => 'sticker', 'sticker' => ['id' => 'MID-FI', 'mime_type' => 'image/webp']],
            $base + ['id' => 'wamid.LO', 'type' => 'location', 'location' => ['latitude' => -15.7942, 'longitude' => -47.8822, 'name' => 'Fórum', 'address' => 'SAUS Quadra 4']],
            $base + ['id' => 'wamid.RE', 'type' => 'reaction', 'reaction' => ['message_id' => 'wamid.O1', 'emoji' => '❤️']],
        ])]));

        $repositorio = $this->em->getRepository(MensagemDoWhatsapp::class);
        self::assertSame(TipoDeMensagem::Audio, $repositorio->findOneBy(['wamid' => 'wamid.AU'])?->getTipo());
        self::assertSame(TipoDeMensagem::Figurinha, $repositorio->findOneBy(['wamid' => 'wamid.FI'])?->getTipo());
        self::assertSame(2, $this->contar("SELECT COUNT(*) FROM whatsapp_anexo WHERE media_id_meta IN ('MID-AU', 'MID-FI') AND situacao = 'baixando'"));
        $lugar = $repositorio->findOneBy(['wamid' => 'wamid.LO']);
        self::assertSame(['latitude' => -15.7942, 'longitude' => -47.8822, 'nome' => 'Fórum', 'endereco' => 'SAUS Quadra 4'], $lugar?->getLocalizacao());
        self::assertSame("Fórum\nSAUS Quadra 4", $lugar?->getTexto());
        $reacao = $repositorio->findOneBy(['wamid' => 'wamid.RE']);
        self::assertSame(TipoDeMensagem::Reacao, $reacao?->getTipo());
        self::assertSame('❤️', $reacao?->getTexto());
        self::assertSame('wamid.O1', $reacao?->getReageAWamid());
        self::assertSame('Reagiu com ❤️', $this->em->getRepository(ConversaDoWhatsapp::class)->findOneBy(['tenant' => $a])?->getUltimaMensagemResumo());
    }

    #[TestDox('O carimbo só anda para a frente e só vale para a mensagem do mesmo escritório')]
    public function testCarimboSoParaAFrenteENoMesmoEscritorio(): void
    {
        [$a] = $this->escritorioConectado('PN-A', 'WABA-A');
        $this->escritorioConectado('PN-B', 'WABA-B');
        $this->processar(AvisoDaMeta::corpo([AvisoDaMeta::entrada('WABA-A', 'PN-A', [AvisoDaMeta::texto('wamid.C1', '5561999998888', 'Oi')])]));
        $this->mensagemDeSaida($a, 'wamid.NOSSA');

        $this->processar(AvisoDaMeta::corpo([AvisoDaMeta::entrada('WABA-B', 'PN-B', status: [AvisoDaMeta::status('wamid.NOSSA', 'failed', 131047)])]));
        self::assertSame(SituacaoDaMensagem::Enviada, $this->situacaoDe('wamid.NOSSA'), 'o aviso de outro escritório não carimba');

        $this->processar(AvisoDaMeta::corpo([AvisoDaMeta::entrada('WABA-A', 'PN-A', status: [
            AvisoDaMeta::status('wamid.NOSSA', 'read'),
            AvisoDaMeta::status('wamid.NOSSA', 'delivered'),
        ])]));
        self::assertSame(SituacaoDaMensagem::Lida, $this->situacaoDe('wamid.NOSSA'));
    }

    private function processar(string $corpo): void
    {
        static::getContainer()->get(ProcessarAvisoDaMetaHandler::class)(new ProcessarAvisoDaMeta($corpo));
        $this->em->clear();
    }

    /** @return list<string|null> */
    private function textosDe(Tenant $tenant): array
    {
        $tenant = $this->em->getReference(Tenant::class, $tenant->getId());

        return array_map(
            static fn (MensagemDoWhatsapp $m): ?string => $m->getTexto(),
            $this->em->getRepository(MensagemDoWhatsapp::class)->findBy(['tenant' => $tenant], ['momento' => 'ASC', 'id' => 'ASC']),
        );
    }

    private function situacaoDe(string $wamid): ?SituacaoDaMensagem
    {
        $this->em->clear();

        return $this->em->getRepository(MensagemDoWhatsapp::class)->findOneBy(['wamid' => $wamid])?->getSituacao();
    }

    /** Uma mensagem do escritório já enviada, gravada à mão (o envio é do PR 2.2). */
    private function mensagemDeSaida(Tenant $tenant, string $wamid): void
    {
        $conexao = static::getContainer()->get(Connection::class);
        $conversaId = (int) $conexao->fetchOne('SELECT id FROM whatsapp_conversa WHERE tenant_id = ?', [$tenant->getId()]);
        $conexao->executeStatement(
            "INSERT INTO whatsapp_mensagem (tenant_id, conversa_id, direcao, tipo, texto, wamid, situacao, momento, importante, de_seguranca, criada_em)
             VALUES (?, ?, 'saida', 'texto', 'Resposta', ?, 'enviada', NOW(), false, false, NOW())",
            [$tenant->getId(), $conversaId, $wamid],
        );
    }

    private function contar(string $sql): int
    {
        return (int) static::getContainer()->get(Connection::class)->fetchOne($sql);
    }

    private function fila(): InMemoryTransport
    {
        $fila = static::getContainer()->get('messenger.transport.whatsapp');
        self::assertInstanceOf(InMemoryTransport::class, $fila);

        return $fila;
    }
}
