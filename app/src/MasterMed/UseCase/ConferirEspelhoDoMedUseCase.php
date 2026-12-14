<?php

declare(strict_types=1);

namespace App\MasterMed\UseCase;

use App\MasterMed\DTO\CorrecoesDaConferencia;
use App\MasterMed\DTO\PlanoDaConferencia;
use App\MasterMed\DTO\ResultadoDaConferencia;
use App\MasterMed\DTO\RetratoDoMed;
use App\MasterMed\Entity\MedConferenciaDiaria;
use App\MasterMed\Entity\MedIntegracao;
use App\MasterMed\Enum\EstadoDaConferencia;
use App\MasterMed\Enum\SentidoDaIntegracao;
use App\MasterMed\Exception\ConferenciaInterrompida;
use App\MasterMed\Repository\MedConferenciaDiariaRepository;
use App\MasterMed\Repository\MedIntegracaoRepository;
use App\MasterMed\Service\ConexaoComOMed;
use App\MasterMed\Service\ConferidorDeArtigosDoMed;
use App\MasterMed\Service\ConferidorDeChamadosDoMed;
use App\MasterMed\Service\ConferidorDeConsumoDoMed;
use App\MasterMed\Service\ConferidorDeContasDoMed;
use App\MasterMed\Service\ConferidorDeIndicacoesDoMed;
use App\MasterMed\Service\ConferidorDeUsuariosDoMed;
use App\MasterMed\Service\InstanteDoMed;
use App\MasterMed\Service\LeitorDoRetratoDoMed;
use App\MasterMed\Service\PlanejadorDaConferencia;
use App\MasterMed\Service\RegistroDeSegurancaDoMed;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;

/**
 * A conferência diária do espelho do Med pelo retrato (spec master-med 7.2(a) e 7.3).
 *
 * Quem dispara: a tarefa agendada `app:master-med:conferir`, uma vez por dia.
 * Objetivo: o espelho do painel do Master Med igual ao Med (o dono do dado): fato perdido no caminho, ordem cuja
 * confirmação não chegou e a primeira carga quando o Med for ligado.
 * Pré-condição: conexão configurada; sem ela, nada roda nem é gravado (só a retenção).
 * Fluxo: grava a conferência `rodando` (fica visível que rodou), lê o retrato INTEIRO já conferido pela lista fechada,
 * calcula as remoções e confere a trava, e só então aplica tudo numa transação única: contas, usuários, consumo,
 * chamados, indicações e artigos corrigidos a favor do Med, cada correção registrada (registro e campo, nunca valor); a
 * conferência termina `boa` e a ligação das ordens recebe a data e o total de correções. No fim, apaga as conferências com mais de 180 dias.
 * Alternativos: resposta fora do contrato, cursor repetido, teto ou remoções demais: `abandonada`, com registro de
 * segurança; Med fora do ar ou status diferente de 200: `falhou`. Nos dois, NADA do espelho muda e a última
 * conferência boa continua a anterior. Erro inesperado (banco, leitor, conferidor): a transação volta, a conferência
 * fica `falhou` com `erro_ao_aplicar` (sem o texto do erro) e o erro sobe, para o comando sair com falha.
 */
final class ConferirEspelhoDoMedUseCase
{
    public const DIAS_DE_RETENCAO = 180;

    public const ERRO_AO_APLICAR = 'erro_ao_aplicar';

    public const PROCESSO_INTERROMPIDO = 'processo_interrompido';

    /** Segundos depois do início em que uma conferência ainda `rodando` é dada como interrompida. */
    public const PRESA_DEPOIS_DE = 3600;

