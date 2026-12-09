<?php

declare(strict_types=1);

namespace App\Voto\DTO;

use App\Voto\Enum\CenarioDaAssembleia;

/**
 * O Documento de auditoria de uma pauta (desenho "18 - Voto - VS 09.12.26", "LISTA DE VOTANTES PARA AUDITORIA"), na
 * versão com os dados que o sistema tem: votantes, faixa horária e comprovante. Sem IP, aparelho, localização nem
 * imagens, que o Voto de condomínio não coleta.
 */
final readonly class DocumentoDeAuditoria
{
    /** @param list<VotanteNaAuditoria> $votantes em ordem alfabética do nome */
    public function __construct(
        public string $assembleia,
        public string $pauta,
        public string $entidade,
        public CenarioDaAssembleia $cenario,
        public int $aptos,
        public array $votantes,
        public string $codigo,
        public \DateTimeImmutable $emitidoEm,
        public string $emitidoPor,
    ) {
    }

    public function votaram(): int
    {
        return \count($this->votantes);
    }
}
