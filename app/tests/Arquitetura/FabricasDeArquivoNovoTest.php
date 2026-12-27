<?php

declare(strict_types=1);

namespace App\Tests\Arquitetura;

use App\AssinaturaEletronica\Armazenamento\ChavesDeAssinaturaEletronica;
use App\AssinaturaEletronica\Entity\ConfiguracaoDaAssinatura;
use App\AssinaturaEletronica\Entity\DocumentoParaAssinar;
use App\AssinaturaEletronica\Entity\Signatario;
use App\AssinaturaEletronica\Enum\NivelDeAssinatura;
use App\Backup\Armazenamento\ChavesDeBackup;
use App\Backup\Entity\PedidoDeBackup;
use App\Blog\Armazenamento\ChavesDoBlog;
use App\Cliente\Armazenamento\ChavesDeCliente;
use App\Cliente\Entity\ClientePF;
use App\Cobranca\Armazenamento\ChavesDeCobranca;
use App\Comercial\Armazenamento\ChavesDeComercial;
use App\Cobranca\Entity\Acordo;
use App\Cobranca\Entity\Carteira;
use App\Cobranca\Entity\CasoCobranca;
use App\Entity\ServiceDesk\Chamado;
use App\Entity\Tenant\Tenant;
use App\Inteligencia\Armazenamento\ChavesDeInteligencia;
use App\Kanban\Armazenamento\ChavesDeKanban;
use App\Kanban\Entity\KanbanCard;
use App\Pasta\Armazenamento\ChavesDePasta;
use App\ChatIa\Armazenamento\ChavesDeChatIa;
use App\ChatIa\Entity\ConversaDeChat;
use App\Entity\Auth\User;
use App\Inteligencia\Enum\ModeloDeIa;
use App\Tenant\Armazenamento\ChavesDeTenant;
use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\PastaDocumento;
use App\Ponto\Armazenamento\ChavesDePonto;
use App\Ponto\Entity\AceiteDaFolhaDoPonto;
use App\Ponto\Entity\FolhaEmitidaDoPonto;
use App\Ponto\Entity\JustificativaPonto;
use App\Ponto\Enum\SituacaoDoAceiteDaFolha;
use App\Profile\Armazenamento\ChavesDePerfil;
use App\Recompensa\Armazenamento\ChavesDeRecompensa;
use App\ServiceDesk\Armazenamento\ChavesDeServiceDesk;
use App\Shared\Armazenamento\CategoriaDeArquivo;
use App\Shared\Armazenamento\Exception\ChaveDeArquivoInvalida;
use App\Shared\Armazenamento\NovoArquivo;
use App\TrabalhoExterno\Armazenamento\ChavesDeTrabalhoExterno;
use App\Voto\Armazenamento\ChavesDoVoto;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Enum\PesoDoVoto;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\Entity\AnexoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Entity\RegistroExportadoDoWhatsapp;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\TrabalhoExterno\Entity\DemandaExterna;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * As fábricas de ARQUIVO NOVO dos domínios (E2.4A) — o par de escrita das fábricas de chave da
 * E2.2.
 *
 * O que está em jogo é R1: no disco local o escopo é ignorado em sete categorias, então um tenant
 * errado na gravação passaria verde aqui e viraria 404 (ou vazamento) no backend remoto. Por isso
 * cada fábrica é conferida contra a entidade dona, e as fábricas são DESCOBERTAS em
 * `src/<Dominio>/Armazenamento/ChavesDe*.php` (e `ChavesDo*.php`, como `ChavesDoBlog`): uma fábrica nova sem caso neste teste derruba a
 * suíte. E nada fora delas pode montar `NovoArquivo` — senão a rede toda é contornável.
 */
final class FabricasDeArquivoNovoTest extends TestCase
{

