<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

use App\MasterMed\Enum\ModalidadeDoAtendimento;
use App\MasterMed\Enum\SituacaoDaAgenda;
use App\MasterMed\Enum\SituacaoDaConta;
use App\MasterMed\Enum\SituacaoDoSite;
use App\MasterMed\Service\InstanteDoMed;

/**
 * O retrato completo de uma conta do Med num fato `conta.criada` ou `conta.atualizada` (spec master-med 8), já com
 * os tipos do espelho. Cada fato traz o registro inteiro, nunca a diferença.
 */
final class RetratoDaConta
{
    /** @param list<string> $motivosDoSite */
    public function __construct(
        public readonly int $idNoMed,
        public readonly string $nomeDoMedico,
        public readonly ?string $especialidade,
        public readonly ?string $cidade,
        public readonly ?string $uf,
        public readonly ?ModalidadeDoAtendimento $modalidade,
        public readonly ?SituacaoDaAgenda $agenda,
        public readonly ?string $enderecoDoSite,
        public readonly SituacaoDoSite $situacaoDoSite,
        public readonly array $motivosDoSite,
        public readonly SituacaoDaConta $situacao,
        public readonly ?int $questionario,
        public readonly \DateTimeImmutable $criadaEm,
        public readonly ?\DateTimeImmutable $ultimoAcessoEm,
    ) {
    }

    /** Monta o retrato a partir de um fato que já passou pela lista fechada. */
    public static function doFato(FatoDoMed $fato): self
    {
        $modalidade = $fato->textoOuNulo('modalidade');
        $agenda = $fato->textoOuNulo('agenda');
        $ultimoAcesso = $fato->textoOuNulo('ultimoAcesso');
        $motivos = $fato->dados['motivosDoSite'];
        \assert(\is_array($motivos));

        return new self(
            $fato->inteiro('id'),
            $fato->texto('nomeDoMedico'),
            $fato->textoOuNulo('especialidade'),
            $fato->textoOuNulo('cidade'),
            $fato->textoOuNulo('uf'),
            $modalidade === null ? null : ModalidadeDoAtendimento::from($modalidade),
            $agenda === null ? null : SituacaoDaAgenda::from($agenda),
            $fato->textoOuNulo('enderecoDoSite'),
            SituacaoDoSite::from($fato->texto('situacaoDoSite')),
            array_values(array_map('strval', $motivos)),
            SituacaoDaConta::from($fato->texto('situacaoDaConta')),
            $fato->inteiroOuNulo('questionario'),
            self::data($fato->texto('criadaEm')),
            $ultimoAcesso === null ? null : self::data($ultimoAcesso),
        );
    }

    private static function data(string $texto): \DateTimeImmutable
    {
        return InstanteDoMed::data($texto) ?? throw new \LogicException('Data fora do formato depois da lista fechada.');
    }
}
