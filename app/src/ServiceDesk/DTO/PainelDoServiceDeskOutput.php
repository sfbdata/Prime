<?php

declare(strict_types=1);

namespace App\ServiceDesk\DTO;

/**
 * O estado inteiro da aba Service Desk do Financeiro do Master: as cinco chaves da cobrança, os serviços na ordem da
 * tela, a contagem de ofertados e os números reais dos atendimentos cobrados (KPIs e lista). É o corpo de toda resposta das rotas do painel.
 */
final readonly class PainelDoServiceDeskOutput
{
    /**
     * @param array<string, bool>              $chaves   cobrar, pedirAceite, cartao, pix, saldo
     * @param list<ServicoDoServiceDeskOutput> $servicos
     * @param list<AtendimentoCobradoOutput>   $atendimentos os mais recentes, o mais recente primeiro
     */
    public function __construct(
        public array $chaves,
        public array $servicos,
        public int $faturadoCentavos = 0,
        public int $pagosNoMes = 0,
        public int $aReceberCentavos = 0,
        public int $aguardando = 0,
        public array $atendimentos = [],
    ) {
    }

    /** O faturado do mês dividido pelos atendimentos pagos do mês, em centavos (0 sem nenhum). */
    public function valorMedioCentavos(): int
    {
        return $this->pagosNoMes > 0 ? (int) round($this->faturadoCentavos / $this->pagosNoMes) : 0;
    }

    public function ofertados(): int
    {
        return \count(array_filter($this->servicos, static fn (ServicoDoServiceDeskOutput $s): bool => $s->ofertado));
    }

    /** @return array<string, mixed> */
    public function paraArray(): array
    {
        return [
            'chaves' => $this->chaves,
            'servicos' => array_map(static fn (ServicoDoServiceDeskOutput $s): array => $s->paraArray(), $this->servicos),
            'ofertados' => $this->ofertados(),
            'total' => \count($this->servicos),
            'faturadoCentavos' => $this->faturadoCentavos,
            'pagosNoMes' => $this->pagosNoMes,
            'valorMedioCentavos' => $this->valorMedioCentavos(),
            'aReceberCentavos' => $this->aReceberCentavos,
            'aguardando' => $this->aguardando,
            'atendimentos' => array_map(static fn (AtendimentoCobradoOutput $a): array => $a->paraArray(), $this->atendimentos),
        ];
    }
}
