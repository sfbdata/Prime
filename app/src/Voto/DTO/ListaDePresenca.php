<?php

declare(strict_types=1);

namespace App\Voto\DTO;

use App\Voto\Enum\CenarioDaAssembleia;

/**
 * A lista de presença da assembleia, para compor os documentos de registro em cartório: quem esteve presente (usou a
 * cédula durante a assembleia ou votou), com espaço para assinar à mão. Nunca o voto nem a hora de ninguém.
 */
final readonly class ListaDePresenca
{
    /**
     * @param list<PresenteNaLista>  $presentes em ordem de unidade
     * @param list<PresencaPorPauta> $porPauta  "Votaram em cada pauta"; vazio sem presença registrada pela cédula
     */
    public function __construct(
        public string $assembleia,
        public string $entidade,
        public CenarioDaAssembleia $cenario,
        public string $rotuloUnidade,
        public bool $simulacao,
        /** Ainda há votação por abrir ou por encerrar: a lista pode crescer. */
        public bool $parcial,
        public bool $comCpf,
        /** A abertura da primeira votação. */
        public ?\DateTimeImmutable $inicio,
        public ?int $convocacao,
        /** O endereço da sala virtual, sem a senha; '' se a assembleia não tem. */
        public string $salaVirtual,
        public array $presentes,
        public \DateTimeImmutable $emitidaEm,
        public ValidacaoDaLista $validacao,
        public array $porPauta = [],
        /** Há presença registrada pela cédula: os textos falam em presença e votação, não só em votação. */
        public bool $comPresenca = false,
    ) {
    }
}
