<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Entity\Tenant\Tenant;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Tests\Whatsapp\Apoio\CenarioDaExportacao;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\EventoDaTrilhaDoWhatsapp;
use App\Whatsapp\Entity\LinkDeDownloadDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\EnvioRecusado;
use App\Whatsapp\Exception\PacoteIndisponivel;
use App\Whatsapp\Exception\PedidoDePacoteInvalido;
use App\Whatsapp\Repository\AnexoDoWhatsappRepository;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Service\GuardaDeEnvioDoWhatsapp;
use App\Whatsapp\Service\PapelNaTrilha;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use App\Whatsapp\Service\ZipDoPacote;
use App\Whatsapp\UseCase\BaixarPacoteDoWhatsappUseCase;
use App\Whatsapp\UseCase\CriarPacoteDoWhatsappUseCase;
use App\Whatsapp\UseCase\ResponderConversaUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Zenstruck\Foundry\Test\Factories;

/**
 * Pacote de documentos (PR 2.6, spec whatsapp-api-oficial-1812 §3.6): link com token impossível de adivinhar, só o hash
 * no banco, prazo de 7 dias, mensagem pela fila; download público conta e entra na trilha; anexo indisponível fica fora.
 */
#[CoversClass(CriarPacoteDoWhatsappUseCase::class)]
#[CoversClass(BaixarPacoteDoWhatsappUseCase::class)]
#[CoversClass(LinkDeDownloadDoWhatsapp::class)]
#[CoversClass(ZipDoPacote::class)]
final class PacoteDoWhatsappTest extends KernelTestCase
{
    use CenarioDaExportacao;
    use CenarioDoWhatsapp;
    use Factories;

