<?php

declare(strict_types=1);

namespace App\ServiceDesk\DTO;

use App\Entity\Auth\User;
use App\ServiceDesk\Enum\CobradoPor;
use App\ServiceDesk\Exception\ServicoDoServiceDeskRecusado;

/**
 * Mudança parcial de um serviço (POST /master/service-desk/servicos/{id}): só o que veio no corpo muda. O valor chega em
 * centavos inteiros (o JS converte os reais do campo); texto, decimal ou negativo recusa.
 */
final readonly class AlterarServicoDoServiceDeskInput
{
    public function __construct(
        public ?User $ator,
        public int $id,
        public ?string $nome = null,
        public ?int $valorCentavos = null,
        public ?CobradoPor $cobradoPor = null,
        public ?bool $ofertado = null,
    ) {
    }

    /**
     * @param array<mixed> $corpo `{nome?, valorCentavos?, cobradoPor?, ofertado?}`
     *
     * @throws ServicoDoServiceDeskRecusado campo presente com tipo ou valor que não serve
     */
    public static function doJson(?User $ator, int $id, array $corpo): self
    {
        if (\array_key_exists('nome', $corpo) && !\is_string($corpo['nome'])) {
            throw new ServicoDoServiceDeskRecusado('nome_invalido');
        }
        if (\array_key_exists('valorCentavos', $corpo) && !\is_int($corpo['valorCentavos'])) {
            throw new ServicoDoServiceDeskRecusado('valor_invalido');
        }
        $cobradoPor = null;
        if (\array_key_exists('cobradoPor', $corpo)) {
            $cobradoPor = \is_string($corpo['cobradoPor']) ? CobradoPor::tryFrom($corpo['cobradoPor']) : null;
            $cobradoPor ?? throw new ServicoDoServiceDeskRecusado('cobrado_por_invalido');
        }
        if (\array_key_exists('ofertado', $corpo) && !\is_bool($corpo['ofertado'])) {
            throw new ServicoDoServiceDeskRecusado('oferta_invalida');
        }

        return new self($ator, $id, $corpo['nome'] ?? null, $corpo['valorCentavos'] ?? null, $cobradoPor, $corpo['ofertado'] ?? null);
    }
}
