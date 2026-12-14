<?php

declare(strict_types=1);

namespace App\MasterMed\UseCase;

use App\MasterMed\DTO\ConferenciaDeCrmInput;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedInscricao;
use App\MasterMed\Enum\SituacaoDaConta;
use App\MasterMed\Enum\TipoDaInscricao;
use App\MasterMed\Exception\ConferenciaDeCrmRecusada;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Repository\MedInscricaoRepository;
use App\MasterMed\Service\AplicadorDosFatosDoMed;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

/**
 * O Master marca o CRM de uma conta como conferido na aba Revisão de CRM (spec master-med 4, regra 16; desenho 21,
 * L641-646). Grava só no BlueJus (R11, 11/12): o Med ainda não tem tipo de ordem para isto.
 *
 * Quem dispara: o Master do BlueJus ou o Master Med, pelo POST da tela. Objetivo: registrar quem conferiu e quando,
 * na inscrição principal e nas secundárias da conta, com o ato na auditoria como "Plataforma (sem conta)".
 * Pré-condições: conta viva e não suspensa, com inscrição principal ainda não conferida; sem RQE, o Master confirmou
 * na janela (`confirmadoSemRqe`).
 * Fluxos alternativos: cada pré-condição falsa é {@see ConferenciaDeCrmRecusada} e nada é gravado.
 * Pós-condições: `conferidaEm` e `conferidaPor` nas inscrições da conta; o selo da linha passa a "Conferido".
 */
final class MarcarCrmConferidoUseCase
{
    public const TRAVA = 'master-med-crm-';
    public const VIDA_DA_TRAVA = 30.0;

    public function __construct(
        private readonly MedContaRepository $contas,
        private readonly MedInscricaoRepository $inscricoes,
        private readonly EscopoDeAuditoriaDePlataforma $escopoDePlataforma,
        private readonly EntityManagerInterface $em,
        #[Autowire(service: 'lock.med_ordens.factory')]
        private readonly LockFactory $travas,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function executar(ConferenciaDeCrmInput $input): void
    {
        // Dois cliques juntos: o segundo espera e lê a conferência do primeiro (já conferida), sem trocar quem conferiu.
        $trava = $this->travas->createLock(self::TRAVA . $input->idNoMed, self::VIDA_DA_TRAVA);
        $trava->acquire(true);
        try {
            $this->conferir($input);
        } finally {
            $trava->release();
        }
    }

    private function conferir(ConferenciaDeCrmInput $input): void
    {
        $conta = $this->contaViva($input->idNoMed);
        $inscricoes = $this->inscricoes->daConta($conta);
        $principal = $this->principalNaoConferida($inscricoes);
        $this->exigirConfirmacaoSeSemRqe($principal, $input);
        $agora = \DateTimeImmutable::createFromInterface($this->relogio->now());
        $this->escopoDePlataforma->executar(function () use ($inscricoes, $input, $agora): void {
            foreach ($inscricoes as $inscricao) {
                $inscricao->conferir($input->conferidaPor, $agora);
            }
            $this->em->flush();
        });
    }

    private function contaViva(int $idNoMed): MedConta
    {
        $conta = $this->contas->porIdNoMed(AplicadorDosFatosDoMed::PRODUTO, $idNoMed);
        if ($conta === null || !\in_array($conta->getSituacao()->value, MedContaRepository::SITUACOES_VIVAS, true)) {
            throw new ConferenciaDeCrmRecusada(ConferenciaDeCrmRecusada::CONTA_DESCONHECIDA);
        }
        if ($conta->getSituacao() === SituacaoDaConta::Suspensa) {
            throw new ConferenciaDeCrmRecusada(ConferenciaDeCrmRecusada::CONTA_SUSPENSA);
        }

        return $conta;
    }

    /** @param list<MedInscricao> $inscricoes */
    private function principalNaoConferida(array $inscricoes): MedInscricao
    {
        foreach ($inscricoes as $inscricao) {
            if ($inscricao->getTipo() !== TipoDaInscricao::Principal) {
                continue;
            }
            if ($inscricao->getConferidaEm() !== null) {
                throw new ConferenciaDeCrmRecusada(ConferenciaDeCrmRecusada::JA_CONFERIDA);
            }

            return $inscricao;
        }

        throw new ConferenciaDeCrmRecusada(ConferenciaDeCrmRecusada::SEM_INSCRICAO);
    }

    private function exigirConfirmacaoSeSemRqe(MedInscricao $principal, ConferenciaDeCrmInput $input): void
    {
        $rqe = $principal->getRqe();
        if (($rqe === null || trim($rqe) === '') && !$input->confirmadoSemRqe) {
            throw new ConferenciaDeCrmRecusada(ConferenciaDeCrmRecusada::SEM_RQE_SEM_CONFIRMACAO);
        }
    }
}
