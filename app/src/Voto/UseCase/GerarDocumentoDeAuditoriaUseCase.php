<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Voto\DTO\DocumentoDeAuditoria;
use App\Voto\DTO\VotanteNaAuditoria;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Enum\EstadoDaAssembleia;
use App\Voto\Enum\EstadoDaPauta;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Exception\SemPermissaoParaVerAsUnidadesException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\ParticipacaoNaPautaRepository;
use App\Voto\Repository\UnidadeDaAssembleiaRepository;
use App\Voto\Service\AcessoAAssembleia;
use App\Voto\Service\ComprovanteDoVoto;
use App\Voto\Service\IdentificacaoDaUnidade;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Documento de auditoria de uma pauta (desenho "18 - Voto - VS 09.12.26", menu da linha do Acompanhar): a lista de quem
 * votou, para a comissão e a auditoria, na versão com os dados que o Voto de condomínio tem (decisão do Coordenador,
 * lote 3): nome do responsável, identificação da unidade, faixa horária do voto e código do comprovante BJV, mais o
 * código BJA do documento. Sem IP, aparelho, localização nem imagens.
 *
 * Quem: quem vê a relação de votantes ({@see AcessoAAssembleia::podeVerRelacao()}), senão 403. Não encontrada (404):
 * assembleia de outro escritório, rascunho, arquivada, cenário sem lista de votantes, pauta de outra assembleia ou
 * retirada. Pauta que ainda espera a mesa: recusa (nada a auditar ainda).
 *
 * SIGILO: lê só a participação (unidade, pauta, hora), com a hora reduzida à hora cheia, como a relação da ata. Nunca
 * opções, contadores nem voto nominal. Cada emissão grava "Documento de auditoria emitido" no `audit_log`, só com ids.
 */
final class GerarDocumentoDeAuditoriaUseCase
{
    public const PAUTA_NAO_ABERTA = 'Esta pauta ainda não foi aberta para votação: ainda não há votantes para auditar.';

    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly UnidadeDaAssembleiaRepository $unidades,
        private readonly ParticipacaoNaPautaRepository $participacoes,
        private readonly AcessoAAssembleia $acesso,
        private readonly ComprovanteDoVoto $comprovantes,
        private readonly RegistrarAuditoriaDaRelacaoDeVotantesUseCase $trilha,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $relogio,
    ) {
    }

    /**
     * @throws AssembleiaNaoEncontradaException       404
     * @throws SemPermissaoParaVerAsUnidadesException  403
     * @throws OperacaoInvalidaNaAssembleiaException   pauta que ainda espera a mesa, ou histórico da assembleia excluído
     */
    public function executar(Tenant $tenant, int $assembleiaId, int $pautaId, User $ator, string $emitidoPor): DocumentoDeAuditoria
    {
        $assembleia = $this->assembleias->buscarDoEscritorio($assembleiaId, $tenant)
            ?? throw new AssembleiaNaoEncontradaException();
        $pauta = self::pautaAuditavel($assembleia, $pautaId);
        if (!$this->acesso->podeVerRelacao($ator, $assembleia)) {
            throw new SemPermissaoParaVerAsUnidadesException();
        }
        // Casca (spec voto-excluir-historico-0912, §7): a lista de votantes e os códigos BJV saíram com o histórico.
        $assembleia->exigirHistoricoPresente();
        if (EstadoDaPauta::Aguardando === $pauta->getEstado()) {
            throw new OperacaoInvalidaNaAssembleiaException(self::PAUTA_NAO_ABERTA);
        }

        $daPauta = array_values(array_filter(
            $this->unidades->listarDaAssembleia($assembleia),
            static fn (UnidadeDaAssembleia $u): bool => $pauta->aceitaBloco($u->getBloco()),
        ));
        $votantes = $this->votantes($pauta, $daPauta);
        $documento = new DocumentoDeAuditoria(
            $assembleia->getTitulo(),
            $pauta->getTitulo(),
            (string) $assembleia->getEntidadeNome(),
            $assembleia->getCenario(),
            \count(array_filter($daPauta, static fn (UnidadeDaAssembleia $u): bool => $u->isApta())),
            $votantes,
            $this->comprovantes->codigoDeAuditoria((int) $pauta->getId(), array_map(
                static fn (VotanteNaAuditoria $v): string => $v->identificacao . ';' . $v->faixa->format('Y-m-d H') . ';' . $v->comprovante,
                $votantes,
            )),
            $this->relogio->now(),
            $emitidoPor,
        );
        $this->trilha->emitiuDocumentoDeAuditoria($tenant, $ator, $assembleia, (int) $pauta->getId());
        $this->em->flush();

        return $documento;
    }

    /**
     * Uma ficha por unidade que votou na pauta, em ordem alfabética do nome (depois da identificação), com a hora
     * reduzida à hora cheia.
     *
     * @param list<UnidadeDaAssembleia> $daPauta
     *
     * @return list<VotanteNaAuditoria>
     */
    private function votantes(PautaDaAssembleia $pauta, array $daPauta): array
    {
        $votouEm = [];
        foreach ($this->participacoes->listarNominalDaPauta($pauta) as $participacao) {
            $votouEm[(int) $participacao->getUnidade()->getId()] = $participacao->getRegistradaEm();
        }
        $repetidas = IdentificacaoDaUnidade::repetidas($daPauta);
        $votantes = [];
        foreach ($daPauta as $unidade) {
            $em = $votouEm[(int) $unidade->getId()] ?? null;
            if (null === $em) {
                continue;
            }
            $nome = trim((string) $unidade->getResponsavel());
            $votantes[] = new VotanteNaAuditoria(
                '' !== $nome ? $nome : 'Não informado',
                IdentificacaoDaUnidade::exibir($unidade, isset($repetidas[$unidade->getIdentificacao()])),
                $em->setTime((int) $em->format('G'), 0),
                $this->comprovantes->codigo((int) $unidade->getId(), (int) $pauta->getId(), $em),
            );
        }
        $colacao = new \Collator('pt_BR');
        usort($votantes, static fn (VotanteNaAuditoria $x, VotanteNaAuditoria $y): int => $colacao->compare($x->nome, $y->nome) ?: $colacao->compare($x->identificacao, $y->identificacao));

        return $votantes;
    }

    /** A pauta pedida, se pode ter documento: assembleia publicada, não arquivada, cenário com lista, pauta da assembleia e não retirada. Senão, 404. */
    private static function pautaAuditavel(Assembleia $assembleia, int $pautaId): PautaDaAssembleia
    {
        if (EstadoDaAssembleia::Publicada !== $assembleia->getEstado() || $assembleia->arquivada() || !$assembleia->getCenario()->temListaDeVotantes()) {
            throw new AssembleiaNaoEncontradaException();
        }
        foreach ($assembleia->getPautas() as $pauta) {
            if ($pauta->getId() === $pautaId && !$pauta->retirada()) {
                return $pauta;
            }
        }

        throw new AssembleiaNaoEncontradaException();
    }
}
