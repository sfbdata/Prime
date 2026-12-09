<?php

declare(strict_types=1);

namespace App\Voto\DTO;

/**
 * Uma ficha do Documento de auditoria: quem votou (nome do responsável e identificação da unidade), a faixa horária do
 * voto (hora cheia, nunca o minuto) e o código do comprovante BJV. Nunca em quê.
 */
final readonly class VotanteNaAuditoria
{
    public function __construct(
        public string $nome,
        public string $identificacao,
        public \DateTimeImmutable $faixa,
        public string $comprovante,
    ) {
    }
}
