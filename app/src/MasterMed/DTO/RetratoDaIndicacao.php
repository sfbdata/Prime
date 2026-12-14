<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

use App\MasterMed\Enum\SituacaoDaIndicacao;
use App\MasterMed\Service\InstanteDoMed;

/**
 * O retrato completo de uma indicação do Med num fato `indicacao.criada` ou `indicacao.atualizada`, ou num item da seção
 * `indicacoes` do retrato (spec master-med 8). O único texto é o nome do indicado; nunca o e-mail do convite.
 */
final class RetratoDaIndicacao
{
    public function __construct(
        public readonly int $idNoMed,
        public readonly int $contaIdNoMed,
        public readonly string $nomeDoIndicado,
        public readonly \DateTimeImmutable $data,
        public readonly SituacaoDaIndicacao $situacao,
    ) {
    }

    /** O fato já passou pela lista fechada: a opção e a data estão no formato. */
    public static function doFato(FatoDoMed $fato): self
    {
        return new self(
            $fato->inteiro('id'),
            $fato->inteiro('conta'),
            $fato->texto('nomeDoIndicado'),
            InstanteDoMed::data($fato->texto('data')) ?? throw new \LogicException('Data fora do formato depois da lista fechada.'),
            SituacaoDaIndicacao::from($fato->texto('situacao')),
        );
    }
}
