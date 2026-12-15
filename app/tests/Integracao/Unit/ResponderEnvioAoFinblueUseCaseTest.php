<?php

declare(strict_types=1);

namespace App\Tests\Integracao\Unit;

use App\Entity\Auth\User;
use App\Entity\Permission\AccessRequest;
use App\Entity\Tenant\Tenant;
use App\Integracao\Entity\EventoDaIntegracaoFinblue;
use App\Integracao\Entity\IntegracaoFinblue;
use App\Integracao\Entity\TipoDeDocumentoDoFinblue;
use App\Integracao\Exception\RespostaAoFinblueRecusadaException;
use App\Integracao\Repository\DocumentosParaOFinblueRepository;
use App\Integracao\Repository\IntegracaoFinblueRepository;
use App\Integracao\Service\PerguntasDeEnvioAoFinblue;
use App\Integracao\UseCase\ResponderEnvioAoFinblueUseCase;
use App\Pasta\Entity\Pasta;
use App\Pasta\Entity\PastaDocumento;
use App\Pasta\Exception\PastaDeOutroEscritorioException;
use App\Pasta\Exception\SemPermissaoParaEditarPastaException;
use App\Pasta\Repository\PastaDocumentoRepository;
use App\Service\PermissionChecker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/** "Enviar ao FinBlue?": quando a pergunta existe, quanto ela custa, e o que cada resposta grava. */
#[CoversClass(ResponderEnvioAoFinblueUseCase::class)]
#[CoversClass(PerguntasDeEnvioAoFinblue::class)]
#[CoversClass(PastaDocumento::class)]
final class ResponderEnvioAoFinblueUseCaseTest extends TestCase
{
    private const CONTRATO = TipoDeDocumentoDoFinblue::ContratoDeHonorarios;
    private const IDENTIDADE = TipoDeDocumentoDoFinblue::Identificacao;

    private IntegracaoFinblueRepository&MockObject $integracoes;
    private DocumentosParaOFinblueRepository&MockObject $livres;
    private PastaDocumentoRepository&MockObject $documentos;
    private PermissionChecker&MockObject $permissao;
    private MockClock $relogio;
    private Tenant $tenant;
    private User $usuario;

    protected function setUp(): void
    {
        $this->integracoes = $this->createMock(IntegracaoFinblueRepository::class);
        $this->integracoes->method('emTransacao')->willReturnCallback(static fn (callable $acao): mixed => $acao());
        $this->livres = $this->createMock(DocumentosParaOFinblueRepository::class);
        $this->documentos = $this->createMock(PastaDocumentoRepository::class);
        $this->permissao = $this->createMock(PermissionChecker::class);
        $this->relogio = new MockClock('2026-12-15 14:00:00', 'America/Sao_Paulo');
        $this->tenant = new Tenant();
        $this->usuario = new User();
    }

    // ── as respostas ────────────────────────────────────────────────────────────

    #[TestDox('Sim e Não gravam a resposta, o tipo mostrado, quem e quando, exigindo EDITAR a pasta')]
    public function testSimENao(): void
    {
        $this->permissao->expects(self::exactly(2))->method('canAccessResource')
            ->with($this->usuario, $this->tenant, AccessRequest::RESOURCE_PASTA, 7, AccessRequest::ACTION_EDIT)->willReturn(true);
        $this->integracoes->method('doEscritorioParaResponder')->with($this->tenant)->willReturn($this->vinculada());
        $this->livres->method('semImpedimento')->willReturnArgument(1);
        $this->documentos->expects(self::exactly(2))->method('salvar');

        foreach ([true, false] as $enviar) {
            $doc = $this->documento(10);
            $this->useCase()->executar($doc, self::IDENTIDADE, $enviar, $this->usuario, $this->tenant);

            self::assertSame($enviar, $doc->getEnviarAoFinblue());
            self::assertSame(self::IDENTIDADE, $doc->getTipoNoFinblue());
            self::assertSame($this->usuario, $doc->getRespondidoAoFinbluePor());
            self::assertEquals($this->relogio->now(), $doc->getRespondidoAoFinblueEm());
            self::assertNull($doc->getModificadoEm(), 'responder não é editar o documento');
        }
    }