    /**
     * As únicas que recebem `Tenant`, cada uma com o porquê no docblock: não existe entidade dona
     * no momento da gravação.
     */
    private const RECEBEM_TENANT = [
        ChavesDePasta::class . '::novaImagemDoEditor',
        ChavesDePonto::class . '::novoAnexoDeLote',
        // O próprio Tenant É a entidade dona da logo (a chave nasce de `tenant.logo_chave`), não um escritório solto.
        ChavesDeTenant::class . '::novaLogo',
        // A planilha importada de contatos do WhatsApp nasce antes dos registros de consentimento que apontam para ela.
        ChavesDeWhatsapp::class . '::novaPlanilhaDeImportacao',
    ];

    /**
     * @return iterable<string, array{string, \Closure(Tenant): object, CategoriaDeArquivo}>
     */
    public static function fabricas(): iterable
    {
        yield ChavesDeTenant::class . '::novaLogo' => [
            ChavesDeTenant::class . '::novaLogo',
            static fn (?Tenant $t): ?Tenant => $t,
            CategoriaDeArquivo::TENANT_LOGO,
        ];
        yield ChavesDoVoto::class . '::novaFotoDaCandidatura' => [
            ChavesDoVoto::class . '::novaFotoDaCandidatura',
            static fn (?Tenant $t): object => new PautaDaAssembleia(new Assembleia($t ?? new Tenant(), 'AGO', PesoDoVoto::Fracao, 'Gestora'), 1, 'Síndico(a)'),
            CategoriaDeArquivo::VOTO_FOTO_CANDIDATURA,
        ];
        yield ChavesDoVoto::class . '::novoEdital' => [
            ChavesDoVoto::class . '::novoEdital',
            static fn (?Tenant $t): object => new Assembleia($t ?? new Tenant(), 'AGO', PesoDoVoto::Fracao, 'Gestora'),
            CategoriaDeArquivo::VOTO_EDITAL,
        ];
        yield ChavesDeWhatsapp::class . '::novoAnexo' => [
            ChavesDeWhatsapp::class . '::novoAnexo',
            static function (?Tenant $t): object {
                $t ??= new Tenant();
                $conversa = new ConversaDoWhatsapp($t, new ContatoDoWhatsapp($t, null, 'BR.1', new \DateTimeImmutable()));
                $mensagem = MensagemDoWhatsapp::recebida($conversa, null, 'wamid.1', TipoDeMensagem::Imagem, null, new \DateTimeImmutable(), new \DateTimeImmutable());

                return new AnexoDoWhatsapp($t, $mensagem, 'MID1', 'image/jpeg');
            },
            CategoriaDeArquivo::WHATSAPP_ANEXO,
        ];
        yield ChavesDeWhatsapp::class . '::novaFotoDoContato' => [
            ChavesDeWhatsapp::class . '::novaFotoDoContato',
            static fn (?Tenant $t): object => new ContatoDoWhatsapp($t ?? new Tenant(), null, 'BR.1', new \DateTimeImmutable()),
            CategoriaDeArquivo::WHATSAPP_ANEXO,
        ];
        yield ChavesDeWhatsapp::class . '::novoRegistroExportado' => [
            ChavesDeWhatsapp::class . '::novoRegistroExportado',
            static function (?Tenant $t): object {
                $t ??= new Tenant();
                $conversa = new ConversaDoWhatsapp($t, new ContatoDoWhatsapp($t, null, 'BR.1', new \DateTimeImmutable()));

                return new RegistroExportadoDoWhatsapp($conversa, 'WA-2026-ABCDEFGH', str_repeat('a', 64), str_repeat('b', 64), false, new User(), new \DateTimeImmutable());
            },
            CategoriaDeArquivo::WHATSAPP_ANEXO,
        ];
        yield ChavesDeChatIa::class . '::novoAnexo' => [
            ChavesDeChatIa::class . '::novoAnexo',
            static fn (?Tenant $t): object => new ConversaDeChat($t ?? new Tenant(), new User(), ModeloDeIa::PADRAO, new \DateTimeImmutable()),
            CategoriaDeArquivo::CHAT_IA_ANEXO,
        ];
        yield ChavesDePasta::class . '::novoDocumento' => [
            ChavesDePasta::class . '::novoDocumento',
            static fn (?Tenant $t): object => self::comTenant(new PastaDocumento(), $t),
            CategoriaDeArquivo::PASTA_DOCUMENTO,
        ];
        yield ChavesDePasta::class . '::novaFoto' => [
            ChavesDePasta::class . '::novaFoto',
            static fn (?Tenant $t): object => self::comTenant(new Pasta(), $t),
            CategoriaDeArquivo::PASTA_FOTO,
        ];
        yield ChavesDePasta::class . '::novaImagemDoEditor' => [
            ChavesDePasta::class . '::novaImagemDoEditor',
            static fn (?Tenant $t): ?Tenant => $t,
            CategoriaDeArquivo::PASTA_IMAGEM_EDITOR,
        ];
        yield ChavesDeCliente::class . '::novoDocumento' => [
            ChavesDeCliente::class . '::novoDocumento',
            static fn (?Tenant $t): object => self::comTenant(new ClientePF(), $t),
            CategoriaDeArquivo::CLIENTE_DOCUMENTO,
        ];
        yield ChavesDeCliente::class . '::novaFoto' => [
            ChavesDeCliente::class . '::novaFoto',
            static fn (?Tenant $t): object => self::comTenant(new ClientePF(), $t),
            CategoriaDeArquivo::CLIENTE_FOTO,
        ];
        yield ChavesDeCobranca::class . '::novoDocumentoDeCaso' => [
            ChavesDeCobranca::class . '::novoDocumentoDeCaso',
            static fn (?Tenant $t): object => self::comTenant(new CasoCobranca(), $t),
            CategoriaDeArquivo::COBRANCA_DOCUMENTO,
        ];
        yield ChavesDeCobranca::class . '::novoDocumentoDeAcordo' => [
            ChavesDeCobranca::class . '::novoDocumentoDeAcordo',
            static fn (?Tenant $t): object => self::comTenant(new Acordo(), $t),
            CategoriaDeArquivo::COBRANCA_DOCUMENTO,
        ];
        yield ChavesDeCobranca::class . '::novoDocumentoDeCarteira' => [
            ChavesDeCobranca::class . '::novoDocumentoDeCarteira',
            static fn (?Tenant $t): object => self::comTenant(new Carteira(), $t),
            CategoriaDeArquivo::COBRANCA_DOCUMENTO,
        ];
        yield ChavesDeKanban::class . '::novoAnexo' => [
            ChavesDeKanban::class . '::novoAnexo',
            static fn (?Tenant $t): object => self::comTenant(
                (new \ReflectionClass(KanbanCard::class))->newInstanceWithoutConstructor(),
                $t,
            ),
            CategoriaDeArquivo::KANBAN_ANEXO,
        ];
        yield ChavesDeAssinaturaEletronica::class . '::novoArquivo' => [
            ChavesDeAssinaturaEletronica::class . '::novoArquivo',
            static fn (?Tenant $t): object => new DocumentoParaAssinar($t ?? new Tenant(), null, new \DateTimeImmutable()),
            CategoriaDeArquivo::ASSINATURA_DOCUMENTO,
        ];
        yield ChavesDeAssinaturaEletronica::class . '::novaLogo' => [
            ChavesDeAssinaturaEletronica::class . '::novaLogo',
            static fn (?Tenant $t): object => new DocumentoParaAssinar($t ?? new Tenant(), null, new \DateTimeImmutable()),
            CategoriaDeArquivo::ASSINATURA_DOCUMENTO,
        ];
        yield ChavesDeAssinaturaEletronica::class . '::novaRubrica' => [
            ChavesDeAssinaturaEletronica::class . '::novaRubrica',
            static fn (?Tenant $t): object => new Signatario(
                new DocumentoParaAssinar($t ?? new Tenant(), null, new \DateTimeImmutable()),
                0,
                'Ana Lima',
                null,
                null,
                '',
                NivelDeAssinatura::Simples,
            ),
            CategoriaDeArquivo::ASSINATURA_DOCUMENTO,
        ];
        yield ChavesDeAssinaturaEletronica::class . '::novaSelfie' => [
            ChavesDeAssinaturaEletronica::class . '::novaSelfie',
            static fn (?Tenant $t): object => new Signatario(
                new DocumentoParaAssinar($t ?? new Tenant(), null, new \DateTimeImmutable()),
                0,
                'Ana Lima',
                null,
                null,
                '',
                NivelDeAssinatura::Reforcada,
            ),
            CategoriaDeArquivo::ASSINATURA_DOCUMENTO,
        ];
        yield ChavesDeAssinaturaEletronica::class . '::novoPdfFinal' => [
            ChavesDeAssinaturaEletronica::class . '::novoPdfFinal',
            static fn (?Tenant $t): object => new DocumentoParaAssinar($t ?? new Tenant(), null, new \DateTimeImmutable()),
            CategoriaDeArquivo::ASSINATURA_DOCUMENTO,
        ];
        yield ChavesDeAssinaturaEletronica::class . '::novaVersao' => [
            ChavesDeAssinaturaEletronica::class . '::novaVersao',
            static fn (?Tenant $t): object => new DocumentoParaAssinar($t ?? new Tenant(), null, new \DateTimeImmutable()),
            CategoriaDeArquivo::ASSINATURA_DOCUMENTO,
        ];
        yield ChavesDeAssinaturaEletronica::class . '::novaLogoPadrao' => [
            ChavesDeAssinaturaEletronica::class . '::novaLogoPadrao',
            static fn (?Tenant $t): object => new ConfiguracaoDaAssinatura($t ?? new Tenant()),
            CategoriaDeArquivo::ASSINATURA_DOCUMENTO,
        ];
        yield ChavesDeServiceDesk::class . '::novoAnexoDeChamado' => [
            ChavesDeServiceDesk::class . '::novoAnexoDeChamado',
            static fn (?Tenant $t): object => self::comTenant(new Chamado(), $t),
            CategoriaDeArquivo::CHAMADO_ANEXO,
        ];
        yield ChavesDePonto::class . '::novoAnexoDeJustificativa' => [
            ChavesDePonto::class . '::novoAnexoDeJustificativa',
            static fn (?Tenant $t): object => self::comTenant(new JustificativaPonto(), $t),
            CategoriaDeArquivo::JUSTIFICATIVA_ANEXO,
        ];
        yield ChavesDeTrabalhoExterno::class . '::novoDocumento' => [
            ChavesDeTrabalhoExterno::class . '::novoDocumento',
            static fn (?Tenant $t): object => new DemandaExterna($t ?? new Tenant(), null),
            CategoriaDeArquivo::TRABALHO_EXTERNO_DOCUMENTO,
        ];
        yield ChavesDePonto::class . '::novoAnexoDeLote' => [
            ChavesDePonto::class . '::novoAnexoDeLote',
            static fn (?Tenant $t): ?Tenant => $t,
            CategoriaDeArquivo::JUSTIFICATIVA_ANEXO,
        ];
        yield ChavesDePonto::class . '::novaSelfieDoAceite' => [
            ChavesDePonto::class . '::novaSelfieDoAceite',
            static fn (?Tenant $t): object => new AceiteDaFolhaDoPonto(
                new FolhaEmitidaDoPonto($t ?? new Tenant(), new User(), new User(), 2026, 10, 'BJF-ABCD-EFGH-JK23', str_repeat('f', 64), 1, new \DateTimeImmutable(), str_repeat('a', 64), '{}'),
                1,
                SituacaoDoAceiteDaFolha::Concordo,
                null,
                new \DateTimeImmutable(),
                null,
                null,
                str_repeat('e', 64),
                1,
                '{}',
            ),
            CategoriaDeArquivo::PONTO_SELFIE_DO_ACEITE,
        ];
    }

