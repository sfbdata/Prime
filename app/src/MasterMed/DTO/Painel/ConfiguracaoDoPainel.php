<?php

declare(strict_types=1);

namespace App\MasterMed\DTO\Painel;

use App\MasterMed\DTO\ConfiguracaoDoMed;

/** O que a aba Configurações globais mostra: os valores vigentes (ou o padrão sugerido) e, se há linha salva, quando e por quem. */
final readonly class ConfiguracaoDoPainel
{
    public function __construct(
        public ConfiguracaoDoMed $valores,
        /** Verdadeiro quando existe um salvamento; falso mostra o padrão sugerido. */
        public bool $salva,
        public ?\DateTimeImmutable $salvaEm = null,
        public ?string $salvaPorNome = null,
    ) {
    }
}
