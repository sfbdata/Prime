<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/** Situação do chamado no Med (spec master-med 4, regra 11). Guardado como texto (sem ENUM do Postgres). */
enum SituacaoDoChamado: string
{
    case EmAnalise = 'em_analise';
    case Respondido = 'respondido';
    case AguardandoOrcamento = 'aguardando_orcamento';
    case OrcamentoEnviado = 'orcamento_enviado';
    case Concluido = 'concluido';

    /** O chamado ainda espera o orçamento ou a resposta do médico a ele (alerta A4 da Visão geral). */
    public function pedeAtencaoDoMaster(): bool
    {
        return $this === self::AguardandoOrcamento || $this === self::OrcamentoEnviado;
    }
}