    /**
     * @param \Closure(?Tenant): mixed $dona
     */
    #[DataProvider('fabricas')]
    #[TestDox('$metodo: categoria certa e escopo tirado da dona')]
    public function testEscopoECategoriaSaemDaDona(string $metodo, \Closure $dona, CategoriaDeArquivo $categoria): void
    {
        $novo = $metodo($dona(self::tenant(7)), 'pdf');

        self::assertInstanceOf(NovoArquivo::class, $novo);
        self::assertSame($categoria, $novo->categoria);
        self::assertSame(7, $novo->escopo->tenantIdOuNull());
        self::assertSame('pdf', $novo->extensao);
    }

    /**
     * @param \Closure(?Tenant): mixed $dona
     */
    #[DataProvider('fabricas')]
    #[TestDox('$metodo: dona sem escritório é recusada antes de qualquer gravação')]
    public function testDonaSemTenantEhRecusada(string $metodo, \Closure $dona, CategoriaDeArquivo $categoria): void
    {
        $semId = $dona(new Tenant());

        if ($semId instanceof Tenant) {
            $this->expectException(ChaveDeArquivoInvalida::class);
            $metodo($semId, 'pdf');

            return;
        }

        $this->expectException(ChaveDeArquivoInvalida::class);
        $metodo($dona(null), 'pdf');
    }

