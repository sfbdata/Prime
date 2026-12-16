<?php

declare(strict_types=1);

namespace App\Tests\Integracao\Functional;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Integracao\Entity\IntegracaoFinblue;
use App\Integracao\Entity\ModoDosDocumentosFinblue;
use App\Integracao\Repository\IntegracaoFinblueRepository;
use App\Integracao\Service\AuditoriaDaLeituraPeloFinblue;
use App\Integracao\Service\CodigoDeVinculo;
use App\Integracao\Service\TokenDoFinblue;
use App\Pasta\Armazenamento\ChavesDePasta;
use App\Pasta\Entity\CadeadoDaPasta;
use App\Pasta\Entity\ModoDoCadeado;
use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\PastaDocumento;
use App\Pasta\Entity\PastaProcesso;
use App\Pasta\Entity\PastaSecao;
use App\Processo\Entity\Processo;
use App\Repository\AuditLogRepository;
use App\Shared\Armazenamento\ArmazenamentoDeArquivos;
use App\Shared\Armazenamento\ChaveDeArquivo;
use App\Shared\Armazenamento\FonteDeConteudo;
use App\Tenant\Entity\PedidoDeExclusaoDeConta;
use App\Tests\Functional\JusPrimeWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * As três rotas de documentos da API do FinBlue (contrato §4.1, itens 4 a 6): a lista com dados, a lista de ids e o
 * arquivo. O centro é o que NUNCA sai: cada caso começa com o documento saindo nas três rotas, com arquivo de verdade no
 * armazenamento ({@see saiNasTresRotas()}), aplica a restrição e confere as três de novo ({@see naoSaiEmRotaNenhuma()}).
 * Sem o "antes", o 404 do arquivo poderia vir do arquivo ausente, e não da regra.
 */
#[CoversNothing]
final class DocumentosParaOFinblueTest extends JusPrimeWebTestCase
{
    private const HORA = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/';
    private const CONTEUDO = '%PDF-1.4 contrato sigiloso de teste';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Tenant $escritorio;
    private Tenant $outro;
    private User $primario;

    /** @var list<ChaveDeArquivo> */
    private array $gravados = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->escritorio = (new Tenant())->setName('Escritório Documentos ' . uniqid());
        $this->outro = (new Tenant())->setName('Outro Escritório ' . uniqid());
        $this->primario = new User();
        $this->primario->setEmail(uniqid('fbdoc_') . '@test.com');
        $this->primario->setFullName('Primário FinBlue');
        $this->primario->setRoles(['ROLE_USER']);
        $this->primario->setIsActive(true);
        $this->primario->setPassword('x');
        array_map($this->em->persist(...), [$this->escritorio, $this->outro, $this->primario]);
        $this->em->flush();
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

    // ── o que sai ───────────────────────────────────────────────────────────────

