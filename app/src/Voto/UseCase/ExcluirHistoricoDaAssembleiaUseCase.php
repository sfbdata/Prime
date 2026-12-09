<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Audit\AuditLog;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Shared\Armazenamento\ChaveDeArquivo;
use App\Voto\DTO\SeloDeIntegridade;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\HistoricoDaAssembleiaRepository;
use App\Voto\Repository\ParticipacaoNaPautaRepository;
use App\Voto\Repository\PautaDaAssembleiaRepository;
use App\Voto\Service\FotosDasCandidaturas;
use App\Voto\Service\SeloDeIntegridadeDaAssembleia;
use App\Voto\Service\SerializacaoDaConfiguracao;
use App\Voto\Service\TransacaoDoVoto;

/**
 * Excluir o histórico da assembleia (spec docs/specs/voto-excluir-historico-0912.md; desenho "18 - Voto - VS 09.12.26",
 * bloco 5). Quem: a comissão (nível Editar), depois de gerar a ata e o relatório. Para quê: apagar para sempre o dado da
 * eleição (cédulas, comprovantes, lista de aptos, ocorrências e resultado) e guardar só a casca e a prova do que existiu.
 *
 * Passos:
 *  1. a confirmação (EXCLUIR, sem diferenciar maiúsculas) vem antes de qualquer leitura: sem ela nada muda;
 *  2. a mesma trava do Apagar ({@see SerializacaoDaConfiguracao}) e UMA transação ({@see TransacaoDoVoto}: a recusa de
 *     negócio desfaz sem fechar o EntityManager);
 *  3. posse do escritório; as pautas TRAVADAS (FOR UPDATE) uma a uma em id crescente, os contadores relidos; o voto em
 *     trânsito termina antes (e entra no selo) ou espera e é recusado com a pauta encerrada;
 *  4. encerra as pautas com prazo vencido e confere a regra ({@see Assembleia::exigirHistoricoExcluivel()});
 *  5. o selo de integridade e as chaves das fotos, ANTES de apagar;
 *  6. apaga por SQL ({@see HistoricoDaAssembleiaRepository}), grava, esquece o que estava carregado, recarrega a
 *     assembleia, marca a casca e grava a trilha `voto_exclh` (sem nenhum dado de votante);
 *  7. depois do COMMIT, as fotos saem do armazenamento.
 *
 * O caminho do voto não muda. Assembleia de outro escritório: {@see AssembleiaNaoEncontradaException} (404).
 */
