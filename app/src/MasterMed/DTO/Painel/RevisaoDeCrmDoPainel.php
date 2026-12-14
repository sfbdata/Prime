<?php

declare(strict_types=1);

namespace App\MasterMed\DTO\Painel;

/** Uma linha da aba Revisão de CRM (uma por conta viva que tem inscrição). */
final readonly class RevisaoDeCrmDoPainel
{
    public function __construct(
        public int $idNoMed,
        public ?string $nome,
        public string $iniciais,
        public ?string $crmPrincipal,
        public ?string $crmSecundaria,
        public ?string $rqe,
        public ?string $especialidade,
        public bool $contaSuspensa,
        public bool $conferida,
        public bool $pendente,
    ) {
    }
}
