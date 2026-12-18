<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Integration;

use App\Entity\Tenant\Tenant;
use App\Repository\UserTenantRepository;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Shared\Doctrine\Transacao\TransacaoComArquivoNovo;
use App\Shared\Telefone\NormalizadorDeTelefoneDoBrasil;
use App\Shared\Telefone\TelefoneE164;
use App\Tenant\Service\RegraDosPrimarios;
use App\Tests\Factory\Tenant\TenantFactory;
use App\Tests\Whatsapp\Apoio\PessoasDoEscritorio;
use App\Whatsapp\Armazenamento\ChavesDeWhatsapp;
use App\Whatsapp\DTO\ResultadoDaImportacao;
use App\Whatsapp\Entity\ConsentimentoDoWhatsapp;
use App\Whatsapp\Entity\ContatoDoWhatsapp;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Entity\EventoDaTrilhaDoWhatsapp;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\CategoriaDaTrilha;
use App\Whatsapp\Enum\MotivoForaDoEnvio;
use App\Whatsapp\Enum\OrigemDoConsentimento;
use App\Whatsapp\Enum\SituacaoDoConsentimento;
use App\Whatsapp\Enum\TipoDeConsentimento;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Envio\PublicoDoEnvio;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Exception\SoOPrimarioConectaOWhatsappException;
use App\Whatsapp\Importacao\PlanilhaDeContatos;
use App\Whatsapp\Importacao\PlanoDaImportacao;
use App\Whatsapp\Service\PrimarioDoWhatsapp;
use App\Whatsapp\Service\RegistroDeConsentimento;
use App\Whatsapp\Service\TrilhaDoWhatsapp;
use App\Whatsapp\UseCase\ExportarContatosDoWhatsappUseCase;
use App\Whatsapp\UseCase\ImportarContatosDoWhatsappUseCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Importar e exportar contatos do WhatsApp por planilha (3.1, aba Envios, desenho 22) com o banco de verdade e o
 * armazenamento do container: a prévia não grava, a confirmação cria os contatos e registra o consentimento com a
 * planilha guardada como prova, e as planilhas exportadas só trazem o próprio escritório, com as células seguras.
 */
#[CoversClass(ImportarContatosDoWhatsappUseCase::class)]
#[CoversClass(ExportarContatosDoWhatsappUseCase::class)]
#[CoversClass(PlanoDaImportacao::class)]
final class ImportarEExportarContatosTest extends KernelTestCase
{
    use PessoasDoEscritorio;

    private const AGORA = '2026-12-18 10:00:00';
    private const CABECALHO = "Nome;Telefone;Etiqueta;Consentimento;Origem do consentimento\n";

