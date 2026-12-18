<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Cliente\Exception\SemPermissaoParaEditarClienteException;
use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Tenant\Tenant;
use App\Entity\Permission\Permission;
use App\Entity\Tenant\TenantRole;
use App\Entity\Tenant\TenantRolePermission;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Shared\Armazenamento\FonteDeConteudo;
use App\Shared\Armazenamento\MaterializadorDeArquivo;
use App\Shared\Telefone\TelefoneE164;
use App\Tests\Factory\Auth\UserFactory;
use App\Tests\Factory\Pasta\PastaFactory;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Tests\Whatsapp\Falso\ClienteDaMetaFalso;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\AtendimentoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\EventoDaTrilhaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\DirecaoDaMensagem;
use App\Whatsapp\Enum\SituacaoDaMensagem;
use App\Whatsapp\Enum\SituacaoDoAnexo;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\MensagemNaoEncontrada;
use App\Whatsapp\Exception\SoOPrimarioApagaAsMensagens;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\Service\GuardaDeEnvioDoWhatsapp;
use App\Whatsapp\Service\MensagemNaCentral;
use App\Whatsapp\Service\SaidaDaCentral;
use App\Whatsapp\UseCase\ApagarMensagemDaCentralUseCase;
use App\Whatsapp\UseCase\ApagarMensagensDoContatoUseCase;
use App\Whatsapp\UseCase\EncaminharMensagensDaCentralUseCase;
use App\Whatsapp\UseCase\EnviarArquivosDaCentralUseCase;
use App\Whatsapp\UseCase\EnviarContatoDaCentralUseCase;
use App\Whatsapp\UseCase\EnviarMensagemDoWhatsappUseCase;
use App\Whatsapp\UseCase\MarcarMensagemDaCentralUseCase;
use App\Whatsapp\UseCase\SalvarContatoRecebidoUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Zenstruck\Foundry\Test\Factories;

/**
 * As ações da mensagem na central (PR 2.4a): enviar arquivos em fila, enviar contato, encaminhar, importante, destacar,
 * "Apagar aqui, para a equipe", apagar o arquivo e apagar as mensagens de um contato a pedido dele (B6). Banco e
 * armazenamento de verdade; só a Meta é falsa.
 */
