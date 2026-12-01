<?php

declare(strict_types=1);

namespace App\ServiceDesk\DTO;

use App\ServiceDesk\Entity\ServicoDoServiceDesk;

/** Uma linha da tabela "Serviços e valores" do Painel do Master. */
final readonly class ServicoDoServiceDeskOutput
{
    public function __construct(
        public int $id,
        public string $nome,
        public int $valorCentavos,
        public string $cobradoPor,
        public bool $ofertado,
    ) {
    }

    public static function daEntidade(ServicoDoServiceDesk $servico): self
    {
        return new self((int) $servico->getId(), $servico->getNome(), $servico->getValorCentavos(), $servico->getCobradoPor()->value, $servico->isOfertado());
    }

    /** @return array{id: int, nome: string, valorCentavos: int, cobradoPor: string, ofertado: bool} */
    public function paraArray(): array
    {
        return ['id' => $this->id, 'nome' => $this->nome, 'valorCentavos' => $this->valorCentavos, 'cobradoPor' => $this->cobradoPor, 'ofertado' => $this->ofertado];
    }
}
