<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

use App\MasterMed\Entity\MedConferenciaDiaria;
use App\MasterMed\Entity\MedCorrecaoDaConferencia;
use App\MasterMed\Enum\SecaoDaConferencia;
use App\MasterMed\Enum\TipoDaCorrecao;

/**
 * As correções de uma conferência diária, juntadas enquanto o retrato é aplicado (spec master-med 7.2(a) e 9): qual
 * registro e qual campo diferia, nunca o valor antigo nem o novo. Quem persiste é o UseCase.
 */
final class CorrecoesDaConferencia
{
    /** @var list<MedCorrecaoDaConferencia> */
    private array $correcoes = [];

    public function __construct(
        private readonly MedConferenciaDiaria $conferencia,
        private readonly \DateTimeImmutable $agora,
    ) {
    }

    /**
     * Uma correção `Campo` por campo que diferia (o nome do campo do contrato, ex. `situacaoDaConta`).
     *
     * @param list<string> $campos
     */
    public function campos(SecaoDaConferencia $secao, int $idNoMed, int $contaIdNoMed, array $campos): void
    {
        foreach ($campos as $campo) {
            $this->anotar($secao, $idNoMed, $contaIdNoMed, TipoDaCorrecao::Campo, $campo);
        }
    }

    public function criado(SecaoDaConferencia $secao, int $idNoMed, int $contaIdNoMed): void
    {
        $this->anotar($secao, $idNoMed, $contaIdNoMed, TipoDaCorrecao::Criado, null);
    }

    public function removido(SecaoDaConferencia $secao, int $idNoMed, int $contaIdNoMed): void
    {
        $this->anotar($secao, $idNoMed, $contaIdNoMed, TipoDaCorrecao::Removido, null);
    }

    /** @return list<MedCorrecaoDaConferencia> */
    public function todas(): array
    {
        return $this->correcoes;
    }

    public function total(): int
    {
        return \count($this->correcoes);
    }

    private function anotar(SecaoDaConferencia $secao, int $idNoMed, int $contaIdNoMed, TipoDaCorrecao $tipo, ?string $campo): void
    {
        $this->correcoes[] = new MedCorrecaoDaConferencia($this->conferencia, $secao, $idNoMed, $tipo, $this->agora, $contaIdNoMed, $campo);
    }
}
