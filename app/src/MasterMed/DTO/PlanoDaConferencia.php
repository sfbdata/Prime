<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

use App\MasterMed\Entity\MedArtigo;
use App\MasterMed\Entity\MedChamado;
use App\MasterMed\Entity\MedConta;
use App\MasterMed\Entity\MedIndicacao;
use App\MasterMed\Entity\MedUsuario;

/**
 * O espelho carregado para a conferência diária e o que ela tiraria dele (spec master-med 7.2(a)), calculado antes de
 * mexer em qualquer coisa, para a trava das remoções decidir se a conferência segue.
 *
 * Trava: mais de max(3, 5% das contas do espelho) contas ou mais de max(10, 5% dos usuários, dos chamados, das
 * indicações ou dos artigos) registros desses a remover abandona a conferência inteira (um retrato vazio por defeito do
 * Med nunca esvazia o espelho). Os usuários, chamados, indicações e artigos das contas removidas saem por CASCADE e não
 * contam: quem os protege é a trava das contas.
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
     * @param array<int, MedChamado>    $chamadosNoEspelho idNoMed => chamado
     * @param array<int, MedIndicacao>  $indicacoesNoEspelho idNoMed => indicação
     * @param list<MedChamado>          $chamadosARemover
     * @param list<MedIndicacao>        $indicacoesARemover
     * @param array<int, MedArtigo>     $artigosNoEspelho  idNoMed => artigo
     * @param list<MedArtigo>           $artigosARemover
     */
    public function __construct(
        public readonly array $contasNoEspelho,
        public readonly array $usuariosNoEspelho,
        public readonly array $contasARemover,
        public readonly array $usuariosARemover,
        public readonly array $chamadosNoEspelho,
        public readonly array $indicacoesNoEspelho,
        public readonly array $chamadosARemover,
        public readonly array $indicacoesARemover,
        public readonly array $artigosNoEspelho,
        public readonly array $artigosARemover,
    ) {
    }

    public static function chaveDoUsuario(int $contaIdNoMed, int $idNoMed): string
    {
        return $contaIdNoMed . ':' . $idNoMed;
    }

    public function excedeATrava(): bool
    {
        return \count($this->contasARemover) > max(self::MINIMO_DE_CONTAS, self::FRACAO_MAXIMA * \count($this->contasNoEspelho))
            || \count($this->usuariosARemover) > max(self::MINIMO_DE_USUARIOS, self::FRACAO_MAXIMA * \count($this->usuariosNoEspelho))
            || \count($this->chamadosARemover) > max(self::MINIMO_DE_USUARIOS, self::FRACAO_MAXIMA * \count($this->chamadosNoEspelho))
            || \count($this->indicacoesARemover) > max(self::MINIMO_DE_USUARIOS, self::FRACAO_MAXIMA * \count($this->indicacoesNoEspelho))
            || \count($this->artigosARemover) > max(self::MINIMO_DE_USUARIOS, self::FRACAO_MAXIMA * \count($this->artigosNoEspelho));
    }
}