    #[TestDox('extensão inadequada vira bin, nunca exceção (D8)')]
    public function testExtensaoInadequadaViraBin(): void
    {
        $documento = (new PastaDocumento())->setTenant(self::tenant(7));

        self::assertSame('bin', ChavesDePasta::novoDocumento($documento, 'açaí - 02 junho 2025')->extensao);
        self::assertSame('bin', ChavesDePasta::novoDocumento($documento, '')->extensao);
        self::assertSame('pdf', ChavesDePasta::novoDocumento($documento, 'PDF')->extensao);
    }

    #[TestDox('foto nova: escopo global (D1)')]
    public function testFotoNovaEhGlobal(): void
    {
        $novo = ChavesDePerfil::novaFoto('png');

        self::assertSame(CategoriaDeArquivo::FOTO_PERFIL, $novo->categoria);
        self::assertTrue($novo->escopo->ehGlobal());
        self::assertSame('png', $novo->extensao);
    }

    #[TestDox('arquivo novo do currículo: escopo global (D1), categoria própria')]
    public function testArquivoNovoDoCurriculoEhGlobal(): void
    {
        $novo = ChavesDeTrabalhoExterno::novoArquivoDoCurriculo('pdf');

        self::assertSame(CategoriaDeArquivo::TRABALHO_EXTERNO_CURRICULO, $novo->categoria);
        self::assertTrue($novo->escopo->ehGlobal());
        self::assertSame('pdf', $novo->extensao);
    }

