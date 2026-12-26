<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Entity\Tenant\Tenant;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Tests\Whatsapp\Apoio\CenarioDaExportacao;
use App\Tests\Whatsapp\Apoio\CenarioDoWhatsapp;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\EventoDaTrilhaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Entity\RegistroExportadoDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\DirecaoDaMensagem;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\RegistroExportadoNaoEncontrado;
use App\Whatsapp\Service\CodigoDoRegistroExportado;
use App\Whatsapp\Service\FolhaDoRegistroDeAtendimento;
use App\Whatsapp\Service\ImpressaoDoConteudo;
use App\Whatsapp\Repository\AnexoDoWhatsappRepository;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;
use App\Whatsapp\UseCase\BaixarRegistroExportadoUseCase;
use App\Whatsapp\UseCase\CriarPacoteDoWhatsappUseCase;
use App\Whatsapp\UseCase\ExportarConversaDoWhatsappUseCase;
use App\Whatsapp\UseCase\ValidarRegistroDoWhatsappUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;
use Zenstruck\Foundry\Test\Factories;

/**
 * Exportar o registro de atendimento (PR 2.6, spec whatsapp-api-oficial-1812 §3.6): PDF guardado por chave, registro com
 * código e hashes, nota na conversa e trilha sem texto de mensagem. Visibilidade da B4. Baixar de novo entra na trilha.
 */
