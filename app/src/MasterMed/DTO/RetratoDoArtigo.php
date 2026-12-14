<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

use App\MasterMed\Enum\SituacaoDoArtigo;
use App\MasterMed\Service\InstanteDoMed;

/**
 * O retrato completo de um artigo do Med num fato `artigo.enviado` ou `artigo.atualizado`, ou num item da seção `artigos`
 * do retrato (spec master-med 8), já convertido para os tipos do espelho. Os únicos textos são o título e o autor; nunca o
 * texto do artigo.
 */
final class RetratoDoArtigo
{
    public function __construct(
        public readonly int $idNoMed,
        public readonly int $contaIdNoMed,
        public readonly string $titulo,
        public readonly string $autor,
        public readonly \DateTimeImmutable $data,
        public readonly ?string $resultadoDaConferencia,
        public readonly ?string $motivo,
        public readonly SituacaoDoArtigo $situacao,
    ) {
    }

    /** O fato já passou pela lista fechada: a opção e a data estão no formato. */
    public static function doFato(FatoDoMed $fato): self
    {
        return new self(
            $fato->inteiro('id'),
            $fato->inteiro('conta'),
            $fato->texto('titulo'),
            $fato->texto('autor'),
            InstanteDoMed::data($fato->texto('data')) ?? throw new \LogicException('Data fora do formato depois da lista fechada.'),
            $fato->textoOuNulo('resultadoDaConferencia'),
            $fato->textoOuNulo('motivo'),
            SituacaoDoArtigo::from($fato->texto('situacao')),
        );
    }
}
