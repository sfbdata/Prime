<?php

declare(strict_types=1);

namespace App\ServiceDesk\DTO;

/**
 * O estado inteiro da aba Service Desk do Financeiro do Master: as cinco chaves da cobrança, os serviços na ordem da
 * tela e a contagem de ofertados (o cartão "Serviços oferecidos"). É o corpo de toda resposta das rotas do painel.
 */
final readonly class PainelDoServiceDeskOutput
{
    /**
     * @param array<string, bool>              $chaves   cobrar, pedirAceite, cartao, pix, saldo
     * @param list<ServicoDoServiceDeskOutput> $servicos
     */
    public function __construct(
        public array $chaves,
        public array $servicos,
    ) {
    }

    public function ofertados(): int
    {
        return \count(array_filter($this->servicos, static fn (ServicoDoServiceDeskOutput $s): bool => $s->ofertado));
    }

    /** @return array{chaves: array<string, bool>, servicos: list<array<string, mixed>>, ofertados: int, total: int} */
    public function paraArray(): array
    {
        return [
            'chaves' => $this->chaves,
            'servicos' => array_map(static fn (ServicoDoServiceDeskOutput $s): array => $s->paraArray(), $this->servicos),
            'ofertados' => $this->ofertados(),
            'total' => \count($this->servicos),
        ];
    }
}
