<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\AplicacaoDoFato;
use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\Enum\ViaDoResultado;
use App\MasterMed\Repository\MedContaRepository;
use App\MasterMed\Repository\MedOrdemRepository;

/**
 * `ordem.confirmada` e `ordem.recusada` (spec master-med 7.1): a resposta do Med a uma ordem do Master que chega como
 * fato. A ordem aberta (pendente ou entregue) passa a confirmada ou recusada; a expirada também (o Med é o dono da
 * verdade, o prazo daqui não desfaz o que ele executou); a confirmada ou recusada não muda; a que não existe aqui só
 * fica registrada no recibo. A confirmação também muda o patrocínio ou a recompensa da ordem, pelo ponto único
 * {@see ConfirmadorDaOrdemDoMed} (o mesmo da resposta da chamada na hora).
 */
final class AplicadorDoFatoDeOrdem
{
    public function __construct(
        private readonly MedOrdemRepository $ordens,
        private readonly MedContaRepository $contas,
        private readonly ConfirmadorDaOrdemDoMed $confirmador,
    ) {
    }

    public function aplicar(FatoDoMed $fato, \DateTimeImmutable $instanteDoFato): AplicacaoDoFato
    {
        $idDaConta = $fato->inteiroOuNulo('conta');
        $ordem = $this->ordens->porIdDaOrdem($fato->texto('ordem'));
        $conta = $idDaConta === null ? $ordem?->getConta() : ($this->contas->porIdNoMed(AplicadorDosFatosDoMed::PRODUTO, $idDaConta) ?? $ordem?->getConta());
        if ($ordem === null) {
            return AplicacaoDoFato::naoAplicado($conta, AplicacaoDoFato::ORDEM_DESCONHECIDA);
        }
        if ($idDaConta !== null && $ordem->getConta() !== null && $ordem->getConta()->getIdNoMed() !== $idDaConta) {
            // A resposta cita outra conta que não a da ordem: não muda a ordem; a conferência diária esclarece.
            return AplicacaoDoFato::naoAplicado($ordem->getConta(), AplicacaoDoFato::CONTA_DIVERGENTE);
        }
        $confirmada = $fato->tipo === 'ordem.confirmada';
        $respondida = $ordem->registrarResposta($confirmada, $instanteDoFato, $confirmada ? null : $fato->textoOuNulo('motivo'), ViaDoResultado::Fato);

        if ($respondida && $confirmada) {
            $this->confirmador->confirmada($ordem, $instanteDoFato);
        }

        return $respondida ? AplicacaoDoFato::aplicado($conta) : AplicacaoDoFato::naoAplicado($conta, AplicacaoDoFato::ORDEM_ENCERRADA);
    }
}