#[CoversClass(EnviarArquivosDaCentralUseCase::class)]
#[CoversClass(EnviarContatoDaCentralUseCase::class)]
#[CoversClass(EncaminharMensagensDaCentralUseCase::class)]
#[CoversClass(MarcarMensagemDaCentralUseCase::class)]
#[CoversClass(SalvarContatoRecebidoUseCase::class)]
#[CoversClass(ApagarMensagemDaCentralUseCase::class)]
#[CoversClass(ApagarMensagensDoContatoUseCase::class)]
#[CoversClass(SaidaDaCentral::class)]
#[CoversClass(MensagemNaCentral::class)]
#[CoversClass(EnviarMensagemDoWhatsappUseCase::class)]
#[CoversClass(MensagemDoWhatsappRepository::class)]
final class MensagensDaCentralTest extends KernelTestCase
{
    use CenarioDoWhatsapp;
    use Factories;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private EntityManagerInterface $em;
    private ClienteDaMetaFalso $meta;
    private Tenant $tenant;
    private ConversaDoWhatsapp $conversa;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->meta = new ClienteDaMetaFalso();
        [$this->tenant] = $this->escritorioConectado('PN-MSG', 'WABA-MSG');
        $this->conversa = $this->conversaComOCliente('5561999998888');
    }

    #[TestDox('Enviar dois arquivos: duas mensagens pendentes em ordem, legenda só no primeiro, arquivos guardados, trilha e fila')]
    public function testEnviarArquivosEmFila(): void
    {
        $usuario = $this->usuario(primario: false);

        $mensagens = $this->servico(EnviarArquivosDaCentralUseCase::class)->executar(
            $usuario,
            $this->tenant,
            (int) $this->conversa->getId(),
            [$this->pdf('peticao.pdf'), $this->png('foto.png')],
            '  Segue a petição  ',
        );

        self::assertCount(2, $mensagens);
        [$documento, $imagem] = $mensagens;
        self::assertSame(TipoDeMensagem::Documento, $documento->getTipo());
        self::assertSame('Segue a petição', $documento->getTexto());
        self::assertSame(TipoDeMensagem::Imagem, $imagem->getTipo());
        self::assertNull($imagem->getTexto(), 'a legenda vai só no primeiro');
        self::assertLessThan($imagem->getMomento(), $documento->getMomento());
        self::assertSame(SituacaoDaMensagem::Pendente, $documento->getSituacao());
        self::assertSame('Foto', $this->conversa->getUltimaMensagemResumo(), 'a lista mostra o último envio');
        self::assertSame($usuario, $this->conversa->getResponsavel(), 'quem envia assume a conversa livre');

        $anexo = $this->anexoDe($documento);
        self::assertSame(SituacaoDoAnexo::Disponivel, $anexo->getSituacao());
        self::assertSame('peticao.pdf', $anexo->getNomeOriginal());
        self::assertSame('application/pdf', $anexo->getMime());
        self::assertTrue($this->armazenamento()->existe(ChavesDeWhatsapp::anexo($anexo)));

        $trilha = $this->evento('arquivos_enviados');
        self::assertSame(CategoriaDaTrilha::Envio, $trilha?->getCategoria());
        self::assertSame(['mensagem_ids' => [$documento->getId(), $imagem->getId()], 'quantidade' => 2], $trilha?->getDados(), 'sem nome de arquivo nem legenda');
        self::assertCount(2, $this->fila()->getSent());

        $this->worker()->executar((int) $documento->getId());
        $this->worker()->executar((int) $imagem->getId());
        self::assertCount(2, $this->meta->midiasSubidas);
        self::assertSame(['document', 'image'], array_column($this->meta->midiasEnviadas, 'tipo'));
        self::assertSame('peticao.pdf', $this->meta->midiasEnviadas[0]['nome']);
        self::assertSame('Segue a petição', $this->meta->midiasEnviadas[0]['legenda']);
        self::assertSame('5561999998888', $this->meta->midiasEnviadas[0]['para']);
        self::assertStringStartsWith('%PDF-', $this->meta->midiasSubidas[0]['bytes']);
        $recarregado = $this->recarregar($documento);
        self::assertSame(SituacaoDaMensagem::Enviada, $recarregado->getSituacao());
        self::assertSame('midia.subida.1', $this->anexoDe($recarregado)->getMediaIdMeta(), 'o id da Meta fica para reenviar sem subir de novo');
    }

    #[TestDox('Arquivo recusado (formato, quantidade): nada gravado, nada no armazenamento')]
    public function testArquivoRecusado(): void
    {
        $usuario = $this->usuario(primario: true);
        $enviar = $this->servico(EnviarArquivosDaCentralUseCase::class);

        try {
            $enviar->executar($usuario, $this->tenant, (int) $this->conversa->getId(), [$this->arquivo('script.pdf', "#!/bin/sh\necho oi\n" . str_repeat('x', 300))]);
            self::fail('O formato deveria ser recusado.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('Formato não aceito', $e->getMessage());
        }

        $seis = array_map(fn (int $i): UploadedFile => $this->pdf('p' . $i . '.pdf'), range(1, 6));
        try {
            $enviar->executar($usuario, $this->tenant, (int) $this->conversa->getId(), $seis);
            self::fail('Seis arquivos deveriam ser recusados.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Envie no máximo 5 arquivos por vez.', $e->getMessage());
        }

        try {
            $enviar->executar($usuario, $this->tenant, (int) $this->conversa->getId(), [new UploadedFile((string) tempnam(sys_get_temp_dir(), 'wa24-'), 'grande.pdf', null, \UPLOAD_ERR_INI_SIZE, true)]);
            self::fail('O arquivo acima do limite do PHP deveria ser recusado.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('O documento deve ter no máximo 60 MB.', $e->getMessage(), 'tentar de novo não resolve: a frase é a do limite');
        }

        self::assertSame([], $this->mensagensDe($this->conversa, DirecaoDaMensagem::Saida));
    }

    #[TestDox('Enviar contato: o cartão da pessoa de outra conversa visível; contato sem telefone é recusado')]
    public function testEnviarContato(): void
    {
        $usuario = $this->usuario(primario: true);
        $outra = $this->conversaComOCliente('5561977776666');
        $outra->getContato()->atualizarDoWhatsapp('João Lima', TelefoneE164::deDigitos('5561977776666'), null);
        $this->em->flush();

        $mensagem = $this->servico(EnviarContatoDaCentralUseCase::class)->executar($usuario, $this->tenant, (int) $this->conversa->getId(), (int) $outra->getId());

        self::assertSame(TipoDeMensagem::Contato, $mensagem->getTipo());
        self::assertSame([['nome' => 'João Lima', 'telefones' => ['+5561977776666']]], $mensagem->getContatoCompartilhado());
        self::assertSame('Contato: João Lima', $this->conversa->getUltimaMensagemResumo());
        self::assertSame(['mensagem_ids' => [$mensagem->getId()], 'contato_id' => $outra->getContato()->getId()], $this->evento('contato_enviado')?->getDados());

        $this->worker()->executar((int) $mensagem->getId());
        self::assertCount(1, $this->meta->contatosEnviados);
        self::assertSame(SituacaoDaMensagem::Enviada, $this->recarregar($mensagem)->getSituacao());

        $semTelefone = $this->conversaComOCliente(null);
        $this->expectException(\InvalidArgumentException::class);
        $this->servico(EnviarContatoDaCentralUseCase::class)->executar($usuario, $this->tenant, (int) $this->conversa->getId(), (int) $semTelefone->getId());
    }

    #[TestDox('Encaminhar: texto com "Encaminhado:", arquivo numa cópia própria, ordem original e trilha nas duas conversas')]
    public function testEncaminhar(): void
    {
        $usuario = $this->usuario(primario: true);
        $destino = $this->conversaComOCliente('5561955554444');
        $texto = $this->recebida($this->conversa, 'Segue o RG', '-30 minutes');
        $documento = $this->documentoRecebido($this->conversa, '-20 minutes');

        $novas = $this->servico(EncaminharMensagensDaCentralUseCase::class)->executar(
            $usuario,
            $this->tenant,
            [(int) $documento->getId(), (int) $texto->getId()],
            (int) $destino->getId(),
        );

        self::assertCount(2, $novas);
        self::assertSame('Encaminhado: Segue o RG', $novas[0]->getTexto(), 'na ordem em que aconteceram');
        self::assertSame($texto, $novas[0]->getEncaminhadaDe());
        self::assertSame(TipoDeMensagem::Documento, $novas[1]->getTipo());
        self::assertSame($destino, $novas[1]->getConversa());
        $original = $this->anexoDe($documento);
        $copia = $this->anexoDe($novas[1]);
        self::assertNotSame($original->getChave(), $copia->getChave(), 'cópia própria: apagar um não apaga o outro');
        self::assertSame('rg.pdf', $copia->getNomeOriginal());
        self::assertSame($this->armazenamento()->ler(ChavesDeWhatsapp::anexo($original)), $this->armazenamento()->ler(ChavesDeWhatsapp::anexo($copia)));

        $paraDestino = $this->evento('mensagens_encaminhadas');
        self::assertSame(CategoriaDaTrilha::Encaminhamento, $paraDestino?->getCategoria());
        self::assertSame($destino->getId(), $paraDestino?->getConversaRef());
        $naOrigem = $this->evento('mensagens_encaminhadas_para');
        self::assertSame($this->conversa->getId(), $naOrigem?->getConversaRef());
        self::assertSame(['mensagem_ids' => [$texto->getId(), $documento->getId()], 'para_conversa_id' => $destino->getId()], $naOrigem?->getDados());
    }

    #[TestDox('Encaminhar recusa nota interna e mensagem de conversa que a pessoa não vê')]
    public function testEncaminharRecusa(): void
    {
        $primario = $this->usuario(primario: true);
        $colaborador = $this->usuario(primario: false);
        $destino = $this->conversaComOCliente('5561955554444');
        $nota = MensagemDoWhatsapp::nota($this->conversa, null, 'Cliente difícil', $primario, new \DateTimeImmutable());
        $this->em->persist($nota);
        $this->em->flush();

        try {
            $this->servico(EncaminharMensagensDaCentralUseCase::class)->executar($primario, $this->tenant, [(int) $nota->getId()], (int) $destino->getId());
            self::fail('Nota interna não se encaminha.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Esta mensagem não pode ser encaminhada.', $e->getMessage());
        }

        $deOutro = $this->conversaComOCliente('5561944443333');
        $deOutro->assumirSeLivre($this->usuario(primario: false), new \DateTimeImmutable());
        $alheia = $this->recebida($deOutro, 'Sigiloso', '-5 minutes');
        $this->expectException(MensagemNaoEncontrada::class);
        $this->servico(EncaminharMensagensDaCentralUseCase::class)->executar($colaborador, $this->tenant, [(int) $alheia->getId()], (int) $destino->getId());
    }

    #[TestDox('Importante e destaque: ligam e desligam; mensagem apagada não ganha marca')]
    public function testMarcar(): void
    {
        $usuario = $this->usuario(primario: true);
        $mensagem = $this->recebida($this->conversa, 'Prazo amanhã', '-10 minutes');
        $marcar = $this->servico(MarcarMensagemDaCentralUseCase::class);

        $marcar->importante($usuario, $this->tenant, (int) $mensagem->getId(), true);
        $marcar->destacar($usuario, $this->tenant, (int) $mensagem->getId(), true);
        self::assertTrue($mensagem->isImportante());
        self::assertTrue($mensagem->isDestacada());
        $marcar->destacar($usuario, $this->tenant, (int) $mensagem->getId(), false);
        self::assertFalse($this->recarregar($mensagem)->isDestacada());

        $this->servico(ApagarMensagemDaCentralUseCase::class)->mensagem($usuario, $this->tenant, (int) $mensagem->getId());
        $this->expectException(\InvalidArgumentException::class);
        $marcar->importante($usuario, $this->tenant, (int) $mensagem->getId(), true);
    }

    #[TestDox('Apagar aqui, para a equipe: conteúdo, estrela e arquivo somem (inclusive do armazenamento); trilha sem texto')]
    public function testApagarMensagem(): void
    {
        $usuario = $this->usuario(primario: true);
        $documento = $this->documentoRecebido($this->conversa, '-10 minutes');
        $documento->marcarImportante(true);
        $this->em->flush();
        $chave = ChavesDeWhatsapp::anexo($this->anexoDe($documento));

        $this->servico(ApagarMensagemDaCentralUseCase::class)->mensagem($usuario, $this->tenant, (int) $documento->getId());

        $apagada = $this->recarregar($documento);
        self::assertTrue($apagada->estaApagada());
        self::assertNull($apagada->getTexto());
        self::assertFalse($apagada->isImportante());
        self::assertSame($usuario->getId(), $apagada->getApagadaPor()?->getId());
        $anexo = $this->anexoDe($apagada);
        self::assertSame(SituacaoDoAnexo::Apagado, $anexo->getSituacao());
        self::assertNull($anexo->getChave());
        self::assertNull($anexo->getNomeOriginal());
        self::assertFalse($this->armazenamento()->existe($chave), 'o arquivo sai do armazenamento depois do commit');
        $trilha = $this->evento('mensagem_apagada');
        self::assertSame(CategoriaDaTrilha::Apagamento, $trilha?->getCategoria());
        self::assertSame(['mensagem_id' => $documento->getId(), 'com_arquivo' => true], $trilha?->getDados());
    }

    #[TestDox('Apagar a mensagem pendente antes da fila: o worker não envia')]
    public function testApagadaAntesDoEnvio(): void
    {
        $usuario = $this->usuario(primario: true);
        [$mensagem] = $this->servico(EnviarArquivosDaCentralUseCase::class)->executar($usuario, $this->tenant, (int) $this->conversa->getId(), [$this->pdf('a.pdf')]);
        $this->servico(ApagarMensagemDaCentralUseCase::class)->mensagem($usuario, $this->tenant, (int) $mensagem->getId());

        $this->worker()->executar((int) $mensagem->getId());

        $recarregada = $this->recarregar($mensagem);
        self::assertSame(SituacaoDaMensagem::Falha, $recarregada->getSituacao());
        self::assertSame(EnviarMensagemDoWhatsappUseCase::APAGADA, $recarregada->getErroTexto());
        self::assertSame([], $this->meta->midiasEnviadas);
    }

    #[TestDox('Apagar só o arquivo: a mensagem fica, a nota do desenho entra e o arquivo sai do armazenamento')]
    public function testApagarArquivo(): void
    {
        $usuario = $this->usuario(primario: true);
        $documento = $this->documentoRecebido($this->conversa, '-10 minutes');
        $chave = ChavesDeWhatsapp::anexo($this->anexoDe($documento));

        $this->servico(ApagarMensagemDaCentralUseCase::class)->arquivo($usuario, $this->tenant, (int) $documento->getId());

        self::assertFalse($this->recarregar($documento)->estaApagada());
        self::assertFalse($this->armazenamento()->existe($chave));
        $notas = $this->mensagensDe($this->conversa, DirecaoDaMensagem::Nota);
        self::assertCount(1, $notas);
        self::assertSame('Arquivo rg.pdf apagado da conversa.', $notas[0]->getTexto());
        self::assertSame(['mensagem_id' => $documento->getId(), 'com_arquivo' => true], $this->evento('arquivo_apagado')?->getDados());
    }

    #[TestDox('Na conversa aberta de outro responsável, o colaborador não apaga (V4)')]
    public function testColaboradorNaoApagaNaConversaDeOutro(): void
    {
        $dono = $this->usuario(primario: false);
        $colaborador = $this->usuario(primario: false);
        $mensagem = $this->recebida($this->conversa, 'Oi', '-1 minute');
        $this->conversa->assumirSeLivre($dono, new \DateTimeImmutable());
        $this->em->flush();

        $this->expectException(MensagemNaoEncontrada::class);
        $this->servico(ApagarMensagemDaCentralUseCase::class)->mensagem($colaborador, $this->tenant, (int) $mensagem->getId());
    }

    #[TestDox('O primário entra na conversa aberta de outro responsável e apaga')]
    public function testPrimarioApagaNaConversaDeOutro(): void
    {
        $dono = $this->usuario(primario: false);
        $mensagem = $this->recebida($this->conversa, 'Oi', '-1 minute');
        $this->conversa->assumirSeLivre($dono, new \DateTimeImmutable());
        $this->em->flush();

        $this->servico(ApagarMensagemDaCentralUseCase::class)->mensagem($this->usuario(primario: true), $this->tenant, (int) $mensagem->getId());

        self::assertTrue($this->recarregar($mensagem)->estaApagada());
    }

    #[TestDox('B6: só o primário apaga as mensagens de um contato; tudo some, inclusive notas e arquivos; fica a trilha')]
    public function testApagarMensagensDoContato(): void
    {
        $primario = $this->usuario(primario: true);
        $colaborador = $this->usuario(primario: false);
        $this->recebida($this->conversa, 'Meu CPF é 123', '-30 minutes');
        $documento = $this->documentoRecebido($this->conversa, '-20 minutes');
        $chave = ChavesDeWhatsapp::anexo($this->anexoDe($documento));
        $this->em->persist(MensagemDoWhatsapp::nota($this->conversa, null, 'Cliente pediu sigilo', $primario, new \DateTimeImmutable('-10 minutes')));
        $outraConversa = $this->conversaComOCliente('5561933332222');
        $deOutroContato = $this->recebida($outraConversa, 'Não apaga', '-5 minutes');
        $this->em->flush();
        $apagar = $this->servico(ApagarMensagensDoContatoUseCase::class);

        try {
            $apagar->executar($colaborador, $this->tenant, (int) $this->conversa->getId());
            self::fail('Só o primário apaga.');
        } catch (SoOPrimarioApagaAsMensagens) {
        }

        $apagadas = $apagar->executar($primario, $this->tenant, (int) $this->conversa->getId());

        self::assertSame(['mensagens' => 3, 'arquivos' => 1], $apagadas);
        $daConversa = $this->em->getRepository(MensagemDoWhatsapp::class)->findBy(['conversa' => $this->conversa->getId()]);
        self::assertCount(3, $daConversa);
        foreach ($daConversa as $mensagem) {
            $this->em->refresh($mensagem);
            self::assertTrue($mensagem->estaApagada());
            self::assertNull($mensagem->getTexto());
        }
        self::assertFalse($this->armazenamento()->existe($chave));
        self::assertSame(SituacaoDoAnexo::Apagado, $this->anexoDe($this->recarregar($documento))->getSituacao());
        self::assertNull($this->recarregarConversa()->getUltimaMensagemResumo());
        self::assertSame('Não apaga', $this->recarregar($deOutroContato)->getTexto(), 'só a conversa do contato');
        $trilha = $this->evento('mensagens_do_contato_apagadas');
        self::assertSame(CategoriaDaTrilha::Apagamento, $trilha?->getCategoria());
        self::assertSame(['a_pedido_do_contato' => true, 'mensagens' => 3, 'arquivos' => 1], $trilha?->getDados());
    }

    #[TestDox('B6 também apaga as cópias encaminhadas a outra conversa e a lista dela deixa de mostrar o texto')]
    public function testApagarMensagensDoContatoAlcancaAsCopias(): void
    {
        $primario = $this->usuario(primario: true);
        $destino = $this->conversaComOCliente('5561922221111');
        $texto = $this->recebida($this->conversa, 'Meu endereço é X', '-30 minutes');
        $documento = $this->documentoRecebido($this->conversa, '-20 minutes');
        $copias = $this->servico(EncaminharMensagensDaCentralUseCase::class)->executar($primario, $this->tenant, [(int) $texto->getId(), (int) $documento->getId()], (int) $destino->getId());
        $chaveDaCopia = ChavesDeWhatsapp::anexo($this->anexoDe($copias[1]));
        $daOutraPessoa = $this->recebida($destino, 'Fica', '-50 minutes');

        $apagadas = $this->servico(ApagarMensagensDoContatoUseCase::class)->executar($primario, $this->tenant, (int) $this->conversa->getId());

        self::assertSame(['mensagens' => 4, 'arquivos' => 2], $apagadas, 'as duas originais e as duas cópias');
        foreach ($copias as $copia) {
            self::assertTrue($this->recarregar($copia)->estaApagada());
            self::assertNull($copia->getTexto());
        }
        self::assertFalse($this->armazenamento()->existe($chaveDaCopia), 'o arquivo copiado também sai do armazenamento');
        self::assertSame('Fica', $this->recarregar($daOutraPessoa)->getTexto(), 'o que a outra pessoa mandou fica');
        $this->em->refresh($destino);
        self::assertSame(ConversaDoWhatsapp::RESUMO_DA_APAGADA, $destino->getUltimaMensagemResumo(), 'a lista da outra conversa não mostra a cópia');
    }

    #[TestDox('Apagar a última mensagem: a lista mostra "Mensagem apagada", não o texto')]
    public function testApagarAUltimaTiraOResumo(): void
    {
        $usuario = $this->usuario(primario: true);
        $momento = new \DateTimeImmutable('-1 minute');
        $mensagem = $this->recebida($this->conversa, 'Senha 1234', '-1 minute');
        $this->conversa->receberDoCliente($momento, 'Senha 1234');
        $this->em->flush();

        $this->servico(ApagarMensagemDaCentralUseCase::class)->mensagem($usuario, $this->tenant, (int) $mensagem->getId());

        self::assertSame(ConversaDoWhatsapp::RESUMO_DA_APAGADA, $this->recarregarConversa()->getUltimaMensagemResumo());
    }

    #[TestDox('Aviso do sistema não se apaga')]
    public function testAvisoDoSistemaNaoSeApaga(): void
    {
        $momento = new \DateTimeImmutable('-2 minutes');
        $aviso = MensagemDoWhatsapp::recebida($this->conversa, $this->conversa->getAtendimentoAtual(), 'wamid.' . uniqid(), TipoDeMensagem::Sistema, 'Aviso', $momento, $momento);
        $this->em->persist($aviso);
        $this->em->flush();

        $this->expectExceptionObject(new \InvalidArgumentException('Aviso do sistema não pode ser apagado.'));
        $this->servico(ApagarMensagemDaCentralUseCase::class)->mensagem($this->usuario(primario: true), $this->tenant, (int) $aviso->getId());
    }

    #[TestDox('V4 pela pasta: quem vê a conversa de outro pela pasta lê, mas não apaga nem marca')]
    public function testQuemVePelaPastaNaoMuda(): void
    {
        $dono = $this->usuario(primario: false);
        $colega = $this->usuario(primario: false, permissoes: ['modules.pastas.view', 'resources.pasta.view']);
        $pasta = PastaFactory::createOne(['tenant' => $this->tenant])->_real();
        $mensagem = $this->recebida($this->conversa, 'Oi', '-1 minute');
        $this->conversa->assumirSeLivre($dono, new \DateTimeImmutable());
        $this->em->flush();
        $this->em->getConnection()->executeStatement('UPDATE whatsapp_conversa SET pasta_id = ? WHERE id = ?', [$pasta->getId(), $this->conversa->getId()]);
        $this->recarregarConversa();

        $visivel = $this->servico(MensagemNaCentral::class)->visivel($colega, $this->tenant, (int) $mensagem->getId());
        self::assertSame($mensagem->getId(), $visivel->getId(), 'pela pasta ela vê');

        try {
            $this->servico(MarcarMensagemDaCentralUseCase::class)->importante($colega, $this->tenant, (int) $mensagem->getId(), true);
            self::fail('Não marca na conversa de outro.');
        } catch (ConversaDeOutroResponsavel) {
        }
        $this->expectException(ConversaDeOutroResponsavel::class);
        $this->servico(ApagarMensagemDaCentralUseCase::class)->mensagem($colega, $this->tenant, (int) $mensagem->getId());
    }

    #[TestDox('Encaminhar no mesmo segundo: a ordem vem do banco (momento, depois id), não da ordem pedida')]
    public function testEncaminharNoMesmoSegundoSegueOId(): void
    {
        $usuario = $this->usuario(primario: true);
        $destino = $this->conversaComOCliente('5561911110000');
        $primeira = $this->recebida($this->conversa, 'Primeira', '2026-12-18 10:00:00');
        $segunda = $this->recebida($this->conversa, 'Segunda', '2026-12-18 10:00:00');

        $novas = $this->servico(EncaminharMensagensDaCentralUseCase::class)->executar($usuario, $this->tenant, [(int) $segunda->getId(), (int) $primeira->getId()], (int) $destino->getId());

        self::assertSame(['Encaminhado: Primeira', 'Encaminhado: Segunda'], array_map(static fn (MensagemDoWhatsapp $m): ?string => $m->getTexto(), $novas));
    }

    #[TestDox('O arquivo apagado enquanto subia para a Meta não ganha o id dela e não é enviado')]
    public function testArquivoApagadoDuranteASubida(): void
    {
        $usuario = $this->usuario(primario: true);
        [$mensagem] = $this->servico(EnviarArquivosDaCentralUseCase::class)->executar($usuario, $this->tenant, (int) $this->conversa->getId(), [$this->pdf('a.pdf')]);
        $this->meta->aoSubir = fn () => $this->servico(ApagarMensagemDaCentralUseCase::class)->arquivo($usuario, $this->tenant, (int) $mensagem->getId());

        $this->worker()->executar((int) $mensagem->getId());

        self::assertCount(1, $this->meta->midiasSubidas);
        self::assertSame([], $this->meta->midiasEnviadas);
        $anexo = $this->anexoDe($this->recarregar($mensagem));
        self::assertSame(SituacaoDoAnexo::Apagado, $anexo->getSituacao());
        self::assertNull($anexo->getMediaIdMeta(), 'a limpeza do apagamento não é desfeita');
        self::assertSame(SituacaoDaMensagem::Falha, $mensagem->getSituacao());
    }

    #[TestDox('Original apagado enquanto as cópias subiam: nada se grava e a cópia do arquivo sai do armazenamento')]
    public function testOriginalApagadoDuranteOEncaminhamento(): void
    {
        $usuario = $this->usuario(primario: true);
        $destino = $this->conversaComOCliente('5561900001111');
        $documento = $this->documentoRecebido($this->conversa, '-10 minutes');
        $antes = $this->arquivosDoEscritorio();
        // Outra requisição apagou no banco; esta ainda tem a mensagem carregada como estava.
        $this->em->getConnection()->executeStatement('UPDATE whatsapp_mensagem SET apagada_em = NOW() WHERE id = ?', [$documento->getId()]);

        try {
            $this->servico(EncaminharMensagensDaCentralUseCase::class)->executar($usuario, $this->tenant, [(int) $documento->getId()], (int) $destino->getId());
            self::fail('O original apagado não se encaminha.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Esta mensagem não pode ser encaminhada.', $e->getMessage());
        }

        self::assertSame([], $this->mensagensDe($destino, DirecaoDaMensagem::Saida));
        self::assertSame($antes, $this->arquivosDoEscritorio(), 'a cópia do arquivo não fica órfã');
        self::assertNull($this->evento('mensagens_encaminhadas'));
    }

    #[TestDox('Marcar uma mensagem que o B6 apagou em lote (entidade velha na memória) é recusado')]
    public function testMarcarDepoisDoApagamentoEmLote(): void
    {
        $mensagem = $this->recebida($this->conversa, 'Prazo', '-5 minutes');
        $this->em->getConnection()->executeStatement('UPDATE whatsapp_mensagem SET apagada_em = NOW(), texto = NULL WHERE id = ?', [$mensagem->getId()]);

        $this->expectExceptionObject(new \InvalidArgumentException('Esta mensagem foi apagada.'));
        $this->servico(MarcarMensagemDaCentralUseCase::class)->importante($this->usuario(primario: true), $this->tenant, (int) $mensagem->getId(), true);
    }

    #[TestDox('Apagar o arquivo de uma cópia encaminhada: a nota não repete o nome do arquivo do outro contato')]
    public function testApagarArquivoDaCopia(): void
    {
        $usuario = $this->usuario(primario: true);
        $destino = $this->conversaComOCliente('5561900002222');
        $documento = $this->documentoRecebido($this->conversa, '-10 minutes');
        [$copia] = $this->servico(EncaminharMensagensDaCentralUseCase::class)->executar($usuario, $this->tenant, [(int) $documento->getId()], (int) $destino->getId());

        $this->servico(ApagarMensagemDaCentralUseCase::class)->arquivo($usuario, $this->tenant, (int) $copia->getId());

        $notas = $this->mensagensDe($destino, DirecaoDaMensagem::Nota);
        self::assertCount(1, $notas);
        self::assertSame(ApagarMensagemDaCentralUseCase::NOTA_DO_ARQUIVO_ENCAMINHADO_APAGADO, $notas[0]->getTexto());
    }

    #[TestDox('Salvar no sistema (F63): o cartão recebido vira cliente, com nota na conversa e trilha sem nome nem número')]
    public function testSalvarContatoRecebido(): void
    {
        $primario = $this->usuario(primario: true);
        $momento = new \DateTimeImmutable('-3 minutes');
        $cartao = MensagemDoWhatsapp::recebida($this->conversa, $this->conversa->getAtendimentoAtual(), 'wamid.' . uniqid(), TipoDeMensagem::Contato, null, $momento, $momento, null, [['nome' => 'João da Silva', 'telefones' => ['+55 61 98888-7777']]]);
        $this->em->persist($cartao);
        $this->em->flush();

        $cliente = $this->servico(SalvarContatoRecebidoUseCase::class)->executar($primario, $this->tenant, (int) $cartao->getId());

        self::assertSame('JOÃO DA SILVA', $cliente->getNomeExibicao(), 'o cadastro guarda o nome em maiúsculas, como os outros');
        self::assertSame('+5561988887777', $cliente->getTelefoneCelular());
        self::assertSame('+5561988887777', $cliente->getWhatsapp());
        self::assertSame($this->tenant->getId(), $cliente->getTenant()?->getId());
        $notas = $this->mensagensDe($this->conversa, DirecaoDaMensagem::Nota);
        self::assertCount(1, $notas);
        self::assertSame('Contato salvo no sistema: João da Silva, +5561988887777.', $notas[0]->getTexto());
        self::assertSame(['mensagem_id' => $cartao->getId(), 'cliente_id' => $cliente->getId()], $this->evento('contato_salvo_no_sistema')?->getDados());
    }

    #[TestDox('Salvar no sistema: sem a permissão de criar cliente é recusado; mensagem que não é cartão também')]
    public function testSalvarContatoRecusado(): void
    {
        $momento = new \DateTimeImmutable('-3 minutes');
        $cartao = MensagemDoWhatsapp::recebida($this->conversa, $this->conversa->getAtendimentoAtual(), 'wamid.' . uniqid(), TipoDeMensagem::Contato, null, $momento, $momento, null, [['nome' => 'João', 'telefones' => ['+5561988887777']]]);
        $this->em->persist($cartao);
        $this->em->flush();
        $salvar = $this->servico(SalvarContatoRecebidoUseCase::class);

        try {
            $salvar->executar($this->usuario(primario: false), $this->tenant, (int) $cartao->getId());
            self::fail('Sem permissão de cliente não cria.');
        } catch (SemPermissaoParaEditarClienteException) {
        }

        $texto = $this->recebida($this->conversa, 'Oi', '-1 minute');
        $this->expectExceptionObject(new \InvalidArgumentException('Esta mensagem não traz um contato para salvar.'));
        $salvar->executar($this->usuario(primario: false, permissoes: [SalvarContatoRecebidoUseCase::CAPACIDADE]), $this->tenant, (int) $texto->getId());
    }

    #[TestDox('Salvar no sistema: telefone do cartão sem o 55 vira o do Brasil; sem DDD é recusado')]
    public function testSalvarContatoNormalizaOTelefone(): void
    {
        $momento = new \DateTimeImmutable('-3 minutes');
        $cartao = MensagemDoWhatsapp::recebida($this->conversa, $this->conversa->getAtendimentoAtual(), 'wamid.' . uniqid(), TipoDeMensagem::Contato, null, $momento, $momento, null, [
            ['nome' => 'Ana', 'telefones' => ['(61) 98888-7777']],
            ['nome' => 'Bia', 'telefones' => ['98888-7777']],
        ]);
        $this->em->persist($cartao);
        $this->em->flush();
        $salvar = $this->servico(SalvarContatoRecebidoUseCase::class);
        $quem = $this->usuario(primario: false, permissoes: [SalvarContatoRecebidoUseCase::CAPACIDADE]);

        $cliente = $salvar->executar($quem, $this->tenant, (int) $cartao->getId(), 0);
        self::assertSame('+5561988887777', $cliente->getTelefoneCelular());

        $this->expectExceptionObject(new \InvalidArgumentException(SalvarContatoRecebidoUseCase::TELEFONE_INCOMPLETO));
        $salvar->executar($quem, $this->tenant, (int) $cartao->getId(), 1);
    }

    #[TestDox('B6: conversa de outro escritório não existe')]
    public function testApagarMensagensDeOutroEscritorio(): void
    {
        [$outro] = $this->escritorioConectado('PN-OUTRO', 'WABA-OUTRO');
        $primarioDoOutro = $this->usuario(primario: true, tenant: $outro);

        $this->expectException(ConversaNaoEncontrada::class);
        $this->servico(ApagarMensagensDoContatoUseCase::class)->executar($primarioDoOutro, $outro, (int) $this->conversa->getId());
    }

    private function conversaComOCliente(?string $telefone): ConversaDoWhatsapp
    {
        $momento = new \DateTimeImmutable('-1 hour');
        $contato = new ContatoDoWhatsapp($this->tenant, null === $telefone ? null : TelefoneE164::deDigitos($telefone), null === $telefone ? 'BR.' . uniqid() : null, $momento);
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

    private function recebida(ConversaDoWhatsapp $conversa, string $texto, string $haQuanto): MensagemDoWhatsapp
    {
        $momento = new \DateTimeImmutable($haQuanto);
        $mensagem = MensagemDoWhatsapp::recebida($conversa, $conversa->getAtendimentoAtual(), 'wamid.' . uniqid(), TipoDeMensagem::Texto, $texto, $momento, $momento);
        $this->em->persist($mensagem);
        $this->em->flush();

        return $mensagem;
    }

    private function documentoRecebido(ConversaDoWhatsapp $conversa, string $haQuanto): MensagemDoWhatsapp
    {
        $momento = new \DateTimeImmutable($haQuanto);
        $mensagem = MensagemDoWhatsapp::recebida($conversa, $conversa->getAtendimentoAtual(), 'wamid.' . uniqid(), TipoDeMensagem::Documento, null, $momento, $momento);
        $anexo = new AnexoDoWhatsapp($this->tenant, $mensagem, 'media.' . uniqid(), 'application/pdf', 'rg.pdf');
        $armazenado = $this->armazenamento()->gravar(ChavesDeWhatsapp::novoAnexo($anexo, 'pdf'), FonteDeConteudo::deTexto("%PDF-1.4\nrg\n%%EOF\n"));
        $anexo->disponibilizar($armazenado->chave->nome, $armazenado->tamanhoBytes, 'application/pdf', hash('sha256', 'rg'));
        $this->em->persist($mensagem);
        $this->em->persist($anexo);
        $this->em->flush();

        return $mensagem;
    }

    private function pdf(string $nome): UploadedFile
    {
        return $this->arquivo($nome, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
    }

    private function png(string $nome): UploadedFile
    {
        return $this->arquivo($nome, (string) base64_decode(self::PNG, true));
    }

    private function arquivo(string $nome, string $conteudo): UploadedFile
    {
        $caminho = (string) tempnam(sys_get_temp_dir(), 'wa24-');
        file_put_contents($caminho, $conteudo);

        return new UploadedFile($caminho, $nome, null, null, true);
    }

    /** @param list<string> $permissoes */
    private function usuario(bool $primario, ?Tenant $tenant = null, array $permissoes = []): User
    {
        $tenant ??= $this->tenant;
        $user = UserFactory::createOne(['roles' => ['ROLE_USER']])->_real();
        $papel = (new TenantRole())->setTenant($tenant)->setName('Perfil ' . uniqid())->setIsSystem($primario);
        $this->em->persist($papel);
        foreach ($permissoes as $codigo) {
            $this->darPermissao($papel, $codigo);
        }
        $this->em->persist((new UserTenant($user, $tenant))->setTenantRole($papel));
        $this->em->flush();

        return $user;
    }

    private function darPermissao(TenantRole $papel, string $codigo): void
    {
        $permissao = $this->em->getRepository(Permission::class)->findOneBy(['code' => $codigo]);
        if (null === $permissao) {
            $permissao = (new Permission())->setCode($codigo)->setDescription($codigo)->setGroup('modules');
            $this->em->persist($permissao);
        }
        $vinculo = (new TenantRolePermission())->setTenantRole($papel)->setPermission($permissao);
        $this->em->persist($vinculo);
        $papel->getTenantRolePermissions()->add($vinculo);
    }

    private function anexoDe(MensagemDoWhatsapp $mensagem): AnexoDoWhatsapp
    {
        $anexo = $this->em->getRepository(AnexoDoWhatsapp::class)->findOneBy(['mensagem' => $mensagem->getId()]);
        self::assertInstanceOf(AnexoDoWhatsapp::class, $anexo);
        $this->em->refresh($anexo);

        return $anexo;
    }

    /** @return list<MensagemDoWhatsapp> */
    private function mensagensDe(ConversaDoWhatsapp $conversa, DirecaoDaMensagem $direcao): array
    {
        return $this->em->getRepository(MensagemDoWhatsapp::class)->findBy(['conversa' => $conversa->getId(), 'direcao' => $direcao]);
    }

    private function evento(string $acao): ?EventoDaTrilhaDoWhatsapp
    {
        return $this->em->getRepository(EventoDaTrilhaDoWhatsapp::class)->findOneBy(['acao' => $acao, 'tenant' => $this->tenant->getId()]);
    }

    /** Relê do banco (o apagamento em lote não passa pelas entidades já carregadas). */
    private function recarregar(MensagemDoWhatsapp $mensagem): MensagemDoWhatsapp
    {
        $this->em->refresh($mensagem);

        return $mensagem;
    }

    private function recarregarConversa(): ConversaDoWhatsapp
    {
        $this->em->refresh($this->conversa);

        return $this->conversa;
    }

    /** @return list<string> */
    private function arquivosDoEscritorio(): array
    {
        $uploads = static::getContainer()->getParameter('uploads_dir');
        self::assertIsString($uploads);
        $arquivos = glob($uploads . '/whatsapp/' . $this->tenant->getId() . '/*') ?: [];
        sort($arquivos);

        return $arquivos;
    }

    private function armazenamento(): ArmazenamentoDeArquivos
    {
        return static::getContainer()->get(ArmazenamentoDeArquivos::class);
    }

    private function fila(): InMemoryTransport
    {
        $fila = static::getContainer()->get('messenger.transport.whatsapp');
        self::assertInstanceOf(InMemoryTransport::class, $fila);

        return $fila;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $classe
     *
     * @return T
     */
    private function servico(string $classe): object
    {
        return static::getContainer()->get($classe);
    }

    private function worker(): EnviarMensagemDoWhatsappUseCase
    {
        $c = static::getContainer();
        $guarda = new GuardaDeEnvioDoWhatsapp($c->get(MensagemDoWhatsappRepository::class), $c->get(ConexaoWhatsappRepository::class), new NativeClock());

        return new EnviarMensagemDoWhatsappUseCase(
            $this->em,
            $c->get(ConexaoWhatsappRepository::class),
            self::cofreDeTeste(),
            $this->meta,
            $guarda,
            new NullLogger(),
            $c->get(MensagemDoWhatsappRepository::class),
            $c->get(MaterializadorDeArquivo::class),
        );
    }
}