final class ExcluirHistoricoDaAssembleiaUseCase
{
    public const PALAVRA_DE_CONFIRMACAO = 'EXCLUIR';
    public const ACAO = 'voto_exclh';
    public const EVENTO = 'Histórico da assembleia excluído';

    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly PautaDaAssembleiaRepository $pautas,
        private readonly ParticipacaoNaPautaRepository $participacoes,
        private readonly HistoricoDaAssembleiaRepository $historico,
        private readonly SeloDeIntegridadeDaAssembleia $selo,
        private readonly TransacaoDoVoto $transacao,
        private readonly SerializacaoDaConfiguracao $serializacao,
        private readonly FotosDasCandidaturas $fotos,
    ) {
    }

    /** @return string o título da assembleia (para o aviso de sucesso) */
    public function executar(Tenant $tenant, User $ator, int $assembleiaId, string $porNome, string $confirmacao, ?\DateTimeImmutable $agora = null): string
    {
        self::exigirConfirmacao($confirmacao);
        $agora ??= new \DateTimeImmutable();

        return $this->serializacao->executar($tenant, $assembleiaId, function () use ($tenant, $ator, $assembleiaId, $porNome, $agora): string {
            /** @var array{titulo: string, fotos: list<ChaveDeArquivo>} $feito */
            $feito = $this->transacao->executar(fn (): array => $this->excluirNaTransacao($tenant, $ator, $assembleiaId, $porNome, $agora));
            $this->fotos->descartar($feito['fotos'], 'histórico da assembleia excluído');

            return $feito['titulo'];
        });
    }

    private static function exigirConfirmacao(string $confirmacao): void
    {
        if (self::PALAVRA_DE_CONFIRMACAO !== mb_strtoupper(trim($confirmacao))) {
            throw new OperacaoInvalidaNaAssembleiaException('Escreva EXCLUIR para confirmar.');
        }
    }

    /** @return array{titulo: string, fotos: list<ChaveDeArquivo>} */
    private function excluirNaTransacao(Tenant $tenant, User $ator, int $assembleiaId, string $porNome, \DateTimeImmutable $agora): array
    {
        $assembleia = $this->carregarComPautasTravadas($tenant, $assembleiaId);
        foreach ($assembleia->getPautas() as $pauta) {
            $pauta->encerrarSePrazoVenceu($agora);
        }
        $assembleia->exigirHistoricoExcluivel();
        $selo = $this->selo->selar($assembleia, $this->participacoes->paraConferencia($assembleia));
        $fotos = self::chavesDasFotos($assembleia);
        $apagadas = $this->historico->apagar($assembleia);
        $this->historico->gravarEEsquecer();

        $casca = $this->assembleias->buscarDoEscritorio($assembleiaId, $tenant) ?? throw new AssembleiaNaoEncontradaException();
        $casca->excluirHistorico($porNome, $agora);
        $this->historico->registrarTrilha(self::trilha($tenant, $ator, $casca, $selo, $apagadas, \count($fotos)));

        return ['titulo' => $casca->getTitulo(), 'fotos' => $fotos];
    }

    /** Posse do escritório e as linhas das pautas travadas em id crescente (ordem fixa evita impasse), com os contadores relidos. */
    private function carregarComPautasTravadas(Tenant $tenant, int $assembleiaId): Assembleia
    {
        $assembleia = $this->assembleias->buscarDoEscritorio($assembleiaId, $tenant) ?? throw new AssembleiaNaoEncontradaException();
        $ids = array_map(static fn (PautaDaAssembleia $pauta): int => (int) $pauta->getId(), $assembleia->getPautas()->toArray());
        sort($ids);
        foreach ($ids as $id) {
            $pauta = $this->pautas->buscarTravadaDaAssembleia($id, $assembleia);
            if (null !== $pauta) {
                $this->pautas->relerContadores($pauta);
            }
        }

        return $assembleia;
    }

    /** @return list<ChaveDeArquivo> colhidas antes de apagar: depois do SQL a opção (dona da foto) some */
    private static function chavesDasFotos(Assembleia $assembleia): array
    {
        $fotos = [];
        foreach ($assembleia->getPautas() as $pauta) {
            $fotos = [...$fotos, ...FotosDasCandidaturas::chavesDaPauta($pauta)];
        }

        return $fotos;
    }

    /**
     * A trilha `voto_exclh`, no molde da {@see RegistrarAuditoriaDaRelacaoDeVotantesUseCase}: o selo, os totais por pauta
     * e as contagens apagadas. Nenhum dado de votante (identificação, nome, e-mail, telefone, CPF, código BJV).
     *
     * @param array{votos_nominais: int, participacoes: int, ocorrencias_da_votacao: int, ocorrencias_da_unidade: int, mensagens_da_mesa: int, opcoes: int, unidades: int} $apagadas
     */
    private static function trilha(Tenant $tenant, User $ator, Assembleia $casca, SeloDeIntegridade $selo, array $apagadas, int $fotos): AuditLog
    {
        return (new AuditLog())
            ->setAction(self::ACAO)
            ->setEntityClass(Assembleia::class)
            ->setEntityId((string) $casca->getId())
            ->setTenantId($tenant->getId())
            ->setActorUserId($ator->getId())
            ->setActorEmail($ator->getEmail())
            ->setChanges([
                'evento' => self::EVENTO,
                'assembleia_id' => $casca->getId(),
                'selo' => $selo->selo,
                'pautas' => $selo->pautas,
                'apagados' => [
                    'unidades' => $apagadas['unidades'],
                    'ocorrencias_da_unidade' => $apagadas['ocorrencias_da_unidade'],
                    'ocorrencias_da_votacao' => $apagadas['ocorrencias_da_votacao'],
                    'votos_nominais' => $apagadas['votos_nominais'],
                    'mensagens_da_mesa' => $apagadas['mensagens_da_mesa'],
                    'fotos' => $fotos,
                ],
            ]);
    }
}
