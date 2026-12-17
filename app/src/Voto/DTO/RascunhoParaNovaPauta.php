<?php

declare(strict_types=1);

namespace App\Voto\DTO;

use App\Voto\Enum\CenarioDaAssembleia;

/** Um rascunho na lista "Assembleia" da etapa 1: as pautas digitadas podem entrar nele em vez de abrir uma assembleia nova. */
final readonly class RascunhoParaNovaPauta
{
    public function __construct(
        public int $id,
        public string $titulo,
        public string $entidade,
        public CenarioDaAssembleia $cenario,
    ) {
    }
}