    #[TestDox('imagem nova da campanha do Comercial: escopo global (D1), categoria própria')]
    public function testImagemNovaDaCampanhaEhGlobal(): void
    {
        $novo = ChavesDeComercial::novaImagem('jpg');

        self::assertSame(CategoriaDeArquivo::COMERCIAL_IMAGEM, $novo->categoria);
        self::assertTrue($novo->escopo->ehGlobal());
        self::assertSame('jpg', $novo->extensao);
    }

    #[TestDox('versão nova de documento jurídico do Master: escopo global (D1), categoria própria')]
    public function testVersaoNovaDeDocumentoJuridicoEhGlobal(): void
    {
        $novo = ChavesDeInteligencia::novaVersaoDeDocumentoJuridico('docx');

        self::assertSame(CategoriaDeArquivo::INTELIGENCIA_DOCUMENTO_JURIDICO, $novo->categoria);
        self::assertTrue($novo->escopo->ehGlobal());
        self::assertSame('docx', $novo->extensao);
    }

    #[TestDox('comprovante novo de pagamento de recompensa: escopo global (D1), categoria própria')]
    public function testComprovanteNovoDeRecompensaEhGlobal(): void
    {
        $novo = ChavesDeRecompensa::novoComprovante('pdf');

        self::assertSame(CategoriaDeArquivo::RECOMPENSA_COMPROVANTE, $novo->categoria);
        self::assertTrue($novo->escopo->ehGlobal());
        self::assertSame('pdf', $novo->extensao);
    }