    #[TestDox('lista: cada item traz exatamente os campos do contrato, com o modo escolhido e a hora real da consulta')]
    public function testFormatoDaLista(): void
    {
        $pasta = $this->pasta($this->escritorio);
        $contrato = $this->documento($pasta, PastaDocumento::CATEGORIA_CONTRATO, 'Contrato assinado.pdf');
        $contrato->setSha256(str_repeat('a', 64));
        $rg = $this->documento($pasta, PastaDocumento::CATEGORIA_IDENTIFICACAO, 'RG.pdf');
        $this->em->flush();
        $this->datar($contrato, '2026-12-10 09:00:00');
        $this->datar($rg, '2026-12-11 09:00:00');
        $token = $this->vinculado($this->escritorio, modo: ModoDosDocumentosFinblue::Copia);

        $antes = time();
        $r = $this->lista([], $token);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['escritorio', 'consultado_em', 'configuracao', 'documentos', 'proximo'], array_keys($r));
        self::assertSame(['nome' => $this->escritorio->getName()], $r['escritorio']);
        self::assertSame(['modo' => 'copia'], $r['configuracao']);
        self::assertMatchesRegularExpression(self::HORA, $r['consultado_em']);
        self::assertGreaterThanOrEqual($antes, strtotime($r['consultado_em']));
        self::assertLessThanOrEqual(time(), strtotime($r['consultado_em']));
        self::assertSame([
            'id' => $contrato->getId(), 'pasta_id' => $pasta->getId(), 'tipo' => 'contrato_honorarios',
            'nome' => 'Contrato assinado.pdf', 'mime' => 'application/pdf', 'tamanho' => 10, 'sha256' => str_repeat('a', 64),
            'enviado_em' => '2026-12-10T09:00:00-03:00', 'alterado_em' => '2026-12-10T09:00:00-03:00', 'estado' => 'disponivel',
        ], $r['documentos'][0]);
        self::assertSame('identificacao', $r['documentos'][1]['tipo']);
        self::assertNull($r['documentos'][1]['sha256']);
        self::assertNull($r['proximo']);
        $this->conferirCabecalhos('application/json');
    }

    #[TestDox('lista: nunca traz número da pasta, nome do cliente, seção, descrição nem quem enviou')]
    public function testListaSemDadosDaPasta(): void
    {
        $pasta = $this->pasta($this->escritorio, 'NUP-SEGREDO-77');
        $pasta->setNomeCliente('Fulana Desconhecida');
        $doc = $this->documento($pasta, PastaDocumento::CATEGORIA_CONTRATO, 'c.pdf', $this->secao($pasta, 'SECAO-INTERNA'));
        $doc->setDescricao('descricao interna')->setEnviadoPor($this->primario);
        $this->em->flush();

        $this->lista([], $this->vinculado($this->escritorio));

        $corpo = (string) $this->client->getResponse()->getContent();
        foreach (['NUP-SEGREDO-77', 'FULANA', 'SECAO-INTERNA', 'descricao interna', 'fbdoc_', (string) $doc->getCaminhoArquivo()] as $dado) {
            self::assertStringNotContainsStringIgnoringCase($dado, $corpo);
        }
    }

    #[TestDox('ids: só o conjunto que a lista sem desde devolve como disponível, por id')]
    public function testIdsIguaisAosDaLista(): void
    {
        $pasta = $this->pasta($this->escritorio);
        $a = $this->documento($pasta, PastaDocumento::CATEGORIA_CONTRATO);
        $b = $this->documento($pasta, PastaDocumento::CATEGORIA_IDENTIFICACAO);
        $this->documento($pasta, PastaDocumento::CATEGORIA_PROCURACAO);
        $this->naLixeira($this->documento($pasta, PastaDocumento::CATEGORIA_CONTRATO));
        $token = $this->vinculado($this->escritorio);

        $r = $this->ids([], $token);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['escritorio', 'consultado_em', 'configuracao', 'ids', 'proximo'], array_keys($r));
        self::assertSame([$a->getId(), $b->getId()], $r['ids']);
        self::assertSame(['modo' => 'referencia'], $r['configuracao']);
        self::assertMatchesRegularExpression(self::HORA, $r['consultado_em']);
        self::assertNull($r['proximo']);
        $this->conferirCabecalhos('application/json');
        $daLista = array_column($this->lista([], $token)['documentos'], 'id');
        sort($daLista);
        self::assertSame($r['ids'], $daLista);
    }

    /** @return iterable<string, array{bool, bool, list<string>}> */
    public static function chaves(): iterable
    {
        yield 'as duas desligadas' => [false, false, []];
        yield 'só contrato' => [true, false, ['contrato_honorarios']];
        yield 'só identificação' => [false, true, ['identificacao']];
    }

    /** @param list<string> $tipos */
    #[DataProvider('chaves')]
    #[TestDox('chave desligada: o documento daquele tipo não sai por rota nenhuma, nem como removido ($_dataName)')]
    public function testChaveDesligada(bool $contrato, bool $identificacao, array $tipos): void
    {
        $pasta = $this->pasta($this->escritorio);
        $categorias = ['contrato_honorarios' => PastaDocumento::CATEGORIA_CONTRATO, 'identificacao' => PastaDocumento::CATEGORIA_IDENTIFICACAO];
        $vivos = array_map(fn (string $categoria): PastaDocumento => $this->documento($pasta, $categoria), $categorias);
        $removidos = array_map(fn (string $categoria): PastaDocumento => $this->documento($pasta, $categoria), $categorias);
        $token = $this->vinculado($this->escritorio);
        array_map(fn (PastaDocumento $doc) => $this->saiNasTresRotas($doc, $token), [...array_values($vivos), ...array_values($removidos)]);
        array_map(fn (PastaDocumento $doc) => $this->irParaLixeira($doc, $token), $removidos);

        $this->sql('UPDATE integracao_finblue SET envia_contrato = :c, envia_identificacao = :i WHERE tenant_id = :t', [
            'c' => (int) $contrato, 'i' => (int) $identificacao, 't' => $this->escritorio->getId(),
        ]);

        foreach (array_diff(array_keys($categorias), $tipos) as $desligado) {
            $this->naoSaiEmRotaNenhuma($vivos[$desligado], $token);
            $this->naoSaiEmRotaNenhuma($removidos[$desligado], $token);
        }
        foreach ($tipos as $ligado) {
            $this->saiNasTresRotas($vivos[$ligado], $token);
        }
        $r = $this->lista([], $token);
        self::assertResponseStatusCodeSame(200, 'chave desligada é lista vazia, nunca erro');
        self::assertSame($tipos, array_column($r['documentos'], 'tipo'));
        self::assertNull($r['proximo']);
    }

    #[TestDox('vínculo novo: as chaves voltam desligadas e nada sai até o escritório ligar de novo')]
    public function testVinculoNovoNaoEntregaNada(): void
    {
        $doc = $this->documento($this->pasta($this->escritorio), PastaDocumento::CATEGORIA_CONTRATO);
        $this->saiNasTresRotas($doc, $this->vinculado($this->escritorio));
        $novo = TokenDoFinblue::gerar();
        $integracao = $this->em->getRepository(IntegracaoFinblue::class)->findOneBy(['tenant' => $this->escritorio->getId()]);
        $primario = $this->em->find(User::class, $this->primario->getId());
        self::assertNotNull($integracao);
        self::assertNotNull($primario);
        $integracao->gerarCodigo(CodigoDeVinculo::resumo('WXYZ6789'), $primario, new \DateTimeImmutable());
        $integracao->vincular(TokenDoFinblue::resumo($novo), '99', 'Outra conta', new \DateTimeImmutable());
        $this->em->flush();

        $this->naoSaiEmRotaNenhuma($doc, $novo);
    }

    // ── o que nunca sai ─────────────────────────────────────────────────────────

    /** @return iterable<string, array{string}> */
    public static function categoriasQueNuncaSaem(): iterable
    {
        foreach (['PECA', 'PROCURACAO', 'COMPROVANTE_RESIDENCIA', 'GRATUIDADE_JUSTICA', 'DEMAIS'] as $categoria) {
            yield $categoria => [$categoria];
        }
    }

    #[DataProvider('categoriasQueNuncaSaem')]
    #[TestDox('categoria $_dataName nunca sai, mesmo com nome de contrato ou de RG: sem certeza do tipo, não vai')]
    public function testCategoriaForaDasDuas(string $categoria): void
    {
        $pasta = $this->pasta($this->escritorio);
        $documentos = [
            $this->documento($pasta, PastaDocumento::CATEGORIA_CONTRATO, 'Contrato de honorários assinado.pdf'),
            $this->documento($pasta, PastaDocumento::CATEGORIA_IDENTIFICACAO, 'RG do cliente.pdf'),
            $removido = $this->documento($pasta, PastaDocumento::CATEGORIA_CONTRATO),
        ];
        $token = $this->vinculado($this->escritorio);
        array_map(fn (PastaDocumento $doc) => $this->saiNasTresRotas($doc, $token), $documentos);
        $this->irParaLixeira($removido, $token);

        foreach ($documentos as $documento) {
            $this->sql('UPDATE pasta_documento SET categoria = :c WHERE id = :id', ['c' => $categoria, 'id' => $documento->getId()]);
            $this->naoSaiEmRotaNenhuma($documento, $token);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function pastasQueNuncaSaem(): iterable
    {
        yield 'cadeado por pessoa' => ['cadeado_por_pessoa'];
        yield 'cadeado para todos' => ['cadeado_todos'];
        yield 'processo com sigilo do tribunal' => ['sigilo'];
        yield 'processo com segredo marcado à mão' => ['segredo_manual'];
        yield 'segredo só no processo apensado' => ['sigilo_no_apensado'];
        yield 'pasta excluída' => ['excluida'];
    }

    #[DataProvider('pastasQueNuncaSaem')]
    #[TestDox('pasta: $_dataName tira o documento das três rotas na hora, e nem o da lixeira aparece como removido')]
    public function testPastaQueNaoSai(string $caso): void
    {
        $pasta = $this->pasta($this->escritorio);
        $vivo = $this->documento($pasta, PastaDocumento::CATEGORIA_CONTRATO);
        $removido = $this->documento($pasta, PastaDocumento::CATEGORIA_IDENTIFICACAO);
        $token = $this->vinculado($this->escritorio);
        $this->saiNasTresRotas($vivo, $token);
        $this->saiNasTresRotas($removido, $token);
        $this->irParaLixeira($removido, $token);

        $this->fecharPasta($pasta, $caso);

        $this->naoSaiEmRotaNenhuma($vivo, $token);
        $this->naoSaiEmRotaNenhuma($removido, $token);
    }

    #[TestDox('pasta arquivada continua saindo nas três rotas, como na rota das pastas')]
    public function testPastaArquivadaContinuaSaindo(): void
    {
        $pasta = $this->pasta($this->escritorio);
        $doc = $this->documento($pasta, PastaDocumento::CATEGORIA_CONTRATO);
        $token = $this->vinculado($this->escritorio);

        $this->sql('UPDATE pasta SET situacao = :s WHERE id = :id', ['s' => Pasta::SITUACAO_ARQUIVADA, 'id' => $pasta->getId()]);

        $this->saiNasTresRotas($doc, $token);
        self::assertSame(['arquivado'], array_column($this->pedir('/api/finblue/pastas', [], $token)['pastas'], 'situacao'));
    }

    #[TestDox('outro escritório: o token de um não lista nem abre o documento do outro, e a recusa é igual à de id inexistente')]
    public function testOutroEscritorio(): void
    {
        $meu = $this->documento($this->pasta($this->escritorio), PastaDocumento::CATEGORIA_CONTRATO);
        $alheio = $this->documento($this->pasta($this->outro), PastaDocumento::CATEGORIA_CONTRATO);
        $token = $this->vinculado($this->escritorio);
        $tokenDoOutro = $this->vinculado($this->outro);
        $this->saiNasTresRotas($meu, $token);
        $this->saiNasTresRotas($alheio, $tokenDoOutro);

        $this->naoSaiEmRotaNenhuma($alheio, $token);
        $this->naoSaiEmRotaNenhuma($meu, $tokenDoOutro);
        self::assertSame([$meu->getId()], $this->ids([], $token)['ids']);
        self::assertSame([$alheio->getId()], $this->ids([], $tokenDoOutro)['ids']);
    }

    #[TestDox('escritório trocado entre a pasta e o documento (dado inconsistente): não sai para nenhum dos dois')]
    public function testEscritorioDivergente(): void
    {
        $doc = $this->documento($this->pasta($this->escritorio), PastaDocumento::CATEGORIA_CONTRATO);
        $pastaDoOutro = $this->pasta($this->outro);
        $tokens = [$this->vinculado($this->escritorio), $this->vinculado($this->outro)];
        $this->saiNasTresRotas($doc, $tokens[0]);

        // Muda a pasta, e não o escritório do documento: o arquivo continua no lugar, e só a regra pode negar.
        $this->sql('UPDATE pasta_documento SET pasta_id = :p WHERE id = :id', ['p' => $pastaDoOutro->getId(), 'id' => $doc->getId()]);

        foreach ($tokens as $token) {
            $this->naoSaiEmRotaNenhuma($doc, $token);
        }
    }

    #[TestDox('documento vivo numa seção que está na lixeira não aparece em tela nenhuma e também não sai')]
    public function testSecaoNaLixeira(): void
    {
        $pasta = $this->pasta($this->escritorio);
        $secao = $this->secao($pasta, 'HONORÁRIOS');
        $doc = $this->documento($pasta, PastaDocumento::CATEGORIA_CONTRATO, 'c.pdf', $secao);
        $token = $this->vinculado($this->escritorio);
        $this->saiNasTresRotas($doc, $token);

        $this->sql('UPDATE pasta_secao SET excluido_em = now() WHERE id = :id', ['id' => $secao->getId()]);

        $this->naoSaiEmRotaNenhuma($doc, $token);
    }

    // ── lixeira e restauração ───────────────────────────────────────────────────

    #[TestDox('lixeira: com desde, vem como removido só com id, pasta_id, estado e hora; sem desde, nos ids e no arquivo, some; restaurado, volta')]
    public function testLixeiraERestauracao(): void
    {
        $pasta = $this->pasta($this->escritorio);
        $doc = $this->documento($pasta, PastaDocumento::CATEGORIA_IDENTIFICACAO, 'RG da Fulana.pdf');
        $this->datar($doc, '2026-12-01 10:00:00');
        $token = $this->vinculado($this->escritorio);
        $this->saiNasTresRotas($doc, $token);
        $this->sql('UPDATE pasta_documento SET excluido_em = :q WHERE id = :id', ['q' => '2026-12-14 08:00:00', 'id' => $doc->getId()]);

        $r = $this->lista(['desde' => '2026-12-10T00:00:00-03:00'], $token);

        self::assertSame(
            [['id' => $doc->getId(), 'pasta_id' => $pasta->getId(), 'estado' => 'removido', 'alterado_em' => '2026-12-14T08:00:00-03:00']],
            $r['documentos'],
        );
        self::assertStringNotContainsString('Fulana', (string) $this->client->getResponse()->getContent());
        self::assertSame([], $this->lista(['desde' => '2026-12-15T00:00:00-03:00'], $token)['documentos'], 'removido antes do desde');
        self::assertSame([], $this->lista([], $token)['documentos'], 'a varredura só traz o disponível');
        self::assertSame([], $this->ids([], $token)['ids']);
        $this->arquivo($doc->getId(), $token);
        self::assertResponseStatusCodeSame(404);

        $this->sql('UPDATE pasta_documento SET excluido_em = NULL WHERE id = :id', ['id' => $doc->getId()]);

        self::assertSame([$doc->getId()], $this->ids([], $token)['ids'], 'a volta aparece nos ids na rodada seguinte');
        $this->saiNasTresRotas($doc, $token);
    }

    // ── página, cursor e desde ──────────────────────────────────────────────────

    #[TestDox('lista: ordem por alterado_em e id, com empate na virada da página; desde é inclusivo e vê a edição')]
    public function testCursorEDesde(): void
    {
        $pasta = $this->pasta($this->escritorio);
        [$a, $b, $c, $editado] = array_map(fn (): PastaDocumento => $this->documento($pasta, PastaDocumento::CATEGORIA_CONTRATO), range(1, 4));
        foreach ([[$a, '2026-12-01 11:00:00'], [$b, '2026-12-01 11:00:00'], [$c, '2026-12-01 10:00:00'], [$editado, '2026-01-01 08:00:00']] as [$doc, $quando]) {
            $this->datar($doc, $quando);
        }
        $this->sql('UPDATE pasta_documento SET modificado_em = :q WHERE id = :id', ['q' => '2026-12-02 09:00:00', 'id' => $editado->getId()]);
        $token = $this->vinculado($this->escritorio);

        $primeira = $this->lista(['limite' => '2'], $token);
        self::assertSame([$c->getId(), $a->getId()], array_column($primeira['documentos'], 'id'));
        self::assertIsString($primeira['proximo']);
        $segunda = $this->lista(['limite' => '2', 'cursor' => $primeira['proximo']], $token);
        self::assertSame([$b->getId(), $editado->getId()], array_column($segunda['documentos'], 'id'));
        self::assertSame('2026-12-02T09:00:00-03:00', $segunda['documentos'][1]['alterado_em']);
        self::assertSame('2026-01-01T08:00:00-03:00', $segunda['documentos'][1]['enviado_em']);
        self::assertNull($segunda['proximo']);

        // 14:00 em UTC é 11:00 em Brasília: inclusivo, e o enviado em janeiro entra pela edição.
        $desde = $this->lista(['desde' => '2026-12-01T14:00:00.000Z'], $token);
        self::assertSame([$a->getId(), $b->getId(), $editado->getId()], array_column($desde['documentos'], 'id'));
    }

    #[TestDox('lista com desde: disponíveis e removidos na mesma ordem, e o cursor passa pelos dois')]
    public function testCursorPassaPelosRemovidos(): void
    {
        $pasta = $this->pasta($this->escritorio);
        [$a, $b, $c] = array_map(fn (): PastaDocumento => $this->documento($pasta, PastaDocumento::CATEGORIA_CONTRATO), range(1, 3));
        array_map(fn (PastaDocumento $d) => $this->datar($d, '2026-12-01 10:00:00'), [$a, $b, $c]);
        $this->sql('UPDATE pasta_documento SET excluido_em = :q WHERE id = :id', ['q' => '2026-12-01 12:00:00', 'id' => $a->getId()]);
        $token = $this->vinculado($this->escritorio);
        $consulta = ['limite' => '1', 'desde' => '2026-12-01T00:00:00-03:00'];

        $lidos = [];
        $cursor = null;
        do {
            $r = $this->lista($consulta + ($cursor === null ? [] : ['cursor' => $cursor]), $token);
            $lidos[] = [$r['documentos'][0]['id'], $r['documentos'][0]['estado']];
            $cursor = $r['proximo'];
        } while ($cursor !== null && count($lidos) < 10);

        self::assertSame([[$b->getId(), 'disponivel'], [$c->getId(), 'disponivel'], [$a->getId(), 'removido']], $lidos);
    }

    #[TestDox('ids: o cursor continua do último id e a última página tem proximo nulo')]
    public function testCursorDosIds(): void
    {
        $pasta = $this->pasta($this->escritorio);
        $esperados = array_map(fn (): ?int => $this->documento($pasta, PastaDocumento::CATEGORIA_CONTRATO)->getId(), range(1, 3));
        $token = $this->vinculado($this->escritorio);

        $primeira = $this->ids(['limite' => '2'], $token);
        self::assertSame(array_slice($esperados, 0, 2), $primeira['ids']);
        $segunda = $this->ids(['limite' => '2', 'cursor' => $primeira['proximo']], $token);
        self::assertSame(array_slice($esperados, 2), $segunda['ids']);
        self::assertNull($segunda['proximo']);
    }

    /** @return iterable<string, array{string, array<string, string>, string}> */
    public static function parametrosInvalidos(): iterable
    {
        yield 'lista, limite 0' => ['', ['limite' => '0'], 'limite'];
        yield 'lista, limite 201' => ['', ['limite' => '201'], 'limite'];
        yield 'lista, cursor estragado' => ['', ['cursor' => 'lixo!'], 'cursor'];
        yield 'lista, cursor com id que o banco não guarda' => ['', ['cursor' => base64_encode('{"t":"2026-12-01T10:00:00-03:00","i":99999999999}')], 'cursor'];
        yield 'lista, desde sem fuso' => ['', ['desde' => '2026-12-01 10:00:00'], 'desde'];
        yield 'lista, desde no ano 0000' => ['', ['desde' => '0000-01-01T00:00:00Z'], 'desde'];
        yield 'lista, desde que vira o ano 0 no fuso do sistema' => ['', ['desde' => '0001-01-01T00:00:00Z'], 'desde'];
        yield 'lista, cursor no ano 0000' => ['', ['cursor' => base64_encode('{"t":"0000-01-01T00:00:00Z","i":1}')], 'cursor'];
        yield 'ids, limite 1001' => ['/disponiveis', ['limite' => '1001'], 'limite'];
        yield 'ids, limite texto' => ['/disponiveis', ['limite' => 'abc'], 'limite'];
        yield 'ids, cursor da outra rota' => ['/disponiveis', ['cursor' => base64_encode('{"t":"2026-12-01T10:00:00-03:00","i":1}')], 'cursor'];
    }

    /** @param array<string, string> $consulta */
    #[DataProvider('parametrosInvalidos')]
    #[TestDox('parâmetro fora do formato dá 400 parametro_invalido com o campo ($_dataName)')]
    public function testParametroInvalido(string $rota, array $consulta, string $campo): void
    {
        $r = $this->pedir('/api/finblue/documentos' . $rota, $consulta, $this->vinculado($this->escritorio));

        self::assertResponseStatusCodeSame(400);
        self::assertSame('parametro_invalido', $r['erro']);
        self::assertSame($campo, $r['campo']);
    }

    #[TestDox('limites máximos do contrato são aceitos: 200 na lista e 1000 nos ids')]
    public function testLimitesMaximos(): void
    {
        $token = $this->vinculado($this->escritorio);
        $this->lista(['limite' => '200'], $token);
        self::assertResponseStatusCodeSame(200);
        $this->ids(['limite' => '1000'], $token);
        self::assertResponseStatusCodeSame(200);
    }

    // ── arquivo ─────────────────────────────────────────────────────────────────

    #[TestDox('arquivo: entrega os bytes em fluxo, como anexo, sem cache e com nosniff')]
    public function testArquivo(): void
    {
        $doc = $this->documento($this->pasta($this->escritorio), PastaDocumento::CATEGORIA_CONTRATO, 'Contrato assinado.pdf');

        $this->arquivo($doc->getId(), $this->vinculado($this->escritorio));

        self::assertResponseStatusCodeSame(200);
        $resposta = $this->client->getResponse();
        self::assertInstanceOf(BinaryFileResponse::class, $resposta, 'sai em blocos do disco, sem carregar na memória');
        self::assertSame(self::CONTEUDO, $this->client->getInternalResponse()->getContent());
        self::assertStringStartsWith('attachment', (string) $resposta->headers->get('Content-Disposition'));
        self::assertStringContainsString('Contrato assinado.pdf', (string) $resposta->headers->get('Content-Disposition'));
        self::assertNull($resposta->headers->get('Location'));
        $this->conferirCabecalhos('application/pdf');
        self::assertSame('nosniff', $resposta->headers->get('X-Content-Type-Options'));
    }

    #[TestDox('arquivo: a leitura entra na auditoria do escritório com documento e pasta, sem nome, tipo ou conteúdo, e fora da linha do tempo e do histórico da tela')]
    public function testAuditoriaDaLeitura(): void
    {
        $pasta = $this->pasta($this->escritorio);
        $doc = $this->documento($pasta, PastaDocumento::CATEGORIA_IDENTIFICACAO, 'RG da Fulana.pdf');
        $token = $this->vinculado($this->escritorio);

        $this->arquivo($doc->getId(), $token);
        $this->client->getInternalResponse();

        $linhas = $this->leiturasAuditadas();
        self::assertCount(1, $linhas);
        self::assertSame(PastaDocumento::class, $linhas[0]['entity_class']);
        self::assertSame((string) $doc->getId(), $linhas[0]['entity_id']);
        self::assertSame($this->escritorio->getId(), $linhas[0]['tenant_id']);
        self::assertNull($linhas[0]['actor_user_id']);
        self::assertNull($linhas[0]['actor_email']);
        self::assertSame('integracao_finblue_api_documento_arquivo', $linhas[0]['route']);
        self::assertEquals(['evento' => 'documento_lido_pelo_finblue', 'pasta_id' => $pasta->getId()], json_decode((string) $linhas[0]['changes'], true));

        $timeline = static::getContainer()->get(AuditLogRepository::class)->findForPastaTimeline((int) $pasta->getId(), (int) $this->escritorio->getId(), null);
        self::assertNotContains(AuditoriaDaLeituraPeloFinblue::ACAO, array_column($timeline, 'action'));
        $integracoes = static::getContainer()->get(IntegracaoFinblueRepository::class);
        $integracao = $integracoes->findOneBy(['tenant' => $this->escritorio->getId()]);
        self::assertNotNull($integracao);
        self::assertStringNotContainsString('documento_lido', (string) json_encode($integracoes->linhasDaAuditoria($integracao, 50)));
    }

    #[TestDox('arquivo: as regras valem na hora do pedido; o que ganhou cadeado depois de listado já não abre')]
    public function testArquivoReavaliaNaHora(): void
    {
        $pasta = $this->pasta($this->escritorio);
        $doc = $this->documento($pasta, PastaDocumento::CATEGORIA_CONTRATO, 'c.pdf');
        $token = $this->vinculado($this->escritorio);
        $this->arquivo($doc->getId(), $token);
        self::assertResponseStatusCodeSame(200);

        $this->fecharPasta($pasta, 'cadeado_por_pessoa');
        $this->naoSaiEmRotaNenhuma($doc, $token);

        self::assertCount(1, $this->leiturasAuditadas(), 'a recusa não vira leitura');
    }

    #[TestDox('arquivo ausente no armazenamento: o mesmo 404, sem registrar leitura que não houve')]
    public function testArquivoAusente(): void
    {
        $doc = $this->documento($this->pasta($this->escritorio), PastaDocumento::CATEGORIA_CONTRATO, caminho: 'nao-existe.pdf');

        $r = $this->arquivo($doc->getId(), $this->vinculado($this->escritorio));

        self::assertResponseStatusCodeSame(404);
        self::assertSame('documento_indisponivel', $r['erro']);
        self::assertSame([], $this->leiturasAuditadas());
    }

    #[TestDox('arquivo com caminho impossível no banco: o mesmo 404, sem registrar leitura')]
    public function testCaminhoInvalidoNoBanco(): void
    {
        $doc = $this->documento($this->pasta($this->escritorio), PastaDocumento::CATEGORIA_CONTRATO, caminho: '../../outro/segredo.pdf');

        $r = $this->arquivo($doc->getId(), $this->vinculado($this->escritorio));

        self::assertResponseStatusCodeSame(404);
        self::assertSame(['erro' => 'documento_indisponivel', 'mensagem' => 'Documento indisponível no BlueJus.'], $r);
        self::assertSame([], $this->leiturasAuditadas());
    }

    #[TestDox('HEAD no arquivo: responde com as mesmas regras e sem bytes, e não conta como leitura na auditoria')]
    public function testHeadNaoEhLeitura(): void
    {
        $pasta = $this->pasta($this->escritorio);
        $doc = $this->documento($pasta, PastaDocumento::CATEGORIA_CONTRATO);
        $cabecalho = ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->vinculado($this->escritorio)];
        $url = '/api/finblue/documentos/' . $doc->getId() . '/arquivo';

        $this->client->request('HEAD', $url, [], [], $cabecalho);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('', $this->client->getInternalResponse()->getContent());
        $this->conferirCabecalhos('application/pdf');

        $this->fecharPasta($pasta, 'cadeado_todos');
        $this->client->request('HEAD', $url, [], [], $cabecalho);
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->leiturasAuditadas());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function nomesHostis(): iterable
    {
        yield 'aspas e ponto e vírgula' => ['RG"; filename="x.exe', 'filename="RG\\"; filename=\\"x.exe"', 'RG"; filename="x.exe'];
        yield 'quebra de linha' => ["RG\r\nSet-Cookie: a=b\r\n\r\n<script>.pdf", 'RGSet-Cookie: a=b<script>.pdf', 'RGSet-Cookie: a=b<script>.pdf'];
        yield 'acento' => ['Certidão da Antônia.pdf', "filename*=utf-8''Certid%C3%A3o%20da%20Ant%C3%B4nia.pdf", 'Certidão da Antônia.pdf'];
        yield 'barras' => ['../../etc\\passwd', '..-..-etc-passwd', '..-..-etc-passwd'];
    }

    #[DataProvider('nomesHostis')]
    #[TestDox('arquivo: nome hostil sai num cabeçalho só, sempre como anexo ($_dataName)')]
    public function testNomeHostilNoCabecalho(string $nome, string $trecho, string $lido): void
    {
        $doc = $this->documento($this->pasta($this->escritorio), PastaDocumento::CATEGORIA_CONTRATO, $nome);

        $this->arquivo($doc->getId(), $this->vinculado($this->escritorio));

        self::assertResponseStatusCodeSame(200);
        $cabecalhos = $this->client->getResponse()->headers;
        $disposicao = (string) $cabecalhos->get('Content-Disposition');
        self::assertCount(1, $cabecalhos->all('Content-Disposition'));
        self::assertDoesNotMatchRegularExpression('/[\x00-\x1F\x7F]/', $disposicao);
        self::assertStringStartsWith('attachment; filename=', $disposicao);
        self::assertStringContainsString($trecho, $disposicao);
        $partes = HeaderUtils::combine(HeaderUtils::split($disposicao, ';='));
        self::assertSame($lido, isset($partes['filename*']) ? rawurldecode(substr((string) $partes['filename*'], 7)) : $partes['filename']);
        self::assertSame([], $cabecalhos->getCookies());
    }

    /** @return iterable<string, array{string}> */
    public static function idsForaDoFormato(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negativo' => ['-1'];
        yield 'texto' => ['abc'];
        yield 'maior que a coluna' => ['2147483648'];
        yield 'enorme' => ['99999999999999999999'];
    }

    #[DataProvider('idsForaDoFormato')]
    #[TestDox('arquivo: id fora do formato dá o mesmo 404 ($_dataName)')]
    public function testIdForaDoFormato(string $id): void
    {
        $r = $this->arquivo($id, $this->vinculado($this->escritorio));

        self::assertResponseStatusCodeSame(404);
        self::assertSame('documento_indisponivel', $r['erro']);
    }

    // ── token, conta e cotas ────────────────────────────────────────────────────

    #[TestDox('token errado, ausente ou de vínculo desfeito: 401 nas três rotas')]
    public function testTokenInvalido(): void
    {
        $doc = $this->documento($this->pasta($this->escritorio), PastaDocumento::CATEGORIA_CONTRATO, 'c.pdf');
        $token = $this->vinculado($this->escritorio);
        $this->client->request('POST', '/api/finblue/desvincular', [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);
        self::assertResponseStatusCodeSame(204);

        foreach ([$token, str_repeat('a', 64), null] as $ruim) {
            foreach ($this->asTresRotas($doc) as $rota) {
                self::assertSame('token_invalido', $this->pedir($rota, [], $ruim)['erro'] ?? null);
                self::assertResponseStatusCodeSame(401);
            }
        }
    }

    #[TestDox('conta suspensa pelo Master ou a pedido do primário: 403 nas três rotas, sem ler arquivo')]
    public function testContaForaDoAr(): void
    {
        $doc = $this->documento($this->pasta($this->escritorio), PastaDocumento::CATEGORIA_CONTRATO, 'c.pdf');
        $docDoOutro = $this->documento($this->pasta($this->outro), PastaDocumento::CATEGORIA_CONTRATO, 'c.pdf');
        $casos = [[$this->vinculado($this->escritorio), $doc], [$this->vinculado($this->outro), $docDoOutro]];
        $this->em->persist(new PedidoDeExclusaoDeConta($this->outro, $this->primario, 'Não uso mais', new \DateTimeImmutable()));
        $this->escritorio->setIsActive(false);
        $this->em->flush();

        foreach ($casos as [$token, $documento]) {
            foreach ($this->asTresRotas($documento) as $rota) {
                self::assertSame('escritorio_suspenso', $this->pedir($rota, [], $token)['erro'] ?? null);
                self::assertResponseStatusCodeSame(403);
            }
        }
        self::assertSame([], $this->leiturasAuditadas());
    }

    #[TestDox('cota: pastas, documentos e ids somam na mesma cota de 60 por minuto por token; o 61º dá 429 com Retry-After')]
    public function testCotaDasListas(): void
    {
        $this->limiteReal('limiter.finblue_pastas', 60);
        $token = $this->vinculado($this->escritorio);
        foreach (range(1, 20) as $ignorado) {
            foreach (['pastas', 'documentos', 'documentos/disponiveis'] as $rota) {
                $this->pedir('/api/finblue/' . $rota, ['limite' => '1'], $token);
                self::assertResponseStatusCodeSame(200);
            }
        }

        $this->conferirMuitasTentativas($this->ids([], $token));
        $this->conferirMuitasTentativas($this->lista([], $token));
    }

    #[TestDox('cota do arquivo: própria, de 30 por minuto por token; o 31º dá 429 com Retry-After e as listas seguem')]
    public function testCotaDoArquivo(): void
    {
        $this->limiteReal('limiter.finblue_arquivo', 30);
        $token = $this->vinculado($this->escritorio);
        for ($i = 0; $i < 30; ++$i) {
            $this->arquivo('1', $token);
            self::assertResponseStatusCodeSame(404);
        }

        $this->conferirMuitasTentativas($this->arquivo('1', $token));
        $this->lista([], $token);
        self::assertResponseStatusCodeSame(200);
    }

    // ── apoio ───────────────────────────────────────────────────────────────────

    /** O documento está nas duas listas e o arquivo abre, com os bytes dele. */
    private function saiNasTresRotas(PastaDocumento $doc, string $token): void
    {
        $id = $doc->getId();
        self::assertContains($id, array_column($this->lista([], $token)['documentos'], 'id'), 'lista');
        self::assertContains($id, $this->ids([], $token)['ids'], 'ids');
        $this->arquivo($id, $token);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(self::CONTEUDO, $this->client->getInternalResponse()->getContent());
    }

    /** Vai para a lixeira e aparece como `removido`: é o que a restrição seguinte tem de esconder também. */
    private function irParaLixeira(PastaDocumento $doc, string $token): void
    {
        $this->sql('UPDATE pasta_documento SET excluido_em = now() WHERE id = :id', ['id' => $doc->getId()]);
        $estados = array_column($this->lista(['desde' => '2020-01-01T00:00:00Z'], $token)['documentos'], 'estado', 'id');
        self::assertSame('removido', $estados[$doc->getId()] ?? null);
        $this->arquivo($doc->getId(), $token);
        self::assertResponseStatusCodeSame(404);
    }

    /** O documento não aparece nas duas listas (nem como removido) e o arquivo responde como um id que não existe. */
    private function naoSaiEmRotaNenhuma(PastaDocumento $doc, string $token): void
    {
        $id = $doc->getId();
        self::assertNotContains($id, array_column($this->lista([], $token)['documentos'], 'id'), 'lista');
        self::assertNotContains($id, array_column($this->lista(['desde' => '2020-01-01T00:00:00Z'], $token)['documentos'], 'id'), 'lista com desde');
        self::assertNotContains($id, $this->ids([], $token)['ids'], 'ids');
        $recusa = $this->arquivo($id, $token);
        self::assertResponseStatusCodeSame(404);
        self::assertSame($this->arquivo(2147483647, $token), $recusa, 'a recusa é a mesma de um id que não existe');
    }

    private function fecharPasta(Pasta $pasta, string $caso): void
    {
        // As requisições anteriores esvaziaram o EntityManager: a pasta volta do banco.
        $pasta = $this->em->find(Pasta::class, $pasta->getId());
        self::assertNotNull($pasta);
        match ($caso) {
            'cadeado_por_pessoa' => $this->trancar($pasta, ModoDoCadeado::PorPessoa),
            'cadeado_todos' => $this->trancar($pasta, ModoDoCadeado::Todos),
            'sigilo' => $this->vincularProcesso($pasta, 1),
            'segredo_manual' => $this->vincularProcesso($pasta, null, segredoManual: true),
            'sigilo_no_apensado' => [$this->vincularProcesso($pasta, 0), $this->vincularProcesso($pasta, 2, principal: false)],
            'excluida' => $this->sql('UPDATE pasta SET excluida_em = now() WHERE id = :id', ['id' => $pasta->getId()]),
            default => self::fail('caso desconhecido: ' . $caso),
        };
    }

    private function trancar(Pasta $pasta, ModoDoCadeado $modo): void
    {
        $this->em->persist(new CadeadoDaPasta($pasta->getTenant(), $pasta, $modo, null, new \DateTimeImmutable()));
        $this->em->flush();
    }

    private function vincularProcesso(Pasta $pasta, ?int $sigilo, bool $principal = true, bool $segredoManual = false): void
    {
        $processo = new Processo();
        $processo->setNumeroProcesso('0701134572025807' . random_int(1000, 9999));
        $processo->setSiglaTribunal('TJDFT');
        $processo->setClasseProcessual('Procedimento Comum');
        $processo->setAssuntoProcessual('Assunto');
        $processo->setTenant($pasta->getTenant());
        $processo->setNivelSigilo($sigilo);
        $this->em->persist($processo);
        $vinculo = new PastaProcesso($pasta, $processo);
        $vinculo->setPrincipal($principal);
        $this->em->persist($vinculo);
        $this->em->flush();
        if ($segredoManual) {
            $this->sql('UPDATE processo SET segredo_manual = true WHERE id = :id', ['id' => $processo->getId()]);
        }
    }

    private function vinculado(Tenant $tenant, bool $contrato = true, bool $identificacao = true, ModoDosDocumentosFinblue $modo = ModoDosDocumentosFinblue::Referencia): string
    {
        $agora = new \DateTimeImmutable();
        $token = TokenDoFinblue::gerar();
        $integracao = new IntegracaoFinblue($tenant);
        $integracao->gerarCodigo(CodigoDeVinculo::resumo(CodigoDeVinculo::gerar()), $this->primario, $agora);
        $integracao->vincular(TokenDoFinblue::resumo($token), 'org-' . $tenant->getId(), 'Org', $agora);
        $integracao->enviarContrato($contrato, $agora);
        $integracao->enviarIdentificacao($identificacao, $agora);
        $integracao->escolherModoDosDocumentos($modo, $agora);
        $this->em->persist($integracao);
        $this->em->flush();

        return $token;
    }

    private function pasta(Tenant $tenant, ?string $nup = null): Pasta
    {
        $pasta = (new Pasta())->setNup($nup ?? uniqid('P-'));
        $pasta->setTenant($tenant);
        $this->em->persist($pasta);
        $this->em->flush();

        return $pasta;
    }

    private function secao(Pasta $pasta, string $nome): PastaSecao
    {
        $secao = (new PastaSecao())->setNome($nome)->setPasta($pasta)->setTenant($pasta->getTenant());
        $this->em->persist($secao);
        $this->em->flush();

        return $secao;
    }

    /** Sem `$caminho`, grava um arquivo de verdade no armazenamento (apagado no fim do teste). */
    private function documento(Pasta $pasta, string $categoria, string $nome = 'arquivo.pdf', ?PastaSecao $secao = null, ?string $caminho = null): PastaDocumento
    {
        $doc = (new PastaDocumento())->setTitulo($nome)->setNomeOriginal($nome)->setCategoria($categoria)
            ->setCaminhoArquivo($caminho ?? $this->gravarArquivo($pasta->getTenant()))
            ->setMimeType('application/pdf')->setTamanhoBytes(10)
            ->setPasta($pasta)->setSecao($secao)->setTenant($pasta->getTenant());
        $this->em->persist($doc);
        $this->em->flush();

        return $doc;
    }


    private function gravarArquivo(?Tenant $tenant): string
    {
        $chave = static::getContainer()->get(ArmazenamentoDeArquivos::class)->gravar(
            ChavesDePasta::novoDocumento((new PastaDocumento())->setTenant($tenant), 'pdf'),
            FonteDeConteudo::deTexto(self::CONTEUDO),
        )->chave;
        $this->gravados[] = $chave;

        return $chave->nome;
    }

    private function naLixeira(PastaDocumento $doc): PastaDocumento
    {
        $doc->marcarExcluido($this->primario, new \DateTimeImmutable());
        $this->em->flush();

        return $doc;
    }

    private function datar(PastaDocumento $doc, string $quando): void
    {
        $this->sql('UPDATE pasta_documento SET uploaded_at = :q WHERE id = :id', ['q' => $quando, 'id' => $doc->getId()]);
    }

    /** @param array<string, mixed> $parametros */
    private function sql(string $sql, array $parametros): void
    {
        self::assertSame(1, $this->em->getConnection()->executeStatement($sql, $parametros));
    }

    /** @return list<array<string, mixed>> */
    private function leiturasAuditadas(): array
    {
        return $this->em->getConnection()->fetchAllAssociative(
            'SELECT * FROM audit_log WHERE action = :a AND tenant_id IN (:t, :o)',
            ['a' => AuditoriaDaLeituraPeloFinblue::ACAO, 't' => $this->escritorio->getId(), 'o' => $this->outro->getId()],
        );
    }

    /** @return list<string> */
    private function asTresRotas(PastaDocumento $doc): array
    {
        return ['/api/finblue/documentos', '/api/finblue/documentos/disponiveis', '/api/finblue/documentos/' . $doc->getId() . '/arquivo'];
    }

    private function conferirCabecalhos(string $tipo): void
    {
        $cabecalhos = $this->client->getResponse()->headers;
        self::assertStringStartsWith($tipo, (string) $cabecalhos->get('Content-Type'));
        self::assertStringContainsString('no-store', (string) $cabecalhos->get('Cache-Control'));
        self::assertStringNotContainsString('public', (string) $cabecalhos->get('Cache-Control'));
        self::assertSame([], $cabecalhos->getCookies(), 'a API não abre sessão');
    }

    /** @param array<string, mixed> $resposta */
    private function conferirMuitasTentativas(array $resposta): void
    {
        self::assertResponseStatusCodeSame(429);
        self::assertSame('muitas_tentativas', $resposta['erro']);
        self::assertMatchesRegularExpression('/^[1-9]\d*$/', (string) $this->client->getResponse()->headers->get('Retry-After'));
    }

    /** O limitador de verdade, em memória: o do teste é zerado a cada requisição (ver ApiDoFinblueTest). */
    private function limiteReal(string $servico, int $limite): void
    {
        $this->client->disableReboot();
        static::getContainer()->set($servico, new RateLimiterFactory(
            ['id' => $servico, 'policy' => 'sliding_window', 'limit' => $limite, 'interval' => '1 minute'],
            new InMemoryStorage(),
        ));
    }

    /**
     * @param array<string, string> $consulta
     *
     * @return array<string, mixed>
     */
    private function lista(array $consulta, string $token): array
    {
        return $this->pedir('/api/finblue/documentos', $consulta, $token);
    }

    /**
     * @param array<string, string> $consulta
     *
     * @return array<string, mixed>
     */
    private function ids(array $consulta, string $token): array
    {
        return $this->pedir('/api/finblue/documentos/disponiveis', $consulta, $token);
    }

    /** @return array<string, mixed> */
    private function arquivo(int|string|null $id, string $token): array
    {
        return $this->pedir('/api/finblue/documentos/' . $id . '/arquivo', [], $token);
    }

    /**
     * @param array<string, string> $consulta
     *
     * @return array<string, mixed> o JSON da resposta; vazio quando a resposta é o arquivo
     */
    private function pedir(string $caminho, array $consulta, ?string $token): array
    {
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $caminho, $consulta, [], $token !== null ? ['HTTP_AUTHORIZATION' => 'Bearer ' . $token] : []);
        $resposta = $this->client->getResponse();

        return $resposta instanceof BinaryFileResponse ? [] : (array) json_decode((string) $resposta->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
