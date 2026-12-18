<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

/**
 * Quem o alerta alcança (KPIs da aba Alerta e lista do F122). As regras são as da aba Envios (B14 e B15): fica de fora
 * só quem está bloqueado pelo escritório, pediu descadastramento ou não tem número; o consentimento não tira ninguém. O
 * que passa do limite de 24 horas também fica de fora, e a tela diz quantos (A7).
 *
 * `limite` nulo é "sem teto" (a Meta liberou ilimitado); `limiteDaMeta` falso quer dizer que a Meta ainda não informou e
 * vale o limite inicial de toda conta nova.
 */
final readonly class PublicoDoAlertaOutput
{
    public const BLOQUEADO = 'bloqueado';
    public const DESCADASTRADO = 'descadastrado';
    public const SEM_NUMERO = 'sem_numero';
    public const ACIMA_DO_LIMITE = 'acima_do_limite';

    /**
     * @param list<DestinatarioDoAlertaOutput> $elegiveis
     * @param array<string, int>               $fora      quantos ficaram de fora por motivo (as quatro chaves acima)
     */
    public function __construct(
        public array $elegiveis,
        public array $fora,
        public ?int $limite,
        public bool $limiteDaMeta,
    ) {
    }

    public function quantosElegiveis(): int
    {
        return \count($this->elegiveis);
    }

    public function quantosFora(): int
    {
        return array_sum($this->fora);
    }

    /** @return array{elegiveis: int, fora: int, foraPorMotivo: array<string, int>, limite: ?int, limiteDaMeta: bool} */
    public function resumoParaJson(): array
    {
        return [
            'elegiveis' => $this->quantosElegiveis(),
            'fora' => $this->quantosFora(),
            'foraPorMotivo' => $this->fora,
            'limite' => $this->limite,
            'limiteDaMeta' => $this->limiteDaMeta,
        ];
    }
}
