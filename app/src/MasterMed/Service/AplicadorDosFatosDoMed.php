<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\AplicacaoDoFato;
use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Repository\MedContaRepository;

/**
 * Leva um fato já conferido ao espelho, pela família do tipo (spec master-med 7.1). Os tipos ainda sem tabela
 * (chamado, orçamento, artigo, indicação e visitas do site, que entram com as abas P6 a P8) só passam pela lista
 * fechada e ficam no recibo com o motivo `sem_espelho`.
 */
final class AplicadorDosFatosDoMed
{
    /** O produto das contas do espelho (coluna `produto`). */
    public const PRODUTO = 'med';

    public function __construct(
        private readonly AplicadorDoFatoDeConta $deConta,
        private readonly AplicadorDoFatoDeUsuario $deUsuario,
        private readonly AplicadorDoFatoDeConsumo $deConsumo,
        private readonly AplicadorDoFatoDeOrdem $deOrdem,
        private readonly MedContaRepository $contas,
    ) {
    }

    public function aplicar(FatoDoMed $fato, \DateTimeImmutable $agora): AplicacaoDoFato
    {
        $instanteDoFato = InstanteDoMed::noFusoDoSistema($fato->aconteceuEm);

        return match ($fato->familia()) {
            'conta' => $this->deConta->aplicar($fato, $instanteDoFato, $agora),
            'usuario' => $this->deUsuario->aplicar($fato, $instanteDoFato, $agora),
            'consumo' => $this->deConsumo->aplicar($fato, $instanteDoFato, $agora),
            'ordem' => $this->deOrdem->aplicar($fato, $instanteDoFato),
            default => AplicacaoDoFato::naoAplicado($this->contaReferida($fato), AplicacaoDoFato::SEM_ESPELHO),
        };
    }

    /** A conta do campo `conta`, quando o tipo o tem e ela está no espelho. */
    private function contaReferida(FatoDoMed $fato): ?MedConta
    {
        $idDaConta = $fato->dados['conta'] ?? null;

        return \is_int($idDaConta) ? $this->contas->porIdNoMed(self::PRODUTO, $idDaConta) : null;
    }
}