    #[TestDox('desfazer o Sim grava o Não mesmo com a chave desligada ou a pasta fechada; não vale ao contrário nem para outro tipo')]
    public function testDesfazer(): void
    {
        $this->permissao->method('canAccessResource')->willReturn(true);
        $this->integracoes->method('doEscritorioParaResponder')->willReturn($this->vinculada(false, false));
        $this->livres->method('semImpedimento')->willReturn([]);
        $doc = $this->documento(10);
        $doc->responderEnvioAoFinblue(true, self::IDENTIDADE, $this->usuario, $this->relogio->now());

        $this->recusa($doc, self::CONTRATO, false);
        $this->recusa($doc, self::IDENTIDADE, true);
        $this->useCase()->executar($doc, self::IDENTIDADE, false, $this->usuario, $this->tenant);
        self::assertFalse($doc->getEnviarAoFinblue());
        $this->recusa($doc, self::IDENTIDADE, true);
        $this->recusa($doc, self::IDENTIDADE, false);
    }

    /** @return iterable<string, array{string}> */
    public static function semPergunta(): iterable
    {
        yield 'tipo diferente do mostrado' => ['outro_tipo'];
        yield 'escritório sem vínculo' => ['sem_vinculo'];
        yield 'vínculo desfeito' => ['desvinculado'];
        yield 'chave daquele tipo desligada' => ['chave_desligada'];
        yield 'pasta fechada ou documento na lixeira' => ['impedido'];
        yield 'categoria exata' => ['categoria_exata'];
        yield 'nome que não parece nada' => ['nome_comum'];
    }

    #[TestDox('sem a pergunta aberta, o Sim é recusado e nada é gravado: $_dataName')]
    #[DataProvider('semPergunta')]
    public function testSemPergunta(string $caso): void
    {
        $this->permissao->method('canAccessResource')->willReturn(true);
        $desvinculada = $this->vinculada();
        $desvinculada->desvincular(EventoDaIntegracaoFinblue::Desvinculado, $this->relogio->now());
        $this->integracoes->method('doEscritorioParaResponder')->willReturn(match ($caso) {
            'sem_vinculo' => null,
            'desvinculado' => $desvinculada,
            'chave_desligada' => $this->vinculada(true, false),
            default => $this->vinculada(),
        });
        $this->livres->method('semImpedimento')->willReturnCallback(static fn (Tenant $t, array $ids): array => $caso === 'impedido' ? [] : $ids);
        $this->documentos->expects(self::never())->method('salvar');
        $doc = match ($caso) {
            'categoria_exata' => $this->documento(10)->setCategoria(PastaDocumento::CATEGORIA_IDENTIFICACAO),
            'nome_comum' => $this->documento(10, 'Petição.pdf'),
            default => $this->documento(10),
        };

        $this->recusa($doc, $caso === 'outro_tipo' ? self::CONTRATO : self::IDENTIDADE, true);
        self::assertNull($doc->getEnviarAoFinblue());
    }

    #[TestDox('documento ou pasta de outro escritório e quem não edita a pasta: recusados antes de ler o vínculo')]
    public function testGuardas(): void
    {
        $this->integracoes->expects(self::never())->method('doEscritorioParaResponder');
        $this->documentos->expects(self::never())->method('salvar');
        $this->permissao->method('canAccessResource')->willReturn(false);

        $pastaAlheia = $this->documento(10);
        $pastaAlheia->getPasta()?->setTenant(new Tenant());
        foreach ([$this->documento(10)->setTenant(new Tenant()), $pastaAlheia] as $doc) {
            try {
                $this->useCase()->executar($doc, self::IDENTIDADE, true, $this->usuario, $this->tenant);
                self::fail('respondeu por outro escritório');
            } catch (PastaDeOutroEscritorioException) {
                self::assertNull($doc->getEnviarAoFinblue());
            }
        }

        $this->expectException(SemPermissaoParaEditarPastaException::class);
        $this->useCase()->executar($this->documento(10), self::IDENTIDADE, true, $this->usuario, $this->tenant);
    }

    // ── a categoria depois da resposta ──────────────────────────────────────────

    #[TestDox('trocar a categoria apaga o Sim por inteiro; gravar a mesma categoria não mexe; o Não continua')]
    public function testCategoriaDepoisDaResposta(): void
    {
        $sim = $this->documento(10);
        $sim->responderEnvioAoFinblue(true, self::IDENTIDADE, $this->usuario, $this->relogio->now());
        $sim->setCategoria(PastaDocumento::CATEGORIA_DEMAIS);
        self::assertTrue($sim->getEnviarAoFinblue());
        $sim->setCategoria(PastaDocumento::CATEGORIA_PECA);
        self::assertSame([null, null, null, null], [$sim->getEnviarAoFinblue(), $sim->getTipoNoFinblue(), $sim->getRespondidoAoFinbluePor(), $sim->getRespondidoAoFinblueEm()]);

        $nao = $this->documento(11);
        $nao->responderEnvioAoFinblue(false, self::IDENTIDADE, $this->usuario, $this->relogio->now());
        $nao->setCategoria(PastaDocumento::CATEGORIA_PECA);
        self::assertFalse($nao->getEnviarAoFinblue());
    }