#[CoversClass(ExportarConversaDoWhatsappUseCase::class)]
#[CoversClass(BaixarRegistroExportadoUseCase::class)]
#[CoversClass(ValidarRegistroDoWhatsappUseCase::class)]
#[CoversClass(RegistroExportadoDoWhatsapp::class)]
#[CoversClass(FolhaDoRegistroDeAtendimento::class)]
final class ExportarConversaTest extends KernelTestCase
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
        [$this->tenant] = $this->escritorioConectado('PN-EXP', 'WABA-EXP');
        $this->conversa = $this->conversaComOCliente();
        $this->recebida($this->conversa, 'Preciso da segunda via do contrato');
    }

    #[TestDox('Com notas: registro com código, token e hashes; PDF gravado; nota com o texto literal; trilha sem texto')]
    public function testExportarComNotas(): void
    {
        $primario = $this->usuario(primario: true);
        $this->notaInterna($this->conversa, 'Cliente pediu retorno amanhã', $primario);

        $registro = $this->exportar()->executar($primario, $this->tenant, (int) $this->conversa->getId(), true);

        self::assertNotNull($registro->getId());
        self::assertMatchesRegularExpression(CodigoDoRegistroExportado::FORMATO, $registro->getCodigo());
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $registro->getTokenValidacao());
        self::assertTrue($registro->isComNotasInternas());
        self::assertSame($this->conversa->getAtendimentoAtual(), $registro->getAtendimento());
        self::assertSame($primario, $registro->getEmitidoPor());

        $pdf = $this->armazenamento()->ler(ChavesDeWhatsapp::registroExportado($registro));
        self::assertStringStartsWith('%PDF', $pdf);
        self::assertSame(hash('sha256', $pdf), $registro->getSha256());

        $mensagens = $this->mensagensDe($this->conversa);
        $nota = end($mensagens);
        self::assertInstanceOf(MensagemDoWhatsapp::class, $nota);
        self::assertSame(DirecaoDaMensagem::Nota, $nota->getDirecao());
        self::assertSame('Registro de atendimento exportado com notas internas. Código de validação ' . $registro->getCodigo() . '.', $nota->getTexto());

        $evento = $this->evento('registro_exportado');
        self::assertSame(CategoriaDaTrilha::Exportacao, $evento?->getCategoria());
        self::assertSame(['registro_id' => $registro->getId(), 'codigo' => $registro->getCodigo(), 'com_notas' => true], $evento?->getDados());
        self::assertStringNotContainsString('segunda via', (string) json_encode($evento?->getDados()));
    }

    #[TestDox('Sem notas: o hash do conteúdo ignora a nota e a nota criada diz "sem notas internas"')]
    public function testExportarSemNotas(): void
    {
        $primario = $this->usuario(primario: true);
        $this->notaInterna($this->conversa, 'Anotação reservada', $primario);
        $semNotas = $this->em->getRepository(MensagemDoWhatsapp::class)->findBy(['conversa' => $this->conversa, 'direcao' => DirecaoDaMensagem::Entrada]);
        $esperado = ImpressaoDoConteudo::calcular($this->conversa, $semNotas, [], false);

        $registro = $this->exportar()->executar($primario, $this->tenant, (int) $this->conversa->getId(), false);

        self::assertFalse($registro->isComNotasInternas());
        self::assertSame($esperado, $registro->getSha256Conteudo());
        $mensagens = $this->mensagensDe($this->conversa);
        self::assertSame('Registro de atendimento exportado sem notas internas. Código de validação ' . $registro->getCodigo() . '.', end($mensagens)->getTexto());
        self::assertSame(['registro_id' => $registro->getId(), 'codigo' => $registro->getCodigo(), 'com_notas' => false], $this->evento('registro_exportado')?->getDados());
    }

    #[TestDox('Dois registros da mesma conversa têm códigos e tokens diferentes')]
    public function testDoisRegistros(): void
    {
        $primario = $this->usuario(primario: true);

        $a = $this->exportar()->executar($primario, $this->tenant, (int) $this->conversa->getId(), false);
        $b = $this->exportar()->executar($primario, $this->tenant, (int) $this->conversa->getId(), false);

        self::assertNotSame($a->getCodigo(), $b->getCodigo());
        self::assertNotSame($a->getTokenValidacao(), $b->getTokenValidacao());
    }

    #[TestDox('B4: o colaborador não exporta conversa atribuída a outro; nada é gravado')]
    public function testColaboradorQueNaoVe(): void
    {
        $this->conversa->assumirSeLivre($this->usuario(primario: false), new \DateTimeImmutable());
        $this->em->flush();

        try {
            $this->exportar()->executar($this->usuario(primario: false), $this->tenant, (int) $this->conversa->getId(), true);
            self::fail('A conversa de outro não aparece para o colaborador.');
        } catch (ConversaNaoEncontrada) {
        }

        self::assertSame([], $this->em->getRepository(RegistroExportadoDoWhatsapp::class)->findBy(['conversa' => $this->conversa]));
        self::assertNull($this->evento('registro_exportado'));
    }

    #[TestDox('Conversa de outro escritório: não encontrada, nem para o primário de lá')]
    public function testOutroEscritorio(): void
    {
        [$outro] = $this->escritorioConectado('PN-EXP-OUTRO', 'WABA-EXP-OUTRO');

        $this->expectException(ConversaNaoEncontrada::class);
        $this->exportar()->executar($this->usuario(primario: true, tenant: $outro), $outro, (int) $this->conversa->getId(), true);
    }

    #[TestDox('Baixar de novo: trilha registro_baixado; registro de outro escritório não é encontrado')]
    public function testBaixarDeNovo(): void
    {
        $primario = $this->usuario(primario: true);
        $registro = $this->exportar()->executar($primario, $this->tenant, (int) $this->conversa->getId(), false);

        $baixado = $this->baixar()->executar($primario, $this->tenant, (int) $registro->getId());

        self::assertSame($registro, $baixado);
        $evento = $this->evento('registro_baixado');
        self::assertSame(CategoriaDaTrilha::Download, $evento?->getCategoria());
        self::assertSame(['registro_id' => $registro->getId()], $evento?->getDados());

        [$outro] = $this->escritorioConectado('PN-EXP-OUTRO2', 'WABA-EXP-OUTRO2');
        $this->expectException(RegistroExportadoNaoEncontrado::class);
        $this->baixar()->executar($this->usuario(primario: true, tenant: $outro), $outro, (int) $registro->getId());
    }

    #[TestDox('Validação: por código (com espaço e minúsculas) e por token mostra só código, data, escritório e hashes')]
    public function testValidar(): void
    {
        $registro = $this->exportar()->executar($this->usuario(primario: true), $this->tenant, (int) $this->conversa->getId(), true);
        $validar = static::getContainer()->get(ValidarRegistroDoWhatsappUseCase::class);

        $porCodigo = $validar->porCodigo('  ' . strtolower($registro->getCodigo()) . ' ');
        $porToken = $validar->porToken($registro->getTokenValidacao());

        self::assertNotNull($porCodigo);
        self::assertEquals($porCodigo, $porToken);
        self::assertSame(
            ['codigo', 'emitidoEm', 'escritorio', 'sha256', 'sha256Conteudo', 'comNotasInternas'],
            array_keys($porCodigo->paraJson()),
        );
        self::assertSame($registro->getSha256(), $porCodigo->sha256);
        self::assertSame($registro->getSha256Conteudo(), $porCodigo->sha256Conteudo);
        self::assertNull($validar->porCodigo('WA-2026-AAAAAAAA'));
        self::assertNull($validar->porToken(str_repeat('0', 64)));
        self::assertNull($validar->porToken('curto'));
    }

    #[TestDox('Pacote enviado e depois exportado: nem o HTML da folha nem o PDF têm o token; o hash é o do texto mascarado')]
    public function testLinkDoPacoteSaiMascarado(): void
    {
        $primario = $this->usuario(primario: true);
        $anexo = $this->anexoGuardado($this->conversa, 'rg.pdf', 'conteudo-rg');
        $pacote = static::getContainer()->get(CriarPacoteDoWhatsappUseCase::class)->executar($primario, $this->tenant, (int) $this->conversa->getId(), [(int) $anexo->getId()]);
        $token = substr($pacote->url, -64);
        $enviada = $this->em->find(MensagemDoWhatsapp::class, $pacote->mensagemId);
        self::assertStringContainsString($token, (string) $enviada?->getTexto(), 'a mensagem ao contato leva o link');

        $registro = $this->exportar()->executar($primario, $this->tenant, (int) $this->conversa->getId(), false);

        $mensagens = static::getContainer()->get(MensagemDoWhatsappRepository::class)->daConversaEmOrdem($this->tenant, $this->conversa, false);
        $anexos = static::getContainer()->get(AnexoDoWhatsappRepository::class)->dasMensagens($this->tenant, $mensagens);
        $folha = static::getContainer()->get(FolhaDoRegistroDeAtendimento::class)->montar($registro, $mensagens, $anexos);
        $html = static::getContainer()->get(Environment::class)->render('whatsapp/pdf/registro_de_atendimento.html.twig', ['folha' => $folha]);
        self::assertStringNotContainsString($token, $html);
        self::assertStringContainsString('/pacote/whatsapp/[link protegido]', $html);
        self::assertStringNotContainsString($token, $this->armazenamento()->ler(ChavesDeWhatsapp::registroExportado($registro)));

        $mascarado = str_replace('/pacote/whatsapp/' . $token, '/pacote/whatsapp/[link protegido]', (string) $enviada?->getTexto());
        $texto = ImpressaoDoConteudo::texto($this->conversa, $mensagens, $anexos, false);
        self::assertStringContainsString('|' . base64_encode($mascarado), $texto);
        self::assertStringNotContainsString(base64_encode((string) $enviada?->getTexto()), $texto);
        self::assertSame(hash('sha256', $texto), $registro->getSha256Conteudo());
    }

    #[TestDox('PDF que sumiu do armazenamento: não encontrado e nenhum registro_baixado na trilha')]
    public function testBaixarSemArquivo(): void
    {
        $primario = $this->usuario(primario: true);
        $registro = $this->exportar()->executar($primario, $this->tenant, (int) $this->conversa->getId(), false);
        $this->armazenamento()->excluir(ChavesDeWhatsapp::registroExportado($registro));

        try {
            $this->baixar()->executar($primario, $this->tenant, (int) $registro->getId());
            self::fail('Sem arquivo não há download.');
        } catch (RegistroExportadoNaoEncontrado) {
        }

        self::assertNull($this->evento('registro_baixado'));
    }

    /** @return list<MensagemDoWhatsapp> */
    private function mensagensDe(ConversaDoWhatsapp $conversa): array
    {
        return $this->em->getRepository(MensagemDoWhatsapp::class)->findBy(['conversa' => $conversa], ['id' => 'ASC']);
    }

    private function evento(string $acao): ?EventoDaTrilhaDoWhatsapp
    {
        return $this->em->getRepository(EventoDaTrilhaDoWhatsapp::class)->findOneBy(['tenant' => $this->tenant, 'acao' => $acao], ['id' => 'DESC']);
    }

    private function exportar(): ExportarConversaDoWhatsappUseCase
    {
        return static::getContainer()->get(ExportarConversaDoWhatsappUseCase::class);
    }

    private function baixar(): BaixarRegistroExportadoUseCase
    {
        return static::getContainer()->get(BaixarRegistroExportadoUseCase::class);
    }

    private function armazenamento(): ArmazenamentoDeArquivos
    {
        return static::getContainer()->get(ArmazenamentoDeArquivos::class);
    }
}
