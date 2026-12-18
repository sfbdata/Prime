<?php

declare(strict_types=1);

namespace App\Whatsapp\DTO;

/**
 * Quem o alerta alcança (KPIs da aba Alerta e lista do F122): todos os contatos do WhatsApp do escritório (as conversas
 * da central, não só o cadastro de Cliente). Fica de fora só quem está bloqueado pelo escritório ou pediu
 * descadastramento, porque é envio em massa (B15); o consentimento não tira ninguém (B14). Contato sem telefone recebe
 * pelo identificador da Meta (BSUID). O que passa do limite de 24 horas também fica de fora, e a tela diz quantos (A7).
 *
 * `limite` nulo é "sem teto" (a Meta liberou ilimitado); `limiteDaMeta` falso quer dizer que a Meta ainda não informou e
 * vale o limite inicial de toda conta nova.
 */
final readonly class PublicoDoAlertaOutput
{
    public const BLOQUEADO = 'bloqueado';
    public const DESCADASTRADO = 'descadastrado';
    public const ACIMA_DO_LIMITE = 'acima_do_limite';

    /**
     * @param list<DestinatarioDoAlertaOutput> $elegiveis
     * @param array<string, int>               $fora      quantos ficaram de fora por motivo (as três chaves acima)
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
