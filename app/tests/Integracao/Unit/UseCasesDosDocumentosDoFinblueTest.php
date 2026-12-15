<?php

declare(strict_types=1);

namespace App\Tests\Integracao\Unit;

use App\Entity\Audit\AuditLog;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Integracao\DTO\CursorDasPastas;
use App\Integracao\DTO\DocumentoParaOFinblue;
use App\Integracao\DTO\ParametroDaConsulta;
use App\Integracao\DTO\PedidoDeIdsDeDocumentosInput;
use App\Integracao\DTO\PedidoDePastasInput;
use App\Integracao\Entity\IntegracaoFinblue;
use App\Integracao\Entity\ModoDosDocumentosFinblue;
use App\Integracao\Entity\TipoDeDocumentoDoFinblue;
use App\Integracao\Exception\DocumentoForaDoAlcanceException;
use App\Integracao\Exception\EscritorioForaDoArException;
use App\Integracao\Exception\ParametroDaApiInvalidoException;
use App\Integracao\Repository\DocumentosParaOFinblueRepository;
use App\Integracao\Service\AuditoriaDaLeituraPeloFinblue;
use App\Integracao\Service\ContaDoEscritorioNoAr;
use App\Integracao\UseCase\AbrirDocumentoParaOFinblueUseCase;
use App\Integracao\UseCase\LerDocumentosParaOFinblueUseCase;
use App\Integracao\UseCase\LerIdsDeDocumentosParaOFinblueUseCase;
use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\PastaDocumento;
use App\Repository\UserTenantRepository;
use App\Tenant\Repository\PedidoDeExclusaoDeContaRepository;
use App\Tenant\Service\BloqueioPorPedidoDeExclusao;
use App\Tenant\Service\RegraDosPrimarios;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/** Os três pedidos de documento do FinBlue, sem banco: página e cursor, chaves ligadas, conta fora do ar e recusa. */
#[CoversClass(LerDocumentosParaOFinblueUseCase::class)]
#[CoversClass(LerIdsDeDocumentosParaOFinblueUseCase::class)]
#[CoversClass(AbrirDocumentoParaOFinblueUseCase::class)]
#[CoversClass(DocumentoParaOFinblue::class)]
#[CoversClass(PedidoDeIdsDeDocumentosInput::class)]
#[CoversClass(ParametroDaConsulta::class)]
#[CoversClass(TipoDeDocumentoDoFinblue::class)]
final class UseCasesDosDocumentosDoFinblueTest extends TestCase
{
    private DocumentosParaOFinblueRepository&MockObject $documentos;
    private MockClock $relogio;
    private Tenant $tenant;
    private TestHandler $log;

    protected function setUp(): void
    {
        $this->documentos = $this->createMock(DocumentosParaOFinblueRepository::class);
        $this->relogio = new MockClock('2026-12-15 10:15:00', 'America/Sao_Paulo');
        $this->log = new TestHandler();
        $this->tenant = (new Tenant())->setName('Escritório X');
        $this->comId($this->tenant, 7);
    }

    #[TestDox('lista: pede uma a mais, passa só os tipos ligados e o cursor aponta o último da página')]
    public function testLista(): void
    {
        $this->documentos->expects(self::once())->method('pagina')
            ->with($this->tenant, [TipoDeDocumentoDoFinblue::Identificacao], null, null, 3)
            ->willReturn([$this->ficha(1), $this->ficha(2), $this->ficha(3)]);
        $integracao = $this->vinculada(contrato: false, identificacao: true);

        $r = $this->lerLista()->executar($integracao, new PedidoDePastasInput(null, null, 2));

        self::assertSame(['escritorio', 'consultado_em', 'configuracao', 'documentos', 'proximo'], array_keys($r));
        self::assertSame('2026-12-15T10:15:00-03:00', $r['consultado_em']);
        self::assertSame(['modo' => 'copia'], $r['configuracao']);
        self::assertSame([1, 2], array_column($r['documentos'], 'id'));
        $cursor = CursorDasPastas::decodificar((string) $r['proximo']);
        self::assertSame(2, $cursor->id);
        self::assertSame('2026-12-01 10:00:00', $cursor->alteradaEm->format('Y-m-d H:i:s'));
        self::assertNull($integracao->getUltimaConsultaPastas(), 'a contagem da tela é das pastas');
    }

    #[TestDox('ids: cursor do último id da página; última página e lista vazia têm proximo nulo')]
    public function testIds(): void
    {
        $this->documentos->method('idsDisponiveis')->willReturnOnConsecutiveCalls([4, 8, 9], [9], []);

        $primeira = $this->lerIds()->executar($this->vinculada(), new PedidoDeIdsDeDocumentosInput(0, 2));
        self::assertSame([4, 8], $primeira['ids']);
        self::assertSame(8, PedidoDeIdsDeDocumentosInput::daConsulta(['cursor' => (string) $primeira['proximo']])->depoisDoId);
        self::assertNull($this->lerIds()->executar($this->vinculada(), new PedidoDeIdsDeDocumentosInput(8, 2))['proximo']);
        $vazia = $this->lerIds()->executar($this->vinculada(false, false), new PedidoDeIdsDeDocumentosInput(0, 2));
        self::assertSame([], $vazia['ids']);
        self::assertNull($vazia['proximo']);
    }

