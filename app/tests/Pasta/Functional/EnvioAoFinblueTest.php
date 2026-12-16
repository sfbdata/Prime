<?php

declare(strict_types=1);

namespace App\Tests\Pasta\Functional;

use App\Controller\PastaController;
use App\Entity\Auth\User;
use App\Entity\Auth\UserTenant;
use App\Entity\Permission\Permission;
use App\Entity\Tenant\Tenant;
use App\Entity\Tenant\TenantRole;
use App\Entity\Tenant\TenantRolePermission;
use App\Integracao\Entity\EventoDaIntegracaoFinblue;
use App\Integracao\Entity\IntegracaoFinblue;
use App\Integracao\DTO\PedidoDeVinculoInput;
use App\Integracao\Repository\DocumentosParaOFinblueRepository;
use App\Integracao\Repository\IntegracaoFinblueRepository;
use App\Integracao\Service\CodigoDeVinculo;
use App\Integracao\Service\ContaDoEscritorioNoAr;
use App\Integracao\Service\TokenDoFinblue;
use App\Integracao\UseCase\VincularPeloFinblueUseCase;
use App\Pasta\Armazenamento\ChavesDePasta;
use App\Pasta\Controller\PastaDocumentoFinblueController;
use App\Pasta\Entity\CadeadoDaPasta;
use App\Pasta\Entity\ModoDoCadeado;
use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\PastaDocumento;
use App\Pasta\Entity\PastaProcesso;
use App\Pasta\Repository\PastaDocumentoRepository;
use App\Pasta\UseCase\EditarPecaTextoUseCase;
use App\Processo\Entity\Processo;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Shared\Armazenamento\ChaveDeArquivo;
use App\Shared\Armazenamento\FonteDeConteudo;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use App\Shared\Doctrine\Filter\AcessoALixeira;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;

/**
 * "Enviar ao FinBlue?" na aba Documentos, de ponta a ponta (spec docs-pasta-finblue-1512, D1): o que a tela recebe no
 * `#pexDados`, a resposta gravada pela rota e o que o FinBlue passa a ler nas três rotas dele.
 *
 * O arquivo existe de verdade no armazenamento: o 404 da rota do arquivo vem sempre da regra, nunca de arquivo ausente.
 */
#[CoversClass(PastaDocumentoFinblueController::class)]
#[CoversClass(PastaController::class)]
final class EnvioAoFinblueTest extends JusPrimeWebTestCase
{
    private const CONTEUDO = '%PDF-1.4 documento de teste do envio ao FinBlue';

    private KernelBrowser $client;
    private Tenant $tenant;
    private User $admin;
    private Pasta $pasta;
    private string $token = '';

