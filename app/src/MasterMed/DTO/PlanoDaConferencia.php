<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedUsuario;

/**
 * O espelho carregado para a conferência diária e o que ela tiraria dele (spec master-med 7.2(a)), calculado antes de
 * mexer em qualquer coisa, para a trava das remoções decidir se a conferência segue.
 *
 * Trava: mais de max(3, 5% das contas do espelho) contas ou mais de max(10, 5% dos usuários) usuários a remover
 * abandona a conferência inteira (um retrato vazio por defeito do Med nunca esvazia o espelho). Os usuários das
 * contas removidas saem por CASCADE e não contam: quem os protege é a trava das contas.
 */
final class PlanoDaConferencia
{
    public const MINIMO_DE_CONTAS = 3;
    public const MINIMO_DE_USUARIOS = 10;
    public const FRACAO_MAXIMA = 0.05;

    /**
     * @param array<int, MedConta>      $contasNoEspelho   idNoMed => conta
     * @param array<string, MedUsuario> $usuariosNoEspelho "conta:id" => usuário
     * @param list<MedConta>            $contasARemover
     * @param list<MedUsuario>          $usuariosARemover
     */
    public function __construct(
        public readonly array $contasNoEspelho,
        public readonly array $usuariosNoEspelho,
        public readonly array $contasARemover,
        public readonly array $usuariosARemover,
    ) {
    }

    public static function chaveDoUsuario(int $contaIdNoMed, int $idNoMed): string
    {
        return $contaIdNoMed . ':' . $idNoMed;
    }

    public function excedeATrava(): bool
    {
        return \count($this->contasARemover) > max(self::MINIMO_DE_CONTAS, self::FRACAO_MAXIMA * \count($this->contasNoEspelho))
            || \count($this->usuariosARemover) > max(self::MINIMO_DE_USUARIOS, self::FRACAO_MAXIMA * \count($this->usuariosNoEspelho));
    }
}