    #[TestDox('imagem nova de artigo dos blogs: escopo global (D1), categoria própria')]
    public function testImagemNovaDoBlogEhGlobal(): void
    {
        $novo = ChavesDoBlog::novaImagem('webp');

        self::assertSame(CategoriaDeArquivo::BLOG_IMAGEM, $novo->categoria);
        self::assertTrue($novo->escopo->ehGlobal());
        self::assertSame('webp', $novo->extensao);
    }

    #[TestDox('ZIP novo de backup: categoria própria, extensão zip e escopo tirado do pedido')]
    public function testZipNovoDeBackupSaiDoPedido(): void
    {
        $novo = ChavesDeBackup::novoZip(self::pedido(self::tenant(7)));

        self::assertSame(CategoriaDeArquivo::BACKUP_ZIP, $novo->categoria);
        self::assertSame(7, $novo->escopo->tenantIdOuNull());
        self::assertSame('zip', $novo->extensao);
    }

    #[TestDox('ZIP novo de backup: pedido de escritório sem id é recusado antes de qualquer gravação')]
    public function testZipNovoDeBackupSemTenantEhRecusado(): void
    {
        $this->expectException(ChaveDeArquivoInvalida::class);
        ChavesDeBackup::novoZip(self::pedido(new Tenant()));
    }

    #[TestDox('planilha nova de contatos do WhatsApp: escopo do escritório, categoria dos anexos, sempre csv')]
    public function testPlanilhaNovaDoWhatsappSaiDoEscritorio(): void
    {
        $novo = ChavesDeWhatsapp::novaPlanilhaDeImportacao(self::tenant(7));

        self::assertSame(CategoriaDeArquivo::WHATSAPP_ANEXO, $novo->categoria);
        self::assertSame(7, $novo->escopo->tenantIdOuNull());
        self::assertSame('csv', $novo->extensao);
        self::assertSame(7, ChavesDeWhatsapp::planilhaDeImportacao(self::tenant(7), 'abc.csv')->escopo->tenantIdOuNull());
    }

    #[TestDox('planilha nova de contatos do WhatsApp sem escritório salvo é recusada')]
    public function testPlanilhaNovaDoWhatsappSemTenantEhRecusada(): void
    {
        $this->expectException(ChaveDeArquivoInvalida::class);
        ChavesDeWhatsapp::novaPlanilhaDeImportacao(new Tenant());
    }

    private static function pedido(Tenant $tenant): PedidoDeBackup
    {
        return new PedidoDeBackup($tenant, new User(), new \DateTimeImmutable());
    }

    #[TestDox('toda fábrica de arquivo novo tem caso neste teste, e só as documentadas recebem Tenant')]
    public function testInventarioDasFabricas(): void
    {
        $cobertas = array_keys(iterator_to_array(self::fabricas()));
        $cobertas[] = ChavesDePerfil::class . '::novaFoto';
        $cobertas[] = ChavesDeTrabalhoExterno::class . '::novoArquivoDoCurriculo';
        $cobertas[] = ChavesDeComercial::class . '::novaImagem';
        $cobertas[] = ChavesDeInteligencia::class . '::novaVersaoDeDocumentoJuridico';
        $cobertas[] = ChavesDeRecompensa::class . '::novoComprovante';
        $cobertas[] = ChavesDoBlog::class . '::novaImagem';
        $cobertas[] = ChavesDeBackup::class . '::novoZip';
        $cobertas[] = ChavesDeWhatsapp::class . '::novaPlanilhaDeImportacao';

        $encontradas = [];

        $fabricas = self::fabricasDescobertas();
        self::assertGreaterThanOrEqual(7, \count($fabricas), 'a descoberta das fábricas não achou nada');

        foreach ($fabricas as $classe) {
            foreach ((new \ReflectionClass($classe))->getMethods(\ReflectionMethod::IS_PUBLIC) as $metodo) {
                // Sem tipo de retorno, o filtro abaixo não enxergaria uma fábrica de arquivo novo.
                self::assertTrue($metodo->hasReturnType(), $classe . '::' . $metodo->getName() . ' sem tipo de retorno');

                if (!str_contains((string) $metodo->getReturnType(), NovoArquivo::class)) {
                    continue;
                }

                $nome          = $classe . '::' . $metodo->getName();
                $encontradas[] = $nome;

                foreach ($metodo->getParameters() as $parametro) {
                    // Pega `Tenant`, `?Tenant`, uniões e o id solto (`int $tenantId`).
                    $recebeTenant = str_contains((string) $parametro->getType(), Tenant::class)
                        || stripos($parametro->getName(), 'tenant') !== false;

                    if ($recebeTenant) {
                        self::assertContains($nome, self::RECEBEM_TENANT, $nome . ' recebe o escritório por fora sem estar documentada como exceção');
                    }
                }
            }
        }

        sort($cobertas);
        sort($encontradas);

        self::assertSame($cobertas, $encontradas);
    }

