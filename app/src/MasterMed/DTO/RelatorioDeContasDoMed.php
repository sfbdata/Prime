<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

/** O que a página de impressão do Relatório mostra: quem gerou, quando (no fuso do sistema) e as contas vivas. */
final readonly class RelatorioDeContasDoMed
{
    /** @param list<ContaExportada> $contas */
    public function __construct(
        public string $geradoPor,
        public \DateTimeImmutable $geradoEm,
        public array $contas,
    ) {
    }
}