    /** @var list<ChaveDeArquivo> */
    private array $gravados = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->instalarCsrfStorage();
        [$this->admin, $this->tenant] = $this->criarEscritorio();
        $this->pasta = $this->criarPasta($this->tenant);
        $this->logarComTenant($this->client, $this->admin, $this->tenant);
    }

    protected function tearDown(): void
    {
        $armazenamento = static::getContainer()->get(ArmazenamentoDeArquivos::class);
        foreach ($this->gravados as $chave) {
            $armazenamento->excluir($chave);
        }
        $this->gravados = [];

        parent::tearDown();
    }

    // ── a pergunta na tela ──────────────────────────────────────────────────────

    #[TestDox('a aba pergunta nos dois tipos reconhecidos pelo nome, com a rota e o token, e não pergunta nos outros')]
    public function testPerguntaNaAba(): void
    {
        $this->vincular();
        $rg = $this->documento('RG do cliente.pdf');
        $contrato = $this->documento('contrato_de_honorarios.pdf', PastaDocumento::CATEGORIA_PECA);
        $peticao = $this->documento('Petição inicial.pdf');
        $exata = $this->documento('RG da esposa.pdf', PastaDocumento::CATEGORIA_IDENTIFICACAO);

        $pergunta = $this->naTela($rg) ?? self::fail('não perguntou');
        self::assertSame(['tipo', 'confirmado', 'url', 'csrf'], array_keys($pergunta));
        self::assertSame(['identificacao', false, "/pasta/documento/{$rg->getId()}/finblue"], [$pergunta['tipo'], $pergunta['confirmado'], $pergunta['url']]);
        self::assertSame('contrato_honorarios', $this->naTela($contrato)['tipo'] ?? null);
        self::assertNull($this->naTela($peticao));
        self::assertNull($this->naTela($exata), 'a categoria exata já decide');

        $this->client->request('POST', $pergunta['url'], ['_token' => $pergunta['csrf'], 'tipo' => $pergunta['tipo'], 'enviar' => '1']);
        self::assertResponseIsSuccessful('o que a tela recebeu basta para responder');
    }

    /** @return iterable<string, array{string}> */
    public static function semPergunta(): iterable
    {
        yield 'escritório sem vínculo' => ['sem_vinculo'];
        yield 'chave daquele tipo desligada' => ['chave_desligada'];
        yield 'pasta com cadeado' => ['cadeado'];
        yield 'processo em sigilo' => ['sigilo'];
        yield 'processo marcado em segredo' => ['segredo_manual'];
        yield 'quem só vê a pasta' => ['leitor'];
    }

    #[TestDox('não pergunta, e a rota recusa o Sim: $_dataName')]
    #[DataProvider('semPergunta')]
    public function testSemPergunta(string $caso): void
    {
        if ($caso !== 'sem_vinculo') {
            $this->vincular(identificacao: $caso !== 'chave_desligada');
        }
        $doc = $this->documento('RG do cliente.pdf');
        match ($caso) {
            'cadeado' => $this->trancar(),
            'sigilo' => $this->vincularProcesso(1),
            'segredo_manual' => $this->vincularProcesso(null, true),
            'leitor' => $this->logarComTenant($this->client, $this->criarLeitor(), $this->tenant),
            default => null,
        };

        self::assertNull($this->naTela($doc));
        $recusa = $this->responder($doc, true);
        self::assertResponseStatusCodeSame($caso === 'leitor' ? 403 : 422);
        if ($caso === 'leitor') {
            // Quem recusa primeiro é a trava geral de quem só vê a pasta; a do UseCase tem teste de unidade.
            self::assertSame('Você só pode ver esta pasta: para alterar, peça permissão de edição.', $recusa['erro']);
        }
        self::assertNull($this->gravado($doc)['finblue_enviar']);
    }

    #[TestDox('pasta excluída e documento na lixeira: não perguntam, e a rota recusa o Sim')]
    public function testExcluidaELixeira(): void
    {
        $this->vincular();
        $naLixeira = $this->documento('RG do cliente.pdf');
        $this->sql('UPDATE pasta_documento SET excluido_em = now() WHERE id = :id', ['id' => $naLixeira->getId()]);
        self::assertNotContains($naLixeira->getId(), array_column($this->aba()['arquivos'], 'id'));
        $this->responder($naLixeira, true);
        self::assertResponseStatusCodeSame(404);

        $doc = $this->documento('RG da esposa.pdf');
        $this->sql('UPDATE pasta SET excluida_em = now() WHERE id = :id', ['id' => $this->pasta->getId()]);
        self::assertNull($this->naTela($doc));
        $this->responder($doc, true);
        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->gravado($doc)['finblue_enviar']);
    }

    #[TestDox('cinco documentos a perguntar custam as mesmas consultas de um')]
    public function testSemConsultaPorDocumento(): void
    {
        $this->vincular();
        $this->documento('RG 1.pdf');
        $this->aba(); // aquece o que só a primeira abertura carrega
        $comUm = $this->consultasDaAba();
        foreach (range(2, 5) as $n) {
            $this->documento("RG {$n}.pdf");
        }
        $comCinco = $this->consultasDaAba();

        self::assertCount(5, array_filter(array_column($this->aba()['arquivos'], 'finblue')));
        self::assertSame($comUm, $comCinco);
    }

    // ── as respostas ────────────────────────────────────────────────────────────

    #[TestDox('sem resposta não sai em rota nenhuma; com o Sim sai nas três, com o tipo confirmado, e o alterado_em continua o do documento')]
    public function testSim(): void
    {
        $this->vincular();
        $doc = $this->documento('RG do cliente.pdf');
        $this->sql("UPDATE pasta_documento SET uploaded_at = '2026-12-01 10:00:00' WHERE id = :id", ['id' => $doc->getId()]);
        self::assertFalse($this->naTela($doc)['confirmado'] ?? null);
        $this->naoSai($doc);

        $resposta = $this->responder($doc, true);

        self::assertResponseIsSuccessful();
        self::assertTrue($resposta['ok']);
        self::assertTrue($resposta['finblue']['confirmado']);
        self::assertTrue($this->naTela($doc)['confirmado'] ?? null, 'a aba mostra o selo e o "Não enviar mais"');
        $gravado = $this->gravado($doc);
        self::assertSame([true, 'identificacao', $this->admin->getId()], [$gravado['finblue_enviar'], $gravado['finblue_tipo'], $gravado['finblue_respondido_por_id']]);
        self::assertNotNull($gravado['finblue_respondido_em']);
        $item = $this->sai($doc, 'identificacao');
        // D9: a marca é a do documento. Quem avisa o FinBlue do que volta a valer é o id novo na rota de ids.
        self::assertStringStartsWith('2026-12-01T10:00:00', $item['alterado_em']);
    }

    #[TestDox('com o Não, o documento não sai e a pergunta não volta, nem renomeando o arquivo')]
    public function testNao(): void
    {
        $this->vincular();
        $doc = $this->documento('RG do cliente.pdf');

        self::assertNull($this->responder($doc, false)['finblue']);
        self::assertFalse($this->gravado($doc)['finblue_enviar']);
        self::assertNull($this->naTela($doc));
        self::assertNull($this->editar($doc, 'RG atualizado', PastaDocumento::CATEGORIA_DEMAIS)['finblue']);
        self::assertNull($this->naTela($doc));
        $this->responder($doc, true);
        self::assertResponseStatusCodeSame(422, 'quem disse Não não é perguntado de novo');
        $this->naoSai($doc);
    }

    #[TestDox('"Não enviar mais ao FinBlue" desfaz o Sim: some das três rotas e a pergunta não volta')]
    public function testDesfazerOSim(): void
    {
        $this->vincular();
        $doc = $this->documento('RG do cliente.pdf');
        $this->responder($doc, true);
        $this->sai($doc, 'identificacao');

        $this->entrar();
        self::assertNull($this->responder($doc, false)['finblue']);

        self::assertResponseIsSuccessful();
        self::assertNull($this->naTela($doc));
        $this->naoSai($doc);
    }

    #[TestDox('a resposta vira uma frase na linha do tempo da pasta')]
    public function testLinhaDoTempo(): void
    {
        $this->vincular();
        $this->responder($this->documento('RG do cliente.pdf'), true);

        $this->client->request('GET', '/pasta/' . $this->pasta->getId());
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Envio ao FinBlue confirmado', $html);
        self::assertStringNotContainsString('enviarAoFinblue', $html);
        self::assertStringNotContainsString('respondidoAoFinblue', $html);
    }

    // ── guardas da rota ─────────────────────────────────────────────────────────

    #[TestDox('token errado 400, tipo ou resposta fora do formato 422, tipo diferente do mostrado 422: nada é gravado')]
    public function testPedidoRecusado(): void
    {
        $this->vincular();
        $doc = $this->documento('RG do cliente.pdf');
        $certo = ['_token' => 'TOKEN_pasta_documento_finblue_' . $doc->getId(), 'tipo' => 'identificacao', 'enviar' => '1'];

        foreach ([[['_token' => 'errado'], 400], [['_token' => ''], 400], [['tipo' => 'outro'], 422], [['enviar' => 'sim'], 422], [['enviar' => ''], 422], [['tipo' => 'contrato_honorarios'], 422]] as [$troca, $status]) {
            $resposta = $this->postar($doc, $troca + $certo);
            self::assertResponseStatusCodeSame($status);
            self::assertNotEmpty($resposta['erro']);
            self::assertStringNotContainsString('pasta_documentos.', $resposta['erro'], 'a mensagem tem tradução');
        }
        self::assertNull($this->gravado($doc)['finblue_enviar']);
    }

    #[TestDox('usuário de outro escritório: 404 igual ao de um id que não existe, e nada é gravado')]
    public function testOutroEscritorio(): void
    {
        $this->vincular();
        $doc = $this->documento('RG do cliente.pdf');
        [$intruso, $outro] = $this->criarEscritorio();
        $this->logarComTenant($this->client, $intruso, $outro);

        $recusa = $this->responder($doc, true);
        self::assertResponseStatusCodeSame(404);
        self::assertNull($this->gravado($doc)['finblue_enviar']);
        $this->sql('DELETE FROM pasta_documento WHERE id = :id', ['id' => $doc->getId()]);
        self::assertSame($this->responder($doc, true), $recusa);
    }

    // ── o que acontece depois da resposta ───────────────────────────────────────

    #[TestDox('categoria exata dada depois vale sobre a resposta: o Não passa a sair e o Sim sai com o tipo da categoria')]
    public function testCategoriaExataDepois(): void
    {
        $this->vincular();
        $negado = $this->documento('RG do cliente.pdf');
        $this->responder($negado, false);
        $this->editar($negado, 'RG do cliente', PastaDocumento::CATEGORIA_IDENTIFICACAO);
        $this->sai($negado, 'identificacao');

        $this->entrar();
        $confirmado = $this->documento('Contrato de honorários.pdf');
        $this->responder($confirmado, true);
        $this->editar($confirmado, 'Contrato de honorários', PastaDocumento::CATEGORIA_IDENTIFICACAO);
        $this->sai($confirmado, 'identificacao');
    }

    #[TestDox('categoria de outro tipo dada depois do Sim tira o documento da lista, e a pergunta volta')]
    public function testOutraCategoriaDepoisDoSim(): void
    {
        $this->vincular();
        $doc = $this->documento('RG do cliente.pdf');
        $this->responder($doc, true);

        $devolvido = $this->editar($doc, 'RG do cliente', PastaDocumento::CATEGORIA_PROCURACAO);

        self::assertFalse($devolvido['finblue']['confirmado'], 'a linha editada já volta com a pergunta');
        self::assertNull($this->gravado($doc)['finblue_enviar']);
        $this->naoSai($doc);
    }

    #[TestDox('renomear não muda a resposta: continua saindo com o tipo confirmado')]
    public function testRenomearDepoisDoSim(): void
    {
        $this->vincular();
        $doc = $this->documento('RG do cliente.pdf');
        $this->responder($doc, true);

        $this->editar($doc, 'Contrato de honorários', PastaDocumento::CATEGORIA_DEMAIS);

        self::assertSame(['identificacao', true], [$this->naTela($doc)['tipo'] ?? null, $this->naTela($doc)['confirmado'] ?? null]);
        self::assertSame('Contrato de honorários.pdf', $this->sai($doc, 'identificacao')['nome']);
    }

    #[TestDox('desligar a chave para de enviar sem apagar a resposta; ligar de novo volta a enviar')]
    public function testChaveDesligada(): void
    {
        $this->vincular();
        $doc = $this->documento('RG do cliente.pdf');
        $this->responder($doc, true);

        $this->sql('UPDATE integracao_finblue SET envia_identificacao = false WHERE tenant_id = :t', ['t' => $this->tenant->getId()]);
        $this->naoSai($doc);
        self::assertTrue($this->gravado($doc)['finblue_enviar']);

        $this->sql('UPDATE integracao_finblue SET envia_identificacao = true WHERE tenant_id = :t', ['t' => $this->tenant->getId()]);
        $this->sai($doc, 'identificacao');
    }

    #[TestDox('vínculo novo apaga o Sim e o Não deste escritório, até na lixeira, e deixa os do outro')]
    public function testVinculoNovo(): void
    {
        $this->vincular();
        $sim = $this->documento('RG 1.pdf');
        $nao = $this->documento('RG 2.pdf');
        $naLixeira = $this->documento('RG 3.pdf');
        foreach ([[$sim, true], [$nao, false], [$naLixeira, true]] as [$doc, $enviar]) {
            $this->responder($doc, $enviar);
        }
        $this->sql('UPDATE pasta_documento SET excluido_em = now() WHERE id = :id', ['id' => $naLixeira->getId()]);
        [, $outro] = $this->criarEscritorio();
        $alheio = $this->documento('RG 4.pdf', pasta: $this->criarPasta($outro));
        $this->sql("UPDATE pasta_documento SET finblue_enviar = true, finblue_tipo = 'identificacao' WHERE id = :id", ['id' => $alheio->getId()]);

        $codigo = CodigoDeVinculo::gerar();
        $integracao = $this->em()->getRepository(IntegracaoFinblue::class)->findOneBy(['tenant' => $this->tenant->getId()]);
        self::assertNotNull($integracao);
        $admin = $this->em()->find(User::class, $this->admin->getId()) ?? self::fail('admin sumiu');
        $integracao->desvincular(EventoDaIntegracaoFinblue::Desvinculado, new \DateTimeImmutable());
        $integracao->gerarCodigo(CodigoDeVinculo::resumo($codigo), $admin, new \DateTimeImmutable());
        $this->em()->flush();
        $this->em()->clear();
        $this->client->getCookieJar()->clear();
        $this->client->request('POST', '/api/finblue/vincular', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['codigo' => $codigo, 'organizacao' => ['id' => '99', 'nome' => 'Outra']], JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();

        foreach ([$sim, $nao, $naLixeira] as $doc) {
            $gravado = $this->gravado($doc);
            self::assertSame([null, null, null, null], [$gravado['finblue_enviar'], $gravado['finblue_tipo'], $gravado['finblue_respondido_por_id'], $gravado['finblue_respondido_em']]);
        }
        self::assertTrue($this->gravado($alheio)['finblue_enviar']);
    }

    #[TestDox('o documento confirmado que muda de pasta segue as regras da pasta nova; a resposta fica')]
    public function testMudarDePasta(): void
    {
        $this->vincular();
        $doc = $this->documento('RG do cliente.pdf');
        $this->responder($doc, true);
        $this->sai($doc, 'identificacao');
        $origem = $this->pasta;
        $this->pasta = $this->criarPasta($this->tenant);
        $this->trancar();

        $this->sql('UPDATE pasta_documento SET pasta_id = :p WHERE id = :id', ['p' => $this->pasta->getId(), 'id' => $doc->getId()]);
        $this->naoSai($doc);

        $this->sql('UPDATE pasta_documento SET pasta_id = :p WHERE id = :id', ['p' => $origem->getId(), 'id' => $doc->getId()]);
        $this->sai($doc, 'identificacao');
    }

    /** @return iterable<string, array{string}> */
    public static function fechamentos(): iterable
    {
        yield 'cadeado' => ['cadeado'];
        yield 'sigilo' => ['sigilo'];
        yield 'segredo manual' => ['segredo_manual'];
        yield 'pasta excluída' => ['excluida'];
        yield 'documento na lixeira' => ['lixeira'];
    }

    #[TestDox('o Sim não passa por cima do que nunca sai: $_dataName')]
    #[DataProvider('fechamentos')]
    public function testSimNaoFuraAsRegras(string $caso): void
    {
        $this->vincular();
        $doc = $this->documento('RG do cliente.pdf');
        $this->responder($doc, true);
        $this->sai($doc, 'identificacao');

        match ($caso) {
            'cadeado' => $this->trancar(),
            'sigilo' => $this->vincularProcesso(1),
            'segredo_manual' => $this->vincularProcesso(null, true),
            'excluida' => $this->sql('UPDATE pasta SET excluida_em = now() WHERE id = :id', ['id' => $this->pasta->getId()]),
            'lixeira' => $this->sql('UPDATE pasta_documento SET excluido_em = now() WHERE id = :id', ['id' => $doc->getId()]),
            default => self::fail($caso),
        };
        $this->naoSai($doc);
        if ($caso !== 'lixeira') {
            self::assertNull($this->naTela($doc), 'o selo "confirmado" só aparece no que de fato sai');
        }
    }

    #[TestDox('chave do tipo desligada: o selo some junto com a saída; ligada de novo, volta')]
    public function testSeloAcompanhaAChave(): void
    {
        $this->vincular();
        $doc = $this->documento('RG do cliente.pdf');
        $this->responder($doc, true);
        self::assertTrue($this->naTela($doc)['confirmado'] ?? null);

        $this->sql('UPDATE integracao_finblue SET envia_identificacao = false WHERE tenant_id = :t', ['t' => $this->tenant->getId()]);
        self::assertNull($this->naTela($doc));

        $this->sql('UPDATE integracao_finblue SET envia_identificacao = true WHERE tenant_id = :t', ['t' => $this->tenant->getId()]);
        self::assertTrue($this->naTela($doc)['confirmado'] ?? null);
    }

    /** @return iterable<string, array{string, string, ?string}> categoria, o que foi gravado e o tipo com que sai (nulo: não sai) */
    public static function simGravadoNoBanco(): iterable
    {
        yield 'Sim em "Demais"' => ['DEMAIS', "finblue_enviar = true, finblue_tipo = 'identificacao'", 'identificacao'];
        yield 'Sim em "Procuração"' => ['PROCURACAO', "finblue_enviar = true, finblue_tipo = 'contrato_honorarios'", 'contrato_honorarios'];
        yield 'Não em "Demais"' => ['DEMAIS', "finblue_enviar = false, finblue_tipo = 'identificacao'", null];
        yield 'Sim sem tipo' => ['DEMAIS', 'finblue_enviar = true', null];
        yield 'Sim de outro tipo em categoria exata: vale a categoria' => ['IDENTIFICACAO', "finblue_enviar = true, finblue_tipo = 'contrato_honorarios'", 'identificacao'];
        yield 'Não em categoria exata: a categoria vem primeiro' => ['CONTRATO', "finblue_enviar = false, finblue_tipo = 'contrato_honorarios'", 'contrato_honorarios'];
    }

    #[TestDox('a regra do SQL (categoria exata ou o Sim fora das exatas), com a resposta gravada direto no banco: $_dataName')]
    #[DataProvider('simGravadoNoBanco')]
    public function testRegraDoSqlComRespostaNoBanco(string $categoria, string $gravacao, ?string $tipo): void
    {
        $this->vincular();
        $doc = $this->documento('Documento qualquer.pdf', $categoria);
        $this->sql("UPDATE pasta_documento SET {$gravacao} WHERE id = :id", ['id' => $doc->getId()]);
        $this->aba(); // a primeira requisição do teste é a da tela; a da API vem depois, sem sessão

        $tipo === null ? $this->naoSai($doc) : $this->sai($doc, $tipo);
    }

    #[TestDox('editar o conteúdo do documento apaga o Sim: ele deixa de sair e a pergunta volta')]
    public function testEdicaoDoConteudoApagaOSim(): void
    {
        $this->vincular();
        $doc = $this->documento('RG do cliente.pdf');
        $this->responder($doc, true);
        $this->sai($doc, 'identificacao');
        $this->sql("UPDATE pasta_documento SET sha256 = :h WHERE id = :id", ['h' => hash('sha256', self::CONTEUDO), 'id' => $doc->getId()]);

        $editar = static::getContainer()->get(EditarPecaTextoUseCase::class);
        $editar->executar($this->em()->find(PastaDocumento::class, $doc->getId()) ?? self::fail('sumiu'), '<p>Texto novo</p>');

        self::assertNull($this->gravado($doc)['finblue_enviar']);
        $this->naoSai($doc);
        $this->entrar();
        self::assertFalse($this->naTela($doc)['confirmado'] ?? null, 'a pergunta volta');
    }

    #[TestDox('a trava relê o documento do banco por cima da memória; documento na lixeira ou de outro escritório não é travado')]
    public function testTravarERecarregar(): void
    {
        $this->vincular();
        $doc = $this->documento('RG do cliente.pdf');
        $repositorio = static::getContainer()->get(PastaDocumentoRepository::class);
        $emMemoria = $this->em()->find(PastaDocumento::class, $doc->getId()) ?? self::fail('sumiu');
        self::assertNull($emMemoria->getEnviarAoFinblue());
        // outra requisição respondeu e o documento da memória ficou velho
        $this->em()->getConnection()->executeStatement("UPDATE pasta_documento SET finblue_enviar = false, finblue_tipo = 'identificacao' WHERE id = :id", ['id' => $doc->getId()]);

        $travado = $this->em()->wrapInTransaction(fn (): bool => $repositorio->travarERecarregar($emMemoria, $this->tenant));

        self::assertTrue($travado);
        self::assertFalse($emMemoria->getEnviarAoFinblue(), 'o que está no banco agora');

        [, $outro] = $this->criarEscritorio();
        self::assertFalse($this->em()->wrapInTransaction(fn (): bool => $repositorio->travarERecarregar($emMemoria, $outro)), 'o tenant é parte da consulta');

        $this->em()->getConnection()->executeStatement('UPDATE pasta_documento SET excluido_em = now() WHERE id = :id', ['id' => $doc->getId()]);
        self::assertFalse($this->em()->wrapInTransaction(fn (): bool => $repositorio->travarERecarregar($emMemoria, $this->tenant)), 'na lixeira');
    }

    #[TestDox('se a transação do vínculo novo falha depois de apagar as respostas, as respostas voltam')]
    public function testVinculoQueFalhaNaoApagaAsRespostas(): void
    {
        $this->vincular();
        $doc = $this->documento('RG do cliente.pdf');
        $this->responder($doc, true);
        $codigo = CodigoDeVinculo::gerar();
        $integracao = $this->em()->getRepository(IntegracaoFinblue::class)->findOneBy(['tenant' => $this->tenant->getId()]) ?? self::fail('sem vínculo');
        $admin = $this->em()->find(User::class, $this->admin->getId()) ?? self::fail('admin sumiu');
        $integracao->desvincular(EventoDaIntegracaoFinblue::Desvinculado, new \DateTimeImmutable());
        $integracao->gerarCodigo(CodigoDeVinculo::resumo($codigo), $admin, new \DateTimeImmutable());
        $this->em()->flush();
        $this->em()->clear();

        $c = static::getContainer();
        $apagaEFalha = new class ($c->get(EntityManagerInterface::class), $c->get(AcessoALixeira::class)) extends DocumentosParaOFinblueRepository {
            public function esquecerRespostas(Tenant $tenant): void
            {
                parent::esquecerRespostas($tenant);

                throw new \RuntimeException('falha depois de apagar');
            }
        };
        $useCase = new VincularPeloFinblueUseCase(
            $c->get(IntegracaoFinblueRepository::class),
            $c->get(EscopoDeAuditoriaDePlataforma::class),
            $c->get(ClockInterface::class),
            $c->get(ContaDoEscritorioNoAr::class),
            $apagaEFalha,
        );

        try {
            $useCase->executar(PedidoDeVinculoInput::deCorpo(json_encode(['codigo' => $codigo, 'organizacao' => ['id' => '99', 'nome' => 'Outra conta']], JSON_THROW_ON_ERROR)));
            self::fail('a falha não chegou ao chamador');
        } catch (\RuntimeException $falha) {
            self::assertSame('falha depois de apagar', $falha->getMessage());
        }

        $this->em()->clear();
        self::assertTrue($this->gravado($doc)['finblue_enviar'], 'o Sim continua: nada foi apagado');
        $integracaoDepois = $this->em()->getRepository(IntegracaoFinblue::class)->findOneBy(['tenant' => $this->tenant->getId()]);
        self::assertFalse($integracaoDepois?->estaVinculada(), 'o vínculo novo também não foi gravado');
    }

    #[TestDox('arquivo enviado pela aba já volta com a pergunta; a cópia de um documento com Sim nasce sem resposta')]
    public function testUploadECopia(): void
    {
        $this->vincular();
        $origem = tempnam(sys_get_temp_dir(), 'fbup');
        self::assertIsString($origem);
        file_put_contents($origem, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF\n");
        $this->client->request(
            'POST',
            "/pasta/{$this->pasta->getId()}/peticionar/upload",
            ['_token' => 'TOKEN_peticionar_upload_' . $this->pasta->getId(), 'categoria' => 'DEMAIS'],
            ['arquivo' => new UploadedFile($origem, 'RG do cliente.pdf', null, null, true)],
        );
        self::assertResponseIsSuccessful();
        $enviado = $this->json()['documento'];
        $doc = $this->em()->find(PastaDocumento::class, $enviado['id']);
        self::assertNotNull($doc);
        $this->gravados[] = ChavesDePasta::documento($doc);
        self::assertSame(['identificacao', false], [$enviado['finblue']['tipo'], $enviado['finblue']['confirmado']]);

        $this->responder($doc, true);
        $this->client->jsonRequest('POST', "/pasta/{$this->pasta->getId()}/documentos/copiar", [
            '_token' => 'TOKEN_pex_lote_' . $this->pasta->getId(), 'documentos' => [$doc->getId()], 'destinoId' => null,
        ]);
        self::assertResponseIsSuccessful();
        $copiado = $this->json()['copiados'][0];
        $copia = $this->em()->find(PastaDocumento::class, $copiado['id']);
        self::assertNotNull($copia);
        $this->gravados[] = ChavesDePasta::documento($copia);
        self::assertFalse($copiado['finblue']['confirmado']);
        $this->naoSai($copia);
    }

    // ── a tela e a rota ─────────────────────────────────────────────────────────

    /** @return array{arquivos: list<array<string, mixed>>} */
    private function aba(): array
    {
        $crawler = $this->client->request('GET', '/pasta/' . $this->pasta->getId());
        self::assertResponseIsSuccessful();

        return json_decode($crawler->filter('script#pexDados')->text(null, false), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array{tipo: string, confirmado: bool, url: string, csrf: string}|null */
    private function naTela(PastaDocumento $doc): ?array
    {
        $porId = array_column($this->aba()['arquivos'], null, 'id');
        self::assertArrayHasKey((int) $doc->getId(), $porId, 'o documento aparece na aba');

        return $porId[(int) $doc->getId()]['finblue'];
    }

    private function consultasDaAba(): int
    {
        $this->em()->clear();
        $this->client->enableProfiler();
        $this->aba();
        $perfil = $this->client->getProfile();
        self::assertNotFalse($perfil);
        /** @var \Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector $db */
        $db = $perfil->getCollector('db');

        return $db->getQueryCount();
    }

    /** @return array<string, mixed> */
    private function responder(PastaDocumento $doc, bool $enviar): array
    {
        $nome = $this->em()->getConnection()->fetchOne('SELECT nome_original FROM pasta_documento WHERE id = :id', ['id' => $doc->getId()]);

        return $this->postar($doc, [
            '_token' => 'TOKEN_pasta_documento_finblue_' . $doc->getId(),
            'tipo' => str_contains(mb_strtolower((string) $nome), 'contrato') ? 'contrato_honorarios' : 'identificacao',
            'enviar' => $enviar ? '1' : '0',
        ]);
    }

    /**
     * @param array<string, string> $corpo
     *
     * @return array<string, mixed>
     */
    private function postar(PastaDocumento $doc, array $corpo): array
    {
        $this->client->request('POST', "/pasta/documento/{$doc->getId()}/finblue", $corpo, [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

        return $this->json();
    }

    /** @return array<string, mixed> o documento na forma da aba */
    private function editar(PastaDocumento $doc, string $nomeBase, string $categoria): array
    {
        $this->client->request('POST', "/pasta/documento/{$doc->getId()}/editar", [
            '_token' => 'TOKEN_edit_documento_' . $doc->getId(), 'categoria' => $categoria, 'nomeBase' => $nomeBase,
        ], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        self::assertResponseIsSuccessful();

        return $this->json()['documento'];
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function gravado(PastaDocumento $doc): array
    {
        return $this->em()->getConnection()->fetchAssociative(
            'SELECT finblue_enviar, finblue_tipo, finblue_respondido_por_id, finblue_respondido_em FROM pasta_documento WHERE id = :id',
            ['id' => $doc->getId()],
        ) ?: self::fail('documento sumiu');
    }

    // ── o lado do FinBlue ───────────────────────────────────────────────────────

    /** @return array<string, mixed> o documento na lista */
    private function sai(PastaDocumento $doc, string $tipo): array
    {
        $porId = array_column($this->finblue('')['documentos'], null, 'id');
        self::assertArrayHasKey((int) $doc->getId(), $porId, 'lista');
        self::assertSame($tipo, $porId[(int) $doc->getId()]['tipo']);
        self::assertContains($doc->getId(), $this->finblue('/disponiveis')['ids'], 'ids');
        $this->finblue("/{$doc->getId()}/arquivo");
        self::assertResponseStatusCodeSame(200);
        self::assertSame(self::CONTEUDO, $this->client->getInternalResponse()->getContent());
        $this->entrar();

        return $porId[(int) $doc->getId()];
    }

    private function naoSai(PastaDocumento $doc): void
    {
        self::assertNotContains($doc->getId(), array_column($this->finblue('')['documentos'], 'id'), 'lista');
        self::assertNotContains($doc->getId(), $this->finblue('/disponiveis')['ids'], 'ids');
        $this->finblue("/{$doc->getId()}/arquivo");
        self::assertResponseStatusCodeSame(404);
        $this->entrar();
    }

    /** @return array<string, mixed> */
    private function finblue(string $rota): array
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/api/finblue/documentos' . $rota, [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token]);

        return $this->client->getResponse() instanceof BinaryFileResponse ? [] : $this->json();
    }

    private function vincular(bool $contrato = true, bool $identificacao = true): void
    {
        $agora = new \DateTimeImmutable();
        $this->token = TokenDoFinblue::gerar();
        $integracao = new IntegracaoFinblue($this->tenant);
        $integracao->gerarCodigo(CodigoDeVinculo::resumo(CodigoDeVinculo::gerar()), $this->admin, $agora);
        $integracao->vincular(TokenDoFinblue::resumo($this->token), 'org-' . $this->tenant->getId(), 'Org', $agora);
        $integracao->enviarContrato($contrato, $agora);
        $integracao->enviarIdentificacao($identificacao, $agora);
        $this->em()->persist($integracao);
        $this->em()->flush();
    }

    // ── montagem ────────────────────────────────────────────────────────────────

    /** A API limpa os cookies; a tela precisa da sessão de novo. */
    private function entrar(): void
    {
        $this->logarComTenant($this->client, $this->admin, $this->tenant);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    /** @param array<string, mixed> $parametros */
    private function sql(string $sql, array $parametros): void
    {
        self::assertSame(1, $this->em()->getConnection()->executeStatement($sql, $parametros));
        $this->em()->clear();
    }

    /** As requisições esvaziam o EntityManager: a pasta volta do banco. */
    private function pastaAtual(?Pasta $pasta = null): Pasta
    {
        return $this->em()->find(Pasta::class, ($pasta ?? $this->pasta)->getId()) ?? self::fail('pasta sumiu');
    }

    private function trancar(): void
    {
        $pasta = $this->pastaAtual();
        $autor = $this->em()->find(User::class, $this->admin->getId());
        $this->em()->persist(new CadeadoDaPasta($pasta->getTenant() ?? self::fail('sem escritório'), $pasta, ModoDoCadeado::Todos, $autor, new \DateTimeImmutable()));
        $this->em()->flush();
    }

    private function vincularProcesso(?int $sigilo, bool $segredoManual = false): void
    {
        $pasta = $this->pastaAtual();
        $processo = new Processo();
        $processo->setNumeroProcesso('0701134572025807' . random_int(1000, 9999));
        $processo->setSiglaTribunal('TJDFT');
        $processo->setClasseProcessual('Procedimento Comum');
        $processo->setAssuntoProcessual('Assunto');
        $processo->setTenant($pasta->getTenant());
        $processo->setNivelSigilo($sigilo);
        $this->em()->persist($processo);
        $vinculo = new PastaProcesso($pasta, $processo);
        $vinculo->setPrincipal(true);
        $this->em()->persist($vinculo);
        $this->em()->flush();
        if ($segredoManual) {
            $this->sql('UPDATE processo SET segredo_manual = true WHERE id = :id', ['id' => $processo->getId()]);
        }
    }

    private function documento(string $nome, string $categoria = PastaDocumento::CATEGORIA_DEMAIS, ?Pasta $pasta = null): PastaDocumento
    {
        $pasta = $this->pastaAtual($pasta);
        $chave = static::getContainer()->get(ArmazenamentoDeArquivos::class)->gravar(
            ChavesDePasta::novoDocumento((new PastaDocumento())->setTenant($pasta->getTenant()), 'pdf'),
            FonteDeConteudo::deTexto(self::CONTEUDO),
        )->chave;
        $this->gravados[] = $chave;
        $doc = (new PastaDocumento())->setTitulo($nome)->setNomeOriginal($nome)->setCategoria($categoria)
            ->setCaminhoArquivo($chave->nome)->setMimeType('application/pdf')->setTamanhoBytes(strlen(self::CONTEUDO))
            ->setPasta($pasta)->setTenant($pasta->getTenant());
        $this->em()->persist($doc);
        $this->em()->flush();

        return $doc;
    }

    /** @return array{User, Tenant} */
    private function criarEscritorio(): array
    {
        $tenant = new Tenant();
        $tenant->setName('Escritório do Envio ' . uniqid());
        $this->em()->persist($tenant);
        $user = $this->novoUsuario(['ROLE_SUPER_ADMIN']);
        $this->em()->persist(new UserTenant($user, $tenant));
        $this->em()->flush();

        return [$user, $tenant];
    }

    /** Vê pastas, mas não edita. */
    private function criarLeitor(): User
    {
        $em = $this->em();
        $tenant = $em->find(Tenant::class, $this->tenant->getId()) ?? self::fail('escritório sumiu');
        $user = $this->novoUsuario(['ROLE_USER']);
        $role = new TenantRole();
        $role->setTenant($tenant);
        $role->setName('Leitor ' . uniqid());
        $role->setIsSystem(false);
        $em->persist($role);
        foreach (['modules.pastas.view', 'resources.pasta.view'] as $codigo) {
            $permissao = $em->getRepository(Permission::class)->findOneBy(['code' => $codigo]);
            if ($permissao === null) {
                $permissao = new Permission();
                $permissao->setCode($codigo);
                $permissao->setDescription($codigo);
                $permissao->setGroup(explode('.', $codigo)[0]);
                $em->persist($permissao);
            }
            $vinculo = new TenantRolePermission();
            $vinculo->setTenantRole($role);
            $vinculo->setPermission($permissao);
            $em->persist($vinculo);
            $role->getTenantRolePermissions()->add($vinculo);
        }
        $participacao = new UserTenant($user, $tenant);
        $participacao->setTenantRole($role);
        $em->persist($participacao);
        $em->flush();

        return $user;
    }

    /** @param list<string> $papeis */
    private function novoUsuario(array $papeis): User
    {
        $user = new User();
        $user->setEmail(uniqid('fbenvio_') . '@test.com');
        $user->setFullName('Pessoa do Envio');
        $user->setRoles($papeis);
        $user->setIsActive(true);
        $user->setPassword('x');
        $this->em()->persist($user);

        return $user;
    }

    private function criarPasta(Tenant $tenant): Pasta
    {
        $pasta = new Pasta();
        $pasta->setNup('FBE-' . uniqid());
        $pasta->setTenant($this->em()->find(Tenant::class, $tenant->getId()));
        $pasta->setNomeCliente('Cliente do Envio');
        $this->em()->persist($pasta);
        $this->em()->flush();

        return $pasta;
    }

    private function instalarCsrfStorage(): void
    {
        static::getContainer()->set('security.csrf.token_storage', new class () implements ClearableTokenStorageInterface {
            public function getToken(string $tokenId): string
            {
                return 'TOKEN_' . $tokenId;
            }

            public function setToken(string $tokenId, string $token): void
            {
            }

            public function removeToken(string $tokenId): ?string
            {
                return null;
            }

            public function hasToken(string $tokenId): bool
            {
                return true;
            }

            public function clear(): void
            {
            }
        });
    }
}
