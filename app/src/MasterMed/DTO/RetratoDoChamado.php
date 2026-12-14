<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

use App\MasterMed\Enum\SituacaoDoChamado;
use App\MasterMed\Enum\TipoDoChamado;
use App\MasterMed\Service\InstanteDoMed;

/**
 * O retrato completo de um chamado do Med num fato `chamado.aberto` ou `chamado.atualizado`, ou num item da seção
 * `chamados` do retrato (spec master-med 8), já convertido para os tipos do espelho. Só traz o que a lista fechada
 * aceita: o assunto é o único texto, nunca o corpo nem a resposta.
 */
final class RetratoDoChamado
{
    public function __construct(
        public readonly int $idNoMed,
        public readonly int $contaIdNoMed,
        public readonly TipoDoChamado $tipo,
        public readonly string $assunto,
        public readonly \DateTimeImmutable $abertoEm,
        public readonly SituacaoDoChamado $situacao,
        public readonly ?int $minutos,
        public readonly ?int $valorDaHoraCentavos,
        public readonly ?\DateTimeImmutable $aprovadoEm,
    ) {
    }

    /** O fato já passou pela lista fechada: as opções e os instantes estão no formato. */
    public static function doFato(FatoDoMed $fato): self
    {
        $aprovadoEm = $fato->textoOuNulo('aprovadoEm');

        return new self(
            $fato->inteiro('id'),
            $fato->inteiro('conta'),
            TipoDoChamado::from($fato->texto('tipo')),
            $fato->texto('assunto'),
            self::instante($fato->texto('abertoEm')),
            SituacaoDoChamado::from($fato->texto('situacao')),
            $fato->inteiroOuNulo('minutos'),
            $fato->inteiroOuNulo('valorDaHoraCentavos'),
            $aprovadoEm === null ? null : self::instante($aprovadoEm),
        );
    }

    /** O instante do contrato (UTC) no fuso do sistema, como as colunas `datetime_immutable` são gravadas e lidas. */
    private static function instante(string $texto): \DateTimeImmutable
    {
        $instante = InstanteDoMed::instante($texto) ?? throw new \LogicException('Instante fora do formato depois da lista fechada.');

        return InstanteDoMed::noFusoDoSistema($instante);
    }
}
