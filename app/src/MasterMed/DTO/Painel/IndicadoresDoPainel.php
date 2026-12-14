<?php

declare(strict_types=1);

namespace App\MasterMed\DTO\Painel;

/** Os 8 indicadores da Visão geral (spec master-med seção 5), só números: o texto sai do Twig. */
final readonly class IndicadoresDoPainel
{
    public function __construct(
        public int $medicos,
        public int $ativas,
        public int $emTeste,
        public int $suspensas,
        public int $sitesPublicados,
        public int $secretarias,
        public int $crmsUnicos,
        public int $contasComSecundaria,
        public int $atendimentos,
        public int $documentos,
        public float $armazenamentoEmGb,
        /** Soma dos limites em GB quando todas as contas vivas têm limite; `null` = "sem limite definido". */
        public ?float $limiteEmGb,
        public int $receitaEmCentavos,
    ) {
    }
}