    private EntityManagerInterface $em;
    private MockClock $relogio;
    private Tenant $tenant;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->relogio = new MockClock(new \DateTimeImmutable(self::AGORA));
        $this->tenant = TenantFactory::createOne()->_real();
    }

    protected function tearDown(): void
    {
        $this->apagarPlanilhasGuardadas();
        parent::tearDown();
    }

    #[TestDox('A prévia conta o que vai acontecer e não grava nada')]
    public function testPreviaNaoGrava(): void
    {
        $previa = $this->importar()->prever($this->primarioDe($this->tenant), $this->tenant, self::CABECALHO . "Ana;(61) 99999-0001;;Sim;Ficha\nBia;61 99999-0002;Clientes;;\n");

        self::assertSame([2, 0, 0, 1, 1], [$previa->novos, $previa->jaExistiam, $previa->totalDeInvalidos, $previa->consentimentos, $previa->etiquetasNaoUsadas]);
        self::assertSame(0, $this->em->getRepository(ContatoDoWhatsapp::class)->count(['tenant' => $this->tenant]));
        self::assertSame(0, $this->em->getRepository(ConsentimentoDoWhatsapp::class)->count(['tenant' => $this->tenant]));
        self::assertNull($this->evento(ImportarContatosDoWhatsappUseCase::ACAO_NA_TRILHA));
    }

    #[TestDox('O cabeçalho é ignorado e os contatos novos nascem com o nome e o telefone da planilha')]
    public function testCabecalhoIgnoradoECriaContatos(): void
    {
        $resultado = $this->confirmar(self::CABECALHO . "Ana Souza;(61) 99999-0001;;;\n");

        self::assertSame([1, 0, 0], [$resultado->importados, $resultado->jaExistiam, $resultado->totalDeInvalidos]);
        $contato = $this->contato('5561999990001');
        self::assertSame('Ana Souza', $contato?->getNome());
        self::assertSame($this->relogio->now()->format('c'), $contato?->getCriadoEm()->format('c'));
    }

    #[TestDox('Separador vírgula, sem cabeçalho')]
    public function testSeparadorVirgula(): void
    {
        $resultado = $this->confirmar("Bia,61 99999-0002,,sim,Formulário\n\"Silva, Caio\",61999990003,,,\n");

        self::assertSame(2, $resultado->importados);
        self::assertSame('Silva, Caio', $this->contato('5561999990003')?->getNome());
        self::assertSame(SituacaoDoConsentimento::Concedido, $this->contato('5561999990002')?->getConsentimento());
    }

    #[TestDox('Telefone vazio, inválido ou repetido na planilha: linha inválida com o número e o motivo')]
    public function testLinhasInvalidas(): void
    {
        $resultado = $this->confirmar(self::CABECALHO . "Carlos;;;;\nDavi;123;;;\nEva;(61) 99999-0004;;;\nEva de novo;5561999990004;;;\n");

        self::assertSame(1, $resultado->importados);
        self::assertSame(3, $resultado->totalDeInvalidos);
        self::assertSame([
            ['linha' => 2, 'motivo' => ImportarContatosDoWhatsappUseCase::SEM_TELEFONE],
            ['linha' => 3, 'motivo' => ImportarContatosDoWhatsappUseCase::TELEFONE_INVALIDO],
            ['linha' => 5, 'motivo' => sprintf(ImportarContatosDoWhatsappUseCase::TELEFONE_REPETIDO, 4)],
        ], $resultado->invalidos);
        self::assertSame('Eva', $this->contato('5561999990004')?->getNome(), 'a primeira linha do telefone é a que vale');
    }

    #[TestDox('A lista de inválidos para em 50 itens; o total conta todos')]
    public function testInvalidosListadosAte50(): void
    {
        $resultado = $this->confirmar(self::CABECALHO . str_repeat("X;123;;;\n", 60) . "Fábio;61999990005;;;\n");

        self::assertCount(PlanoDaImportacao::MAXIMO_DE_INVALIDOS_LISTADOS, $resultado->invalidos);
        self::assertSame(60, $resultado->totalDeInvalidos);
        self::assertSame(1, $resultado->importados);
    }

    #[TestDox('Telefone que já é de um contato do escritório: conta como "já existia" e o contato não muda')]
    public function testDuplicadoNoBanco(): void
    {
        $existente = $this->contatoExistente($this->tenant, '5561999990006', 'Nome antigo');

        $resultado = $this->confirmar(self::CABECALHO . "Nome novo;(61) 99999-0006;;;\n");

        self::assertSame([0, 1], [$resultado->importados, $resultado->jaExistiam]);
        self::assertSame('Nome antigo', $existente->getNome());
        self::assertSame(1, $this->em->getRepository(ContatoDoWhatsapp::class)->count(['tenant' => $this->tenant]));
    }

    #[TestDox('O mesmo telefone em OUTRO escritório não conta: o contato é criado neste, e o do outro fica intacto')]
    public function testMesmoTelefoneEmOutroEscritorio(): void
    {
        $outro = TenantFactory::createOne()->_real();
        $doOutro = $this->contatoExistente($outro, '5561999990007', 'Do outro');

        $resultado = $this->confirmar(self::CABECALHO . "Deste;(61) 99999-0007;;Sim;Ficha\n");

        self::assertSame([1, 0], [$resultado->importados, $resultado->jaExistiam]);
        self::assertSame('Deste', $this->contato('5561999990007')?->getNome());
        self::assertSame(SituacaoDoConsentimento::Sem, $doOutro->getConsentimento());
        self::assertSame(0, $this->em->getRepository(ConsentimentoDoWhatsapp::class)->count(['contato' => $doOutro]));
    }

    #[TestDox('Consentimento "sim": registro de importação com a declaração, a origem e a chave da planilha guardada; a trilha só tem contagens e a chave')]
    public function testConsentimentoComProva(): void
    {
        $csv = self::CABECALHO . "Gil;(61) 99999-0008;;Sim;Ficha de atendimento\nHelena;(61) 99999-0009;;s;\n";
        $usuario = $this->primarioDe($this->tenant);

        $resultado = $this->importar()->confirmar($usuario, $this->tenant, $csv, true);

        self::assertSame(2, $resultado->consentimentosRegistrados);
        $gil = $this->contato('5561999990008');
        self::assertSame(SituacaoDoConsentimento::Concedido, $gil?->getConsentimento());
        $registro = $this->em->getRepository(ConsentimentoDoWhatsapp::class)->findOneBy(['contato' => $gil]);
        self::assertNotNull($registro);
        self::assertSame(TipoDeConsentimento::Concedido, $registro->getTipo());
        self::assertSame(OrigemDoConsentimento::Importacao, $registro->getOrigem());
        self::assertSame($usuario->getId(), $registro->getRegistradoPor()?->getId());
        self::assertSame(ImportarContatosDoWhatsappUseCase::DECLARACAO . ' Origem informada: Ficha de atendimento', $registro->getTextoDaDeclaracao());
        $chave = (string) $registro->getImportacaoChave();
        self::assertStringEndsWith('.csv', $chave);
        self::assertSame($csv, $this->armazenamento()->ler(ChavesDeWhatsapp::planilhaDeImportacao($this->tenant, $chave)));

        $helena = $this->em->getRepository(ConsentimentoDoWhatsapp::class)->findOneBy(['contato' => $this->contato('5561999990009')]);
        self::assertSame(ImportarContatosDoWhatsappUseCase::DECLARACAO, $helena?->getTextoDaDeclaracao());
        self::assertSame($chave, $helena?->getImportacaoChave(), 'a mesma planilha prova os dois');

        $evento = $this->evento(ImportarContatosDoWhatsappUseCase::ACAO_NA_TRILHA);
        self::assertSame(CategoriaDaTrilha::Importacao, $evento?->getCategoria());
        self::assertSame($chave, $evento?->getDados()['planilha'] ?? null);
        self::assertSame(2, $evento?->getDados()['importados'] ?? null);
        $dados = (string) json_encode($evento?->getDados());
        foreach (['Gil', 'Helena', '99999', 'Ficha'] as $pessoal) {
            self::assertStringNotContainsString($pessoal, $dados);
        }
    }

    #[TestDox('Sem consentimento o contato é importado do mesmo jeito (B14), e nenhuma planilha fica guardada')]
    public function testSemConsentimentoImportaMesmoAssim(): void
    {
        $resultado = $this->confirmar(self::CABECALHO . "Ivo;(61) 99999-0010;;Não;\nJuca;(61) 99999-0011;;;\n");

        self::assertSame([2, 0], [$resultado->importados, $resultado->consentimentosRegistrados]);
        self::assertSame(SituacaoDoConsentimento::Sem, $this->contato('5561999990010')?->getConsentimento());
        self::assertSame(0, $this->em->getRepository(ConsentimentoDoWhatsapp::class)->count(['tenant' => $this->tenant]));
        self::assertNull($this->evento(ImportarContatosDoWhatsappUseCase::ACAO_NA_TRILHA)?->getDados()['planilha'] ?? null);
    }

    #[TestDox('Quem pediu para sair não volta por planilha; quem já consentiu não ganha registro repetido')]
    public function testDescadastradoEConsentidoNaoMudam(): void
    {
        $saiu = $this->contatoExistente($this->tenant, '5561999990012', 'Saiu');
        $saiu->mudarConsentimento(TipoDeConsentimento::Retirado);
        $jaTinha = $this->contatoExistente($this->tenant, '5561999990013', 'Já tinha');
        $jaTinha->mudarConsentimento(TipoDeConsentimento::Concedido);
        $this->em->flush();

        $resultado = $this->confirmar(self::CABECALHO . "Saiu;(61) 99999-0012;;Sim;\nJá tinha;(61) 99999-0013;;Sim;\n");

        self::assertSame([0, 2, 0, 1], [$resultado->importados, $resultado->jaExistiam, $resultado->consentimentosRegistrados, $resultado->descadastrosMantidos]);
        self::assertSame(SituacaoDoConsentimento::Retirado, $saiu->getConsentimento());
        self::assertSame(0, $this->em->getRepository(ConsentimentoDoWhatsapp::class)->count(['tenant' => $this->tenant]));
    }

    #[TestDox('Declaração não marcada: nada é importado')]
    public function testDeclaracaoNaoMarcada(): void
    {
        try {
            $this->importar()->confirmar($this->primarioDe($this->tenant), $this->tenant, self::CABECALHO . "Ana;(61) 99999-0001;;Sim;\n", false);
            self::fail('Deveria exigir a declaração.');
        } catch (PedidoRecusadoNoWhatsapp $e) {
            self::assertSame(ImportarContatosDoWhatsappUseCase::SEM_DECLARACAO, $e->getMessage());
        }
        self::assertSame(0, $this->em->getRepository(ContatoDoWhatsapp::class)->count(['tenant' => $this->tenant]));
    }

    #[TestDox('Planilha só com o cabeçalho: "Planilha vazia."')]
    public function testPlanilhaVazia(): void
    {
        $this->expectExceptionObject(new PedidoRecusadoNoWhatsapp(PlanilhaDeContatos::VAZIA));
        $this->importar()->prever($this->primarioDe($this->tenant), $this->tenant, self::CABECALHO);
    }

    #[TestDox('Mais de 5.000 linhas: recusada antes de gravar')]
    public function testLimiteDeLinhas(): void
    {
        try {
            $this->confirmar(self::CABECALHO . str_repeat("X;61999990014;;;\n", PlanilhaDeContatos::LINHAS + 1));
            self::fail('Deveria recusar a planilha longa.');
        } catch (PedidoRecusadoNoWhatsapp $e) {
            self::assertSame(PlanilhaDeContatos::LONGA, $e->getMessage());
        }
        self::assertSame(0, $this->em->getRepository(ContatoDoWhatsapp::class)->count(['tenant' => $this->tenant]));
    }

    #[TestDox('Só o primário prevê e importa')]
    public function testSoOPrimarioImporta(): void
    {
        $colaborador = $this->colaboradorDe($this->tenant);
        $csv = self::CABECALHO . "Ana;(61) 99999-0001;;;\n";

        foreach ([fn () => $this->importar()->prever($colaborador, $this->tenant, $csv), fn () => $this->importar()->confirmar($colaborador, $this->tenant, $csv, true)] as $passo) {
            try {
                $passo();
                self::fail('Deveria exigir o primário.');
            } catch (SoOPrimarioConectaOWhatsappException) {
            }
        }
        self::assertSame(0, $this->em->getRepository(ContatoDoWhatsapp::class)->count(['tenant' => $this->tenant]));
    }

    #[TestDox('Primário de OUTRO escritório não importa neste')]
    public function testPrimarioDeOutroEscritorio(): void
    {
        $outro = TenantFactory::createOne()->_real();

        $this->expectException(SoOPrimarioConectaOWhatsappException::class);
        $this->importar()->confirmar($this->primarioDe($outro), $this->tenant, self::CABECALHO . "Ana;(61) 99999-0001;;;\n", true);
    }

    #[TestDox('Planilha de todos os contatos: nome do arquivo com a data, BOM, colunas do desenho e a contagem de mensagens sem as notas')]
    public function testExportaContatos(): void
    {
        $ana = $this->contatoExistente($this->tenant, '5561999990001', 'Ana');
        $ana->mudarConsentimento(TipoDeConsentimento::Concedido);
        $conversa = $this->conversaCom($ana, 2, 1);
        $this->contatoExistente($this->tenant, '5561999990002', 'Bia');
        $primario = $this->primarioDe($this->tenant);

        $planilha = $this->exportar()->contatos($primario, $this->tenant);

        self::assertSame('contatos-whatsapp-2026-12-18.csv', $planilha->nomeDoArquivo);
        self::assertSame(2, $planilha->linhas);
        self::assertSame([
            "\u{FEFF}Nome;Telefone;Situação;Responsável;Pasta;Etiquetas;Consentimento;Descadastrado;Bloqueado;Primeiro contato;Mensagens",
            'Ana;(61) 99999-0001;Aberta;;;;Sim;Não;Não;18/12/2026;2',
            'Bia;(61) 99999-0002;Sem conversa;;;;Não;Não;Não;18/12/2026;0',
        ], explode("\n", $planilha->conteudo));
        self::assertNotNull($conversa->getId());
        $evento = $this->evento(ExportarContatosDoWhatsappUseCase::ACAO_NA_TRILHA);
        self::assertSame(CategoriaDaTrilha::Exportacao, $evento?->getCategoria());
        self::assertSame(['tipo' => 'contatos', 'quantidade' => 2], [
            'tipo' => $evento?->getDados()['tipo'] ?? null,
            'quantidade' => $evento?->getDados()['quantidade'] ?? null,
        ]);
        self::assertSame($primario->getId(), $evento?->getUsuario()?->getId());
    }

    #[TestDox('A planilha exportada volta como importação: todos "já existiam"')]
    public function testExportadaVoltaComoImportacao(): void
    {
        $this->contatoExistente($this->tenant, '5561999990001', '=Ana');
        $this->contatoExistente($this->tenant, '5561999990002', 'Bia');
        $primario = $this->primarioDe($this->tenant);

        $previa = $this->importar()->prever($primario, $this->tenant, $this->exportar()->contatos($primario, $this->tenant)->conteudo);

        self::assertSame([0, 2, 0], [$previa->novos, $previa->jaExistiam, $previa->totalDeInvalidos]);
    }

    #[TestDox('Outro escritório não vaza em nenhuma das três planilhas')]
    public function testOutroEscritorioNaoVaza(): void
    {
        $outro = TenantFactory::createOne()->_real();
        $this->conversaCom($this->contatoExistente($outro, '5561988880000', 'Pessoa do outro'), 1, 0);
        $bloqueado = $this->contatoExistente($outro, '5561988880001', 'Bloqueado do outro');
        $bloqueado->bloquear(null, $this->relogio->now());
        $this->em->flush();
        $this->contatoExistente($this->tenant, '5561999990001', 'Ana');
        $primario = $this->primarioDe($this->tenant);

        foreach (['contatos', 'elegiveis', 'excluidos'] as $tipo) {
            $conteudo = $this->exportar()->{$tipo}($primario, $this->tenant)->conteudo;
            self::assertStringNotContainsString('do outro', $conteudo, $tipo);
            self::assertStringNotContainsString('98888', $conteudo, $tipo);
        }
    }

    #[TestDox('Célula que a planilha leria como fórmula sai com apóstrofo')]
    public function testFormulaNeutralizada(): void
    {
        $this->contatoExistente($this->tenant, '5561999990001', '=HIPERLINK("http://x";"clique")');
        $this->contatoExistente($this->tenant, '5561999990002', '+1+1');

        $conteudo = $this->exportar()->contatos($this->primarioDe($this->tenant), $this->tenant)->conteudo;

        self::assertStringContainsString("\n\"'=HIPERLINK(\"\"http://x\"\";\"\"clique\"\")\";", $conteudo);
        self::assertStringContainsString("\n'+1+1;", $conteudo);
        self::assertStringNotContainsString("\n=", $conteudo);
        self::assertStringNotContainsString("\n+", $conteudo);
    }

    #[TestDox('Elegíveis e excluídos seguem o público do envio: o excluído sai com o motivo do desenho')]
    public function testElegiveisEExcluidos(): void
    {
        $ana = $this->contatoExistente($this->tenant, '5561999990001', 'Ana');
        $this->conversaCom($ana, 1, 0);
        $bloqueado = $this->contatoExistente($this->tenant, '5561999990002', 'Bruno');
        $bloqueado->bloquear(null, $this->relogio->now());
        $saiu = $this->contatoExistente($this->tenant, '5561999990003', 'Carla');
        $saiu->mudarConsentimento(TipoDeConsentimento::Retirado);
        $this->em->flush();
        $primario = $this->primarioDe($this->tenant);

        $elegiveis = $this->exportar()->elegiveis($primario, $this->tenant);
        $excluidos = $this->exportar()->excluidos($primario, $this->tenant);

        self::assertSame('envio-elegiveis-2026-12-18.csv', $elegiveis->nomeDoArquivo);
        self::assertSame([
            "\u{FEFF}Nome;Telefone;Etiquetas;Pasta;Responsável;Consentimento;Última mensagem",
            'Ana;(61) 99999-0001;;;;Não;18/12/2026 09:00',
        ], explode("\n", $elegiveis->conteudo));
        self::assertSame('envio-excluidos-2026-12-18.csv', $excluidos->nomeDoArquivo);
        self::assertSame([
            "\u{FEFF}Nome;Telefone;Motivo da exclusão",
            'Bruno;(61) 99999-0002;' . MotivoForaDoEnvio::Bloqueado->rotulo(),
            'Carla;(61) 99999-0003;' . MotivoForaDoEnvio::Descadastrado->rotulo(),
        ], explode("\n", $excluidos->conteudo));
        self::assertSame(2, $this->evento(ExportarContatosDoWhatsappUseCase::ACAO_NA_TRILHA)?->getDados()['quantidade'] ?? null);
    }

    #[TestDox('Só o primário exporta')]
    public function testSoOPrimarioExporta(): void
    {
        $colaborador = $this->colaboradorDe($this->tenant);

        foreach (['contatos', 'elegiveis', 'excluidos'] as $tipo) {
            try {
                $this->exportar()->{$tipo}($colaborador, $this->tenant);
                self::fail('Deveria exigir o primário: ' . $tipo);
            } catch (SoOPrimarioConectaOWhatsappException) {
            }
        }
        self::assertNull($this->evento(ExportarContatosDoWhatsappUseCase::ACAO_NA_TRILHA));
    }

    #[TestDox('O modelo para baixar: cabeçalho e três exemplos fictícios, que a própria importação aceita')]
    public function testModelo(): void
    {
        $modelo = $this->exportar()->modelo();

        self::assertSame('modelo-importacao-whatsapp.csv', $modelo->nomeDoArquivo);
        $linhas = explode("\n", $modelo->conteudo);
        self::assertCount(4, $linhas);
        self::assertSame("\u{FEFF}Nome;Telefone;Etiqueta;Consentimento;Origem do consentimento", $linhas[0]);

        $previa = $this->importar()->prever($this->primarioDe($this->tenant), $this->tenant, $modelo->conteudo);
        self::assertSame([3, 0, 2, 2], [$previa->novos, $previa->totalDeInvalidos, $previa->consentimentos, $previa->etiquetasNaoUsadas]);
    }

    private function confirmar(string $csv): ResultadoDaImportacao
    {
        return $this->importar()->confirmar($this->primarioDe($this->tenant), $this->tenant, $csv, true);
    }

    private function contato(string $digitos): ?ContatoDoWhatsapp
    {
        return $this->em->getRepository(ContatoDoWhatsapp::class)->findOneBy(['tenant' => $this->tenant, 'telefoneE164' => $digitos]);
    }

    private function contatoExistente(Tenant $tenant, string $digitos, string $nome): ContatoDoWhatsapp
    {
        $contato = new ContatoDoWhatsapp($tenant, TelefoneE164::deDigitos($digitos), null, $this->relogio->now());
        $contato->definirNome($nome);
        $this->em->persist($contato);
        $this->em->flush();

        return $contato;
    }

    /** Uma conversa com mensagens recebidas do contato (a última uma hora antes de agora) e notas internas. */
    private function conversaCom(ContatoDoWhatsapp $contato, int $recebidas, int $notas): ConversaDoWhatsapp
    {
        $tenant = $contato->getTenant();
        \assert(null !== $tenant);
        $conversa = new ConversaDoWhatsapp($tenant, $contato);
        $momento = $this->relogio->now()->modify('-1 hour');
        $conversa->receberDoCliente($momento, 'Oi');
        $this->em->persist($conversa);
        for ($i = 0; $i < $recebidas; ++$i) {
            $this->em->persist(MensagemDoWhatsapp::recebida($conversa, null, 'wamid.exp.' . uniqid('', true), TipoDeMensagem::Texto, 'Oi', $momento, $momento));
        }
        for ($i = 0; $i < $notas; ++$i) {
            $this->em->persist(MensagemDoWhatsapp::nota($conversa, null, 'Nota da equipe', $this->primarioDe($tenant), $momento));
        }
        $this->em->flush();

        return $conversa;
    }

    private function evento(string $acao): ?EventoDaTrilhaDoWhatsapp
    {
        return $this->em->getRepository(EventoDaTrilhaDoWhatsapp::class)->findOneBy(['acao' => $acao, 'tenant' => $this->tenant], ['id' => 'DESC']);
    }

    private function armazenamento(): ArmazenamentoDeArquivos
    {
        return static::getContainer()->get(ArmazenamentoDeArquivos::class);
    }

    /** As planilhas guardadas como prova moram fora do banco: o rollback do DAMA não as leva. */
    private function apagarPlanilhasGuardadas(): void
    {
        if (!$this->em->isOpen()) {
            return;
        }
        foreach ($this->em->getRepository(ConsentimentoDoWhatsapp::class)->findBy(['tenant' => $this->tenant]) as $registro) {
            if (null !== $registro->getImportacaoChave()) {
                $this->armazenamento()->excluir(ChavesDeWhatsapp::planilhaDeImportacao($this->tenant, $registro->getImportacaoChave()));
            }
        }
    }

    private function primario(): PrimarioDoWhatsapp
    {
        $c = static::getContainer();

        return new PrimarioDoWhatsapp($c->get(UserTenantRepository::class), $c->get(RegraDosPrimarios::class));
    }

    private function trilha(): TrilhaDoWhatsapp
    {
        return static::getContainer()->get(TrilhaDoWhatsapp::class);
    }

    private function importar(): ImportarContatosDoWhatsappUseCase
    {
        return new ImportarContatosDoWhatsappUseCase(
            $this->em,
            new NormalizadorDeTelefoneDoBrasil(),
            new RegistroDeConsentimento($this->em, $this->trilha(), $this->relogio),
            $this->primario(),
            $this->trilha(),
            $this->armazenamento(),
            static::getContainer()->get(TransacaoComArquivoNovo::class),
            $this->relogio,
        );
    }

    private function exportar(): ExportarContatosDoWhatsappUseCase
    {
        return new ExportarContatosDoWhatsappUseCase($this->em, new PublicoDoEnvio($this->em), $this->primario(), $this->trilha(), $this->relogio);
    }
}