    // ── o custo na aba ──────────────────────────────────────────────────────────

    #[TestDox('pasta sem documento candidato não faz consulta nenhuma, nem a do vínculo')]
    public function testSemCandidatoSemConsulta(): void
    {
        $this->integracoes->expects(self::never())->method('doEscritorio');
        $this->livres->expects(self::never())->method('semImpedimento');
        $negado = $this->documento(12);
        $negado->responderEnvioAoFinblue(false, self::IDENTIDADE, $this->usuario, $this->relogio->now());

        self::assertSame([], $this->perguntas()->nosDocumentos([
            $this->documento(10, 'Petição.pdf'),
            $this->documento(11)->setCategoria(PastaDocumento::CATEGORIA_IDENTIFICACAO),
            $negado,
        ], $this->tenant));
    }

    #[TestDox('escritório sem vínculo paga só a consulta do vínculo e não mostra nada')]
    public function testSemVinculo(): void
    {
        $this->integracoes->expects(self::once())->method('doEscritorio')->willReturn(null);
        $this->livres->expects(self::never())->method('semImpedimento');

        self::assertSame([], $this->perguntas()->nosDocumentos([$this->documento(10), $this->documento(11)], $this->tenant));
    }

    #[TestDox('com vínculo, uma consulta serve a todos os documentos; o Sim aparece como confirmado e o impedido some')]
    public function testUmaConsultaParaTodos(): void
    {
        $this->integracoes->expects(self::once())->method('doEscritorio')->willReturn($this->vinculada());
        $this->livres->expects(self::once())->method('semImpedimento')->with($this->tenant, [10, 11, 13])->willReturn([10, 13]);
        $confirmado = $this->documento(12);
        $confirmado->responderEnvioAoFinblue(true, self::IDENTIDADE, $this->usuario, $this->relogio->now());

        $saida = $this->perguntas()->nosDocumentos([
            $this->documento(10), $this->documento(11), $confirmado, $this->documento(13, 'Contrato de honorários.pdf'),
        ], $this->tenant);

        ksort($saida);
        self::assertSame(
            [10 => ['identificacao', false], 12 => ['identificacao', true], 13 => ['contrato_honorarios', false]],
            array_map(static fn ($envio): array => [$envio->tipo->value, $envio->confirmado], $saida),
        );
    }

    // ── montagem ────────────────────────────────────────────────────────────────

    private function recusa(PastaDocumento $doc, TipoDeDocumentoDoFinblue $tipo, bool $enviar): void
    {
        try {
            $this->useCase()->executar($doc, $tipo, $enviar, $this->usuario, $this->tenant);
            self::fail('aceitou uma resposta sem pergunta');
        } catch (RespostaAoFinblueRecusadaException) {
            self::addToAssertionCount(1);
        }
    }

    private function perguntas(): PerguntasDeEnvioAoFinblue
    {
        return new PerguntasDeEnvioAoFinblue($this->integracoes, $this->livres);
    }

    private function useCase(): ResponderEnvioAoFinblueUseCase
    {
        return new ResponderEnvioAoFinblueUseCase($this->integracoes, $this->perguntas(), $this->documentos, $this->permissao, $this->relogio);
    }

    private function vinculada(bool $contrato = true, bool $identificacao = true): IntegracaoFinblue
    {
        $agora = $this->relogio->now();
        $integracao = new IntegracaoFinblue($this->tenant);
        $integracao->gerarCodigo('c', $this->usuario, $agora);
        $integracao->vincular('t', '1', 'Org', $agora);
        $integracao->enviarContrato($contrato, $agora);
        $integracao->enviarIdentificacao($identificacao, $agora);

        return $integracao;
    }

    private function documento(int $id, string $nome = 'RG do cliente.pdf'): PastaDocumento
    {
        $pasta = new Pasta();
        $pasta->setTenant($this->tenant);
        $doc = (new PastaDocumento())->setTitulo($nome)->setNomeOriginal($nome)->setCategoria(PastaDocumento::CATEGORIA_DEMAIS)
            ->setPasta($pasta)->setTenant($this->tenant);
        foreach ([[$pasta, 7], [$doc, $id]] as [$objeto, $valor]) {
            (new \ReflectionProperty($objeto, 'id'))->setValue($objeto, $valor);
        }

        return $doc;
    }
}