    private EntityManagerInterface $em;
    private Tenant $tenant;
    private ConversaDoWhatsapp $conversa;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        [$this->tenant] = $this->escritorioConectado('PN-PAC', 'WABA-PAC');
        $this->conversa = $this->conversaComOCliente();
    }

    #[TestDox('Criar: token de 64 hex só na URL, hash no banco, expira em 7 dias, trilha sem texto e mensagem literal na fila')]
    public function testCriar(): void
    {
        $a = $this->anexoGuardado($this->conversa, 'rg.pdf', 'conteudo-rg');
        $b = $this->anexoGuardado($this->conversa, 'cpf.pdf', 'conteudo-cpf');
        $primario = $this->usuario(primario: true);
        $antes = new \DateTimeImmutable();

        $criado = $this->criar()->executar($primario, $this->tenant, (int) $this->conversa->getId(), [(int) $b->getId(), (int) $a->getId(), (int) $a->getId()]);

        self::assertMatchesRegularExpression('#/pacote/whatsapp/[a-f0-9]{64}$#', $criado->url);
        self::assertStringStartsWith('http', $criado->url);
        $token = substr($criado->url, -64);
        $link = $this->link($token);
        self::assertNotNull($link);
        self::assertNotSame($token, $link->getTokenHash());
        self::assertSame(hash('sha256', $token), $link->getTokenHash());
        self::assertSame([(int) $a->getId(), (int) $b->getId()], $link->getAnexos());
        self::assertEqualsWithDelta($antes->modify('+7 days')->getTimestamp(), $link->getExpiraEm()->getTimestamp(), 5);
        self::assertSame(0, $link->getDownloads());

        $evento = $this->evento('pacote_enviado');
        self::assertSame(CategoriaDaTrilha::Responsavel, $evento?->getCategoria());
        self::assertSame(['link_id' => $link->getId(), 'anexos' => 2], $evento?->getDados());

        $mensagem = $this->em->find(MensagemDoWhatsapp::class, $criado->mensagemId);
        $protocolo = $this->conversa->getAtendimentoAtual()?->getProtocolo();
        self::assertSame(sprintf(CriarPacoteDoWhatsappUseCase::TEXTO, $protocolo) . "\n" . $criado->url, $mensagem?->getTexto());
        self::assertStringContainsString('Enviei os documentos em um pacote único, pelo link seguro abaixo. O acesso vale por 7 dias e registra a data do download. Pacote ', (string) $mensagem?->getTexto());
    }

    #[TestDox('Pedido inválido (422): nenhum anexo, mais de 50, anexo de outra conversa, anexo ainda sem arquivo')]
    public function testPedidosInvalidos(): void
    {
        $primario = $this->usuario(primario: true);
        $deOutraConversa = $this->anexoGuardado($this->conversaComOCliente('-1 hour', '5561977776666'), 'x.pdf', 'x');
        $semArquivo = new AnexoDoWhatsapp($this->tenant, $this->recebida($this->conversa, ''), 'midia-pendente', 'application/pdf', 'y.pdf');
        $this->em->persist($semArquivo);
        $this->em->flush();

        $casos = [
            PedidoDePacoteInvalido::NENHUM => [],
            PedidoDePacoteInvalido::DEMAIS => range(1, 51),
            PedidoDePacoteInvalido::INDISPONIVEL => [(int) $deOutraConversa->getId()],
        ];
        $casos[PedidoDePacoteInvalido::INDISPONIVEL . '#2'] = [(int) $semArquivo->getId()];
        foreach ($casos as $chave => $ids) {
            try {
                $this->criar()->executar($primario, $this->tenant, (int) $this->conversa->getId(), $ids);
                self::fail('Pedido inválido aceito: ' . $chave);
            } catch (PedidoDePacoteInvalido $e) {
                self::assertSame(explode('#', (string) $chave)[0], $e->chave);
            }
        }
        self::assertSame([], $this->links());
    }

    #[TestDox('Fora da janela de 24 horas: envio recusado e nenhum link fica no banco')]
    public function testEnvioRecusadoNaoDeixaLink(): void
    {
        $conversa = $this->conversaComOCliente('-25 hours', '5561988887777');
        $anexo = $this->anexoGuardado($conversa, 'rg.pdf', 'rg');

        try {
            $this->criar()->executar($this->usuario(primario: true), $this->tenant, (int) $conversa->getId(), [(int) $anexo->getId()]);
            self::fail('A guarda deveria recusar.');
        } catch (EnvioRecusado) {
        }

        self::assertSame([], $this->links());
        self::assertNull($this->evento('pacote_enviado'));
    }

    #[TestDox('Recusa DENTRO do responder, depois do flush do link: a transação desfaz o link e a trilha do pacote')]
    public function testRecusaDentroDoResponderDesfazOLink(): void
    {
        $anexo = $this->anexoGuardado($this->conversa, 'rg.pdf', 'rg');
        // A pré-checagem do pacote vê a janela aberta (agora); a guarda do responder roda dois dias depois e recusa.
        $criar = $this->criarComGuardas(new MockClock(), new MockClock('+2 days'));

        try {
            $criar->executar($this->usuario(primario: true), $this->tenant, (int) $this->conversa->getId(), [(int) $anexo->getId()]);
            self::fail('O responder deveria recusar.');
        } catch (EnvioRecusado) {
        }

        $conexao = static::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame(0, (int) $conexao->fetchOne('SELECT COUNT(*) FROM whatsapp_link_de_download WHERE tenant_id = ?', [$this->tenant->getId()]));
        self::assertSame(0, (int) $conexao->fetchOne("SELECT COUNT(*) FROM whatsapp_trilha WHERE tenant_id = ? AND acao = 'pacote_enviado'", [$this->tenant->getId()]));
    }

    #[TestDox('B4: colaborador que não vê a conversa não cria pacote')]
    public function testColaboradorQueNaoVe(): void
    {
        $anexo = $this->anexoGuardado($this->conversa, 'rg.pdf', 'rg');
        $this->conversa->assumirSeLivre($this->usuario(primario: false), new \DateTimeImmutable());
        $this->em->flush();

        $this->expectException(ConversaNaoEncontrada::class);
        $this->criar()->executar($this->usuario(primario: false), $this->tenant, (int) $this->conversa->getId(), [(int) $anexo->getId()]);
    }

    #[TestDox('Dois downloads: ZIP com os arquivos, downloads=2 e dois eventos pacote_baixado do "Contato"')]
    public function testDoisDownloads(): void
    {
        $a = $this->anexoGuardado($this->conversa, 'rg.pdf', 'conteudo-rg');
        $b = $this->anexoGuardado($this->conversa, 'cpf.pdf', 'conteudo-cpf');
        $token = $this->tokenDoPacote([(int) $a->getId(), (int) $b->getId()]);

        $primeiro = $this->baixar()->executar($token);
        $segundo = $this->baixar()->executar($token);

        self::assertSame(2, $primeiro->arquivos);
        self::assertSame('pacote-' . $this->conversa->getAtendimentoAtual()?->getProtocolo() . '.zip', $primeiro->nome);
        self::assertSame(['conteudo-cpf', 'conteudo-rg'], $this->conteudosDoZip($primeiro->arquivo->caminho()));
        $primeiro->arquivo->descartar();
        $segundo->arquivo->descartar();

        $link = $this->link($token);
        self::assertNotNull($link);
        $this->em->refresh($link);
        self::assertSame(2, $link->getDownloads());
        $eventos = $this->em->getRepository(EventoDaTrilhaDoWhatsapp::class)->findBy(['tenant' => $this->tenant, 'acao' => 'pacote_baixado']);
        self::assertCount(2, $eventos);
        foreach ($eventos as $evento) {
            self::assertSame(CategoriaDaTrilha::Download, $evento->getCategoria());
            self::assertSame(['link_id' => $link->getId()], $evento->getDados());
            self::assertSame('Contato', $evento->getPapel());
            self::assertNull($evento->getUsuario());
        }
    }

    #[TestDox('Anexo que deixou de estar disponível ou cujo arquivo sumiu fica fora do ZIP; sem nenhum, o link expirou')]
    public function testAnexoIndisponivelFicaFora(): void
    {
        $a = $this->anexoGuardado($this->conversa, 'rg.pdf', 'conteudo-rg');
        $b = $this->anexoGuardado($this->conversa, 'cpf.pdf', 'conteudo-cpf');
        $c = $this->anexoGuardado($this->conversa, 'cnh.pdf', 'conteudo-cnh');
        $token = $this->tokenDoPacote([(int) $a->getId(), (int) $b->getId(), (int) $c->getId()]);
        $b->falhar();
        $this->em->flush();
        static::getContainer()->get(ArmazenamentoDeArquivos::class)->excluir(ChavesDeWhatsapp::anexo($c));

        $entrega = $this->baixar()->executar($token);

        self::assertSame(['conteudo-rg'], $this->conteudosDoZip($entrega->arquivo->caminho()));
        $entrega->arquivo->descartar();

        $a->falhar();
        $this->em->flush();
        try {
            $this->baixar()->executar($token);
            self::fail('Sem arquivo nenhum o link vale como expirado.');
        } catch (PacoteIndisponivel $e) {
            self::assertTrue($e->expirado);
        }
    }

    #[TestDox('Link vencido: expirado, sem contar download; token desconhecido: não encontrado')]
    public function testExpiradoENaoEncontrado(): void
    {
        $a = $this->anexoGuardado($this->conversa, 'rg.pdf', 'conteudo-rg');
        $token = $this->tokenDoPacote([(int) $a->getId()]);
        $link = $this->link($token);
        self::assertNotNull($link);
        (new \ReflectionProperty(LinkDeDownloadDoWhatsapp::class, 'expiraEm'))->setValue($link, new \DateTimeImmutable('-1 minute'));
        $this->em->flush();

        try {
            $this->baixar()->executar($token);
            self::fail('Link vencido não entrega.');
        } catch (PacoteIndisponivel $e) {
            self::assertTrue($e->expirado);
        }
        self::assertNull($this->evento('pacote_baixado'));

        try {
            $this->baixar()->executar(str_repeat('a', 64));
            self::fail('Token desconhecido não entrega.');
        } catch (PacoteIndisponivel $e) {
            self::assertFalse($e->expirado);
        }
    }

    /** @param list<int> $ids */
    private function tokenDoPacote(array $ids): string
    {
        $criado = $this->criar()->executar($this->usuario(primario: true), $this->tenant, (int) $this->conversa->getId(), $ids);

        return substr($criado->url, -64);
    }

    /** @return list<string> conteúdos das entradas, em ordem alfabética */
    private function conteudosDoZip(string $caminho): array
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($caminho));
        $conteudos = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $conteudos[] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        sort($conteudos);

        return $conteudos;
    }

    private function link(string $token): ?LinkDeDownloadDoWhatsapp
    {
        return $this->em->getRepository(LinkDeDownloadDoWhatsapp::class)->findOneBy(['tokenHash' => hash('sha256', $token)]);
    }

    /** @return list<LinkDeDownloadDoWhatsapp> */
    private function links(): array
    {
        return $this->em->getRepository(LinkDeDownloadDoWhatsapp::class)->findBy(['tenant' => $this->tenant]);
    }

    private function evento(string $acao): ?EventoDaTrilhaDoWhatsapp
    {
        return $this->em->getRepository(EventoDaTrilhaDoWhatsapp::class)->findOneBy(['tenant' => $this->tenant, 'acao' => $acao], ['id' => 'DESC']);
    }

    /** O pacote com uma guarda (pré-checagem) e o responder com outra, cada uma no seu relógio. */
    private function criarComGuardas(ClockInterface $doPacote, ClockInterface $doResponder): CriarPacoteDoWhatsappUseCase
    {
        $c = static::getContainer();
        $guarda = static fn (ClockInterface $relogio): GuardaDeEnvioDoWhatsapp => new GuardaDeEnvioDoWhatsapp($c->get(MensagemDoWhatsappRepository::class), $c->get(ConexaoWhatsappRepository::class), $relogio);
        $responder = new ResponderConversaUseCase($this->em, $c->get(ConversaDoWhatsappRepository::class), $c->get(VisibilidadeDasConversas::class), $guarda($doResponder), $c->get(TrilhaDoWhatsapp::class), $c->get(PapelNaTrilha::class), $c->get(MessageBusInterface::class), $doResponder);

        return new CriarPacoteDoWhatsappUseCase(
            $this->em,
            $c->get(ConversaDoWhatsappRepository::class),
            $c->get(AnexoDoWhatsappRepository::class),
            $c->get(VisibilidadeDasConversas::class),
            $guarda($doPacote),
            $responder,
            $c->get(TrilhaDoWhatsapp::class),
            $c->get(PapelNaTrilha::class),
            $c->get(UrlGeneratorInterface::class),
            $doPacote,
        );
    }

    private function criar(): CriarPacoteDoWhatsappUseCase
    {
        return static::getContainer()->get(CriarPacoteDoWhatsappUseCase::class);
    }

    private function baixar(): BaixarPacoteDoWhatsappUseCase
    {
        return static::getContainer()->get(BaixarPacoteDoWhatsappUseCase::class);
    }
}
