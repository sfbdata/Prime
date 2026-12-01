<?php

declare(strict_types=1);

namespace App\Indicacao\Service;

use App\Indicacao\DTO\ConviteDeAmigoOutput;
use App\Indicacao\Entity\Indicacao;
use App\Indicacao\Repository\IndicacaoRepository;
use Psr\Clock\ClockInterface;

/** A situação de agora de um convite da lista (Enviado, Aceito, Expirado, Cancelado), para quem vai mexer nele. */
final class SituacaoDoConvite
{
    public function __construct(
        private readonly IndicacaoRepository $indicacoes,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function de(Indicacao $convite): string
    {
        return ConviteDeAmigoOutput::situacao(
            $convite->getCanceladaEm() !== null,
            $this->indicacoes->conviteAceito((int) $convite->getId()),
            $convite->expiraEm(),
            $this->relogio->now(),
        );
    }
}
