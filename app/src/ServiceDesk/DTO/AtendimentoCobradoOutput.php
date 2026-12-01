<?php

declare(strict_types=1);

namespace App\ServiceDesk\DTO;

/**
 * Uma linha de "Atendimentos cobrados" no Painel do Master. `data` é o dia no fuso de São Paulo (AAAA-MM-DD);
 * `servico` nulo é a recarga de saldo (o texto sai do catálogo); `forma` é saldo, pix ou cartao; `situacao` é
 * pago, aguardando ou estornado.
 */
final readonly class AtendimentoCobradoOutput
{
    public function __construct(
        public int $id,
        public string $data,
        public string $conta,
        public ?string $servico,
        public string $forma,
        public int $valorCentavos,
        public string $situacao,
    ) {
    }

    /** @return array{id: int, data: string, conta: string, servico: ?string, forma: string, valorCentavos: int, situacao: string} */
    public function paraArray(): array
    {
        return ['id' => $this->id, 'data' => $this->data, 'conta' => $this->conta, 'servico' => $this->servico, 'forma' => $this->forma, 'valorCentavos' => $this->valorCentavos, 'situacao' => $this->situacao];
    }
}
