<?php

declare(strict_types=1);

namespace App\Voto\DTO;

use App\Voto\Enum\OrdemDasCandidaturas;
use App\Voto\Enum\PesoDoVoto;
use App\Voto\Enum\SigiloDoVoto;

/**
 * Etapa "Regras e prazo" do assistente (desenho 18, edP2): o peso do voto da assembleia e as regras que valem para todas as
 * pautas. Campo nulo = "como está em cada pauta": quem ajustou uma pauta no passo Cargos não perde o ajuste. `programada`
 * falso = conduzida pela mesa (sem horário).
 */
final readonly class RegrasDaAssembleiaInput
{
    /** @param list<string>|null $grupos vazia = todos os grupos */
    public function __construct(
        public PesoDoVoto $peso,
        public ?SigiloDoVoto $sigilo = null,
        public ?bool $programada = null,
        public ?\DateTimeImmutable $abreEm = null,
        public ?\DateTimeImmutable $encerraEm = null,
        public ?array $grupos = null,
        public ?OrdemDasCandidaturas $ordem = null,
    ) {
    }
}