    public function __construct(
        private readonly ConexaoComOMed $conexao,
        private readonly LeitorDoRetratoDoMed $leitor,
        private readonly PlanejadorDaConferencia $planejador,
        private readonly ConferidorDeContasDoMed $contas,
        private readonly ConferidorDeUsuariosDoMed $usuarios,
        private readonly ConferidorDeConsumoDoMed $consumo,
        private readonly ConferidorDeChamadosDoMed $chamados,
        private readonly ConferidorDeIndicacoesDoMed $indicacoes,
        private readonly ConferidorDeArtigosDoMed $artigos,
        private readonly MedConferenciaDiariaRepository $conferencias,
        private readonly MedIntegracaoRepository $integracoes,
        private readonly RegistroDeSegurancaDoMed $registro,
        private readonly EscopoDeAuditoriaDePlataforma $escopoDePlataforma,
        private readonly EntityManagerInterface $em,
        private readonly ManagerRegistry $doctrine,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function executar(): ResultadoDaConferencia
    {
        if (!$this->conexao->configurada()) {
            return ResultadoDaConferencia::semConexao($this->apagarAntigas());
        }
        $conferencia = $this->iniciar();
        try {
            $retrato = $this->leitor->ler();
            $plano = $this->planejarDentroDaTrava($retrato);
            $this->escopoDePlataforma->executar(fn () => $this->em->wrapInTransaction(fn () => $this->aplicar($conferencia, $retrato, $plano)));
        } catch (ConferenciaInterrompida $interrupcao) {
            $this->interromper($conferencia, $interrupcao);
        } catch (\Throwable $erro) {
            $this->falharPorErroInesperado($conferencia->getId());

            throw $erro;
        }

        return ResultadoDaConferencia::da($conferencia, $this->apagarAntigas());
    }

    private function iniciar(): MedConferenciaDiaria
    {
        $agora = $this->agora();
        $conferencia = new MedConferenciaDiaria($agora->setTime(0, 0), $agora);
        $this->gravar(function () use ($conferencia, $agora): void {
            $this->encerrarAsInterrompidas($agora);
            $this->em->persist($conferencia);
        });

        return $conferencia;
    }

    /**
     * Conferência ainda `rodando` há mais de uma hora não está rodando: o processo caiu antes de encerrá-la (a leitura
     * tem prazo de 10 minutos). Vira `falhou` com `processo_interrompido`, para o Master não a ver rodando para sempre.
     */
    private function encerrarAsInterrompidas(\DateTimeImmutable $agora): void
    {
        foreach ($this->conferencias->rodandoIniciadasAntesDe($agora->modify('-' . self::PRESA_DEPOIS_DE . ' seconds')) as $presa) {
            $presa->falhar(self::PROCESSO_INTERROMPIDO, $agora);
        }
    }

    /** As remoções calculadas antes de mexer em qualquer coisa: acima da trava, abandona. */
    private function planejarDentroDaTrava(RetratoDoMed $retrato): PlanoDaConferencia
    {
        $plano = $this->planejador->planejar($retrato);
        if ($plano->excedeATrava()) {
            throw ConferenciaInterrompida::remocoesDemais(
                \count($plano->contasARemover),
                \count($plano->contasNoEspelho),
                \count($plano->usuariosARemover),
                \count($plano->usuariosNoEspelho),
                \count($plano->chamadosARemover),
                \count($plano->chamadosNoEspelho),
                \count($plano->indicacoesARemover),
                \count($plano->indicacoesNoEspelho),
                \count($plano->artigosARemover),
                \count($plano->artigosNoEspelho),
            );
        }

        return $plano;
    }

    /** Dentro da transação única: o espelho corrigido, as correções, a conferência boa e a ligação das ordens. */
    private function aplicar(MedConferenciaDiaria $conferencia, RetratoDoMed $retrato, PlanoDaConferencia $plano): void
    {
        $agora = $this->agora();
        $correcoes = new CorrecoesDaConferencia($conferencia, $agora);
        $contas = $this->contas->aplicar($retrato, $plano, $correcoes, $agora);
        $this->usuarios->aplicar($retrato, $plano, $contas, $correcoes, $agora);
        $this->consumo->aplicar($retrato, $contas, $correcoes, $agora);
        $this->chamados->aplicar($retrato, $plano, $contas, $correcoes, $agora);
        $this->indicacoes->aplicar($retrato, $plano, $contas, $correcoes, $agora);
        $this->artigos->aplicar($retrato, $plano, $contas, $correcoes, $agora);
        foreach ($correcoes->todas() as $correcao) {
            $this->em->persist($correcao);
        }
        $conferencia->terminarBoa($agora, $retrato->secoesLidas(), $retrato->itensLidos, $correcoes->total());
        $this->integracaoDasOrdens($agora)->registrarConferencia($agora, $correcoes->total());
    }

    /** A ligação desta chave no sentido das ordens (o retrato é assinado com ela): criada se ainda não existe. */
    private function integracaoDasOrdens(\DateTimeImmutable $agora): MedIntegracao
    {
        $idDaChave = mb_substr($this->conexao->idDaChave(), 0, 40);
        $integracao = $this->integracoes->daChaveENoSentido($idDaChave, SentidoDaIntegracao::Ordens);
        if ($integracao === null) {
            $integracao = new MedIntegracao($idDaChave, SentidoDaIntegracao::Ordens, $agora, $agora);
            $this->em->persist($integracao);
        }

        return $integracao;
    }

    private function interromper(MedConferenciaDiaria $conferencia, ConferenciaInterrompida $interrupcao): void
    {
        $agora = $this->agora();
        if ($interrupcao->abandonada) {
            $this->registro->conferenciaAbandonada($interrupcao->motivo, $interrupcao->numeros);
            $conferencia->abandonar($interrupcao->motivo, $agora);
        } else {
            if ($interrupcao->status === 401) {
                $this->registro->conferenciaRecusadaPeloMed(401);
            }
            $conferencia->falhar($interrupcao->motivo, $agora);
        }
        $this->gravar(static fn () => null);
    }

    /**
     * Marca `falhou` com `erro_ao_aplicar`, reabrindo o EntityManager quando o erro o fechou (a transação já voltou) ou
     * limpando o que ficou na memória, e recarrega a conferência pelo id. Nunca guarda o texto do erro.
     */
    private function falharPorErroInesperado(?int $id): void
    {
        if ($this->em->isOpen()) {
            $this->em->clear();
        } else {
            $this->doctrine->resetManager();
        }
        $conferencia = $id === null ? null : $this->conferencias->find($id);
        if ($conferencia === null || $conferencia->getEstado() !== EstadoDaConferencia::Rodando) {
            return;
        }
        $conferencia->falhar(self::ERRO_AO_APLICAR, $this->agora());
        $this->gravar(static fn () => null);
    }

    /** Retenção de 180 dias: as correções vão junto (CASCADE). */
    private function apagarAntigas(): int
    {
        $hoje = $this->agora()->setTime(0, 0);

        return $this->escopoDePlataforma->executar(fn (): int => $this->conferencias->apagarAnterioresA($hoje->modify(\sprintf('-%d days', self::DIAS_DE_RETENCAO))));
    }

    /** Grava no escopo de plataforma: o que mudar vira registro da auditoria sem escritório. */
    private function gravar(callable $mudanca): void
    {
        $this->escopoDePlataforma->executar(function () use ($mudanca): void {
            $mudanca();
            $this->em->flush();
        });
    }

    private function agora(): \DateTimeImmutable
    {
        return InstanteDoMed::noFusoDoSistema($this->relogio->now());
    }
}