    /**
     * Quem monta `NovoArquivo` fora das fábricas contorna toda a prova de escopo acima: o
     * `ArmazenamentoLocal` ignora o escopo em sete categorias e a suíte não perceberia.
     */
    #[TestDox('só as fábricas dos domínios (e o próprio núcleo) montam NovoArquivo')]
    public function testSoAsFabricasMontamNovoArquivo(): void
    {
        $raiz    = \dirname(__DIR__, 2);
        $achados = [];

        $iterador = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($raiz . '/src', \FilesystemIterator::SKIP_DOTS),
        );

        /** @var \SplFileInfo $arquivo */
        foreach ($iterador as $arquivo) {
            $relativo = str_replace($raiz . '/', '', $arquivo->getPathname());

            if ($arquivo->getExtension() !== 'php'
                || preg_match('#^src/[A-Za-z]+/Armazenamento/ChavesD[eo][A-Za-z]+\.php$#', $relativo) === 1
                || str_starts_with($relativo, 'src/Shared/Armazenamento/')
            ) {
                continue;
            }

            $codigo = (string) file_get_contents($arquivo->getPathname());

            // O nome curto, o qualificado (`new \App\Shared\Armazenamento\NovoArquivo(`) e o apelido
            // (`use ...\NovoArquivo as Outro;`), que tornaria o `new` invisível para a primeira regex.
            if (preg_match('/\bnew\s+[\\\\\w]*NovoArquivo\s*\(/', $codigo) === 1
                || preg_match('/NovoArquivo\s+as\s+\w+/', $codigo) === 1
            ) {
                $achados[] = $relativo;
            }
        }

        self::assertSame([], $achados);
    }

    /** @return list<class-string> */
    private static function fabricasDescobertas(): array
    {
        $raiz     = \dirname(__DIR__, 2);
        $fabricas = [];

        // `ChavesDo*` também: a fábrica do Blog leva o artigo no nome (`ChavesDoBlog`), e escapar da descoberta seria escapar da prova.
        $arquivos = [...(glob($raiz . '/src/*/Armazenamento/ChavesDe*.php') ?: []), ...(glob($raiz . '/src/*/Armazenamento/ChavesDo*.php') ?: [])];
        foreach ($arquivos as $arquivo) {
            $dominio    = basename(\dirname($arquivo, 2));
            $fabricas[] = 'App\\' . $dominio . '\\Armazenamento\\' . basename($arquivo, '.php');
        }

        sort($fabricas);

        return $fabricas;
    }

    private static function tenant(int $id): Tenant
    {
        $tenant = new Tenant();
        (new \ReflectionProperty(Tenant::class, 'id'))->setValue($tenant, $id);

        return $tenant;
    }

    private static function comTenant(object $entidade, ?Tenant $tenant): object
    {
        if ($tenant === null) {
            return $entidade;
        }

        // `tenant` pode ser privado de uma classe mãe (ClientePF herda de Cliente).
        $classe = new \ReflectionClass($entidade);
        while (!$classe->hasProperty('tenant') || $classe->getProperty('tenant')->getDeclaringClass()->getName() !== $classe->getName()) {
            $classe = $classe->getParentClass() ?: throw new \LogicException('Entidade sem propriedade tenant.');
        }

        $classe->getProperty('tenant')->setValue($entidade, $tenant);

        return $entidade;
    }
}