    #[TestDox('arquivo: a chave sai do documento, com o nome do arquivo e os ids para a auditoria')]
    public function testArquivo(): void
    {
        $documento = $this->documento(981, 1234);
        $this->documentos->expects(self::once())->method('disponivel')
            ->with($this->tenant, TipoDeDocumentoDoFinblue::cases(), 981)
            ->willReturn($documento);

        $arquivo = $this->abrir()->executar($this->vinculada(), '981');

        self::assertSame('opaco.pdf', $arquivo->chave->nome);
        self::assertSame('Contrato assinado.pdf', $arquivo->nome);
        self::assertSame([981, 1234], [$arquivo->documentoId, $arquivo->pastaId]);
    }

    #[TestDox('arquivo: documento fora do alcance e id fora do formato dão a mesma recusa; id fora do formato nem consulta')]
    public function testArquivoForaDoAlcance(): void
    {
        $this->documentos->expects(self::once())->method('disponivel')->willReturn(null);

        foreach (['981', '0', '-1', 'abc', '1 OR 1=1', "1\n", '2147483648'] as $id) {
            try {
                $this->abrir()->executar($this->vinculada(), $id);
                self::fail('abriu ' . $id);
            } catch (DocumentoForaDoAlcanceException $e) {
                self::assertSame('', $e->getMessage());
            }
        }
    }

    #[TestDox('arquivo: caminho impossível no banco dá a mesma recusa, e o log leva só os ids, sem caminho nem nome')]
    public function testCaminhoInvalidoVaiParaOLogSemDado(): void
    {
        $this->documentos->method('disponivel')->willReturn($this->documento(981, 1234)->setCaminhoArquivo('../segredo.pdf'));

        try {
            $this->abrir()->executar($this->vinculada(), '981');
            self::fail('abriu');
        } catch (DocumentoForaDoAlcanceException $e) {
            self::assertNull($e->getPrevious());
        }

        self::assertCount(1, $this->log->getRecords());
        $registro = $this->log->getRecords()[0];
        self::assertSame('ERROR', $registro->level->getName());
        self::assertSame(['documento_id' => 981, 'tenant_id' => 7], $registro->context);
        self::assertStringNotContainsString('segredo', $registro->message);
    }

    #[TestDox('conta fora do ar (suspensa ou a pedido): os três recusam sem consultar documento')]
    public function testContaForaDoAr(): void
    {
        $this->documentos->expects(self::never())->method(self::anything());

        foreach ([false, true] as $aPedido) {
            $this->tenant->setIsActive($aPedido);
            $pedidos = [
                fn () => $this->lerLista($aPedido)->executar($this->vinculada(), new PedidoDePastasInput(null, null, 2)),
                fn () => $this->lerIds($aPedido)->executar($this->vinculada(), new PedidoDeIdsDeDocumentosInput(0, 2)),
                fn () => $this->abrir($aPedido)->executar($this->vinculada(), '1'),
            ];
            foreach ($pedidos as $pedido) {
                try {
                    $pedido();
                    self::fail('atendeu a conta fora do ar');
                } catch (EscritorioForaDoArException) {
                    self::addToAssertionCount(1);
                }
            }
        }
    }

    #[TestDox('removido: só id, pasta_id, estado e alterado_em')]
    public function testRemovido(): void
    {
        $item = DocumentoParaOFinblue::removido(977, 1234, new \DateTimeImmutable('2026-12-14 08:00:00'))->paraResposta();

        self::assertSame(['id' => 977, 'pasta_id' => 1234, 'estado' => 'removido', 'alterado_em' => '2026-12-14T08:00:00-03:00'], $item);
    }

    #[TestDox('tipos: contrato e identificação são as únicas categorias que viram tipo; a chave desligada tira o dela')]
    public function testTipos(): void
    {
        self::assertSame(['CONTRATO', 'IDENTIFICACAO'], array_map(static fn (TipoDeDocumentoDoFinblue $t): string => $t->categoria(), TipoDeDocumentoDoFinblue::cases()));
        self::assertSame(TipoDeDocumentoDoFinblue::Identificacao, TipoDeDocumentoDoFinblue::daCategoria('IDENTIFICACAO'));
        self::assertSame([], $this->vinculada(false, false)->tiposDeDocumentoLigados());
        self::assertSame([TipoDeDocumentoDoFinblue::ContratoDeHonorarios], $this->vinculada(true, false)->tiposDeDocumentoLigados());
        $this->expectException(\LogicException::class);
        TipoDeDocumentoDoFinblue::daCategoria('DEMAIS');
    }

