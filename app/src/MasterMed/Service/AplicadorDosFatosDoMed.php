<?php

declare(strict_types=1);

namespace App\MasterMed\Service;

use App\MasterMed\DTO\AplicacaoDoFato;
use App\MasterMed\DTO\FatoDoMed;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Repository\MedContaRepository;

/**
 * Leva um fato já conferido ao espelho, pela família do tipo (spec master-med 7.1). Os tipos ainda sem tabela só passam
 * pela lista fechada e ficam no recibo com o motivo `sem_espelho`. Da família `site` só `site.visitas_do_dia` tem espelho
 * (P7b).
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
        private readonly AplicadorDoFatoDeVisitas $deVisitas,
        private readonly AplicadorDoFatoDeChamado $deChamado,
        private readonly AplicadorDoFatoDeIndicacao $deIndicacao,
        private readonly AplicadorDoFatoDeArtigo $deArtigo,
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
            'chamado', 'orcamento' => $this->deChamado->aplicar($fato, $instanteDoFato, $agora),
            'indicacao' => $this->deIndicacao->aplicar($fato, $instanteDoFato, $agora),
            'artigo' => $this->deArtigo->aplicar($fato, $instanteDoFato, $agora),
            'site' => $fato->tipo === 'site.visitas_do_dia'
                ? $this->deVisitas->aplicar($fato, $instanteDoFato, $agora)
                : AplicacaoDoFato::naoAplicado($this->contaReferida($fato), AplicacaoDoFato::SEM_ESPELHO),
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
