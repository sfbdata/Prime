<?php

declare(strict_types=1);

namespace App\MasterMed\DTO\Painel;

use App\MasterMed\Enum\OrigemDaVisita;

/** Uma linha da aba Métricas e cookies: a soma dos 30 dias de uma conta viva e não suspensa. Só números e a origem, nada do visitante. */
final readonly class MetricaDaContaDoPainel
{
    /**
     * @param list<OrigemDaVisita> $origens as duas maiores por visitas (a maior primeiro), vazia sem visita
     */
    public function __construct(
        public ?string $nome,
        public string $iniciais,
        public ?string $crm,
        public ?string $rqe,
        /** `false` quando a conta não teve nenhum fato de visitas nos 30 dias: a tela mostra "sem visita registrada". */
        public bool $temRegistro,
        public int $visitas,
        /** Contatos sobre visitas em %, uma casa; `null` com zero visita (a tela mostra "-", nunca "0%"). */
        public ?float $conversao,
        public array $origens,
    ) {
    }
}