    #[TestDox('ids: limite padrão 500, faixa 1 a 1000')]
    public function testLimiteDosIds(): void
    {
        self::assertSame(500, PedidoDeIdsDeDocumentosInput::daConsulta([])->limite);
        self::assertSame(1000, PedidoDeIdsDeDocumentosInput::daConsulta(['limite' => '1000'])->limite);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function consultasInvalidas(): iterable
    {
        yield 'limite 0' => [['limite' => '0'], 'limite'];
        yield 'limite 1001' => [['limite' => '1001'], 'limite'];
        yield 'limite lista' => [['limite' => ['1']], 'limite'];
        yield 'cursor estragado' => [['cursor' => '%%%'], 'cursor'];
        yield 'cursor vazio' => [['cursor' => ''], 'cursor'];
        yield 'cursor com id zero' => [['cursor' => base64_encode('{"i":0}')], 'cursor'];
        yield 'cursor acima da coluna' => [['cursor' => base64_encode('{"i":2147483648}')], 'cursor'];
        yield 'cursor da lista com dados' => [['cursor' => base64_encode('{"t":"2026-12-01T10:00:00-03:00","i":1}')], 'cursor'];
    }

    /** @param array<string, mixed> $consulta */
    #[DataProvider('consultasInvalidas')]
    #[TestDox('ids: $_dataName dá parametro_invalido no campo certo')]
    public function testConsultaInvalida(array $consulta, string $campo): void
    {
        try {
            PedidoDeIdsDeDocumentosInput::daConsulta($consulta);
            self::fail('aceitou');
        } catch (ParametroDaApiInvalidoException $e) {
            self::assertSame($campo, $e->campo);
        }
    }

    #[TestDox('auditoria: a ação cabe na coluna de 10 caracteres')]
    public function testAcaoCabeNaColuna(): void
    {
        self::assertLessThanOrEqual(10, strlen((new AuditLog())->setAction(AuditoriaDaLeituraPeloFinblue::ACAO)->getAction()));
    }

    private function lerLista(bool $suspensaAPedido = false): LerDocumentosParaOFinblueUseCase
    {
        return new LerDocumentosParaOFinblueUseCase($this->documentos, $this->relogio, $this->contaNoAr($suspensaAPedido));
    }

    private function lerIds(bool $suspensaAPedido = false): LerIdsDeDocumentosParaOFinblueUseCase
    {
        return new LerIdsDeDocumentosParaOFinblueUseCase($this->documentos, $this->relogio, $this->contaNoAr($suspensaAPedido));
    }

    private function abrir(bool $suspensaAPedido = false): AbrirDocumentoParaOFinblueUseCase
    {
        // A auditoria (final) se prova no funcional, com o banco; aqui `executar()` não pode nem tocar nela.
        $auditoria = (new \ReflectionClass(AuditoriaDaLeituraPeloFinblue::class))->newInstanceWithoutConstructor();

        return new AbrirDocumentoParaOFinblueUseCase($this->documentos, $this->contaNoAr($suspensaAPedido), $auditoria, new Logger('teste', [$this->log]));
    }

    private function contaNoAr(bool $suspensaAPedido): ContaDoEscritorioNoAr
    {
        $pedidos = $this->createStub(PedidoDeExclusaoDeContaRepository::class);
        $pedidos->method('existePendente')->willReturn($suspensaAPedido);

        return new ContaDoEscritorioNoAr(new BloqueioPorPedidoDeExclusao($pedidos, new RegraDosPrimarios($this->createStub(UserTenantRepository::class))));
    }

    private function vinculada(bool $contrato = true, bool $identificacao = true): IntegracaoFinblue
    {
        $agora = $this->relogio->now();
        $integracao = new IntegracaoFinblue($this->tenant);
        $integracao->gerarCodigo('c', new User(), $agora);
        $integracao->vincular('t', '1', 'Org', $agora);
        $integracao->enviarContrato($contrato, $agora);
        $integracao->enviarIdentificacao($identificacao, $agora);
        $integracao->escolherModoDosDocumentos(ModoDosDocumentosFinblue::Copia, $agora);

        return $integracao;
    }

    private function ficha(int $id): DocumentoParaOFinblue
    {
        $em = new \DateTimeImmutable('2026-12-01 10:00:00');

        return DocumentoParaOFinblue::disponivel($id, 1, $em, TipoDeDocumentoDoFinblue::Identificacao, 'rg.pdf', 'application/pdf', 1, null, $em);
    }

    private function documento(int $id, int $pastaId): PastaDocumento
    {
        $pasta = new Pasta();
        $this->comId($pasta, $pastaId);
        $documento = (new PastaDocumento())->setNomeOriginal('Contrato assinado.pdf')->setCaminhoArquivo('opaco.pdf')
            ->setPasta($pasta)->setTenant($this->tenant);
        $this->comId($documento, $id);

        return $documento;
    }

    private function comId(object $objeto, int $id): void
    {
        (new \ReflectionProperty($objeto, 'id'))->setValue($objeto, $id);
    }
}
