<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

use App\MasterMed\Entity\MedChamado;

/**
 * O que o Master pede ao Med sobre um chamado pela tela (spec master-med 7.3): lançar ou revisar o orçamento e concluir.
 * Cada ação é uma ordem da lista fechada; o espelho só muda quando o Med confirma.
 */
enum AcaoSobreOChamado: string
{
    case Orcar = 'orcar';
    case Concluir = 'concluir';

    /** Todos os tipos de ordem que esta tela manda. */
    public const TIPOS_DE_ORDEM = ['chamado.orcar', 'chamado.concluir'];

    public function tipoDaOrdem(): string
    {
        return 'chamado.' . $this->value;
    }

    /**
     * A ação cabe no chamado? Orçar: ajuste personalizado ainda não concluído e não aprovado (aprovar é do médico).
     * Concluir: qualquer chamado ainda não concluído.
     */
    public function cabeEm(MedChamado $chamado): bool
    {
        return match ($this) {
            self::Orcar => $chamado->aceitaOrcamento(),
            self::Concluir => $chamado->getSituacao() !== SituacaoDoChamado::Concluido,
        };
    }

    public static function doTipoDaOrdem(string $tipo): ?self
    {
        return str_starts_with($tipo, 'chamado.') ? self::tryFrom(substr($tipo, \strlen('chamado.'))) : null;
    }
}
