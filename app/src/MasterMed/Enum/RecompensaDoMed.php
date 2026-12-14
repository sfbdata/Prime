<?php

declare(strict_types=1);

namespace App\MasterMed\Enum;

/**
 * O catálogo fixo das recompensas de indicação (spec master-med 4 regra 12; desenho 21, V.recomp): a concessão é
 * automática quando a conta atinge a quantidade de indicações que viraram conta. O valor é o código da ordem
 * `recompensa.conceder` (seção 7.3). Guardado como texto.
 */
enum RecompensaDoMed: string
{
    case DestaqueNaVitrine = 'destaque_na_vitrine';
    case FilaPrioritaria = 'fila_prioritaria';
    case IdentidadeVisualRevisada = 'identidade_visual_revisada';

    /** Quantas ordens pedidas, no máximo, até desistir de pedir de novo a ordem que o Med não respondeu. */
    public const MAXIMO_DE_PEDIDOS = 5;

    /** Quantas indicações em `conta_criada` a conta precisa ter para ganhar a recompensa. */
    public function indicacoesNecessarias(): int
    {
        return match ($this) {
            self::DestaqueNaVitrine => 1,
            self::FilaPrioritaria => 3,
            self::IdentidadeVisualRevisada => 5,
        };
    }

    /** A recompensa da n-ésima indicação convertida da conta (1, 3 ou 5); nula nas outras posições. */
    public static function daPosicao(int $posicao): ?self
    {
        foreach (self::cases() as $recompensa) {
            if ($recompensa->indicacoesNecessarias() === $posicao) {
                return $recompensa;
            }
        }

        return null;
    }
}
