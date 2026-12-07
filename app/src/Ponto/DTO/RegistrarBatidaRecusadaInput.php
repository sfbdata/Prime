<?php

declare(strict_types=1);

namespace App\Ponto\DTO;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Ponto\Enum\MotivoDaRecusaDeGps;

/**
 * A batida recusada por GPS que o `POST /ponto/batida` manda gravar (spec `ponto-recusas-de-gps.md`): a pessoa e o
 * escritório da sessão, a chegada do pedido ao servidor, o motivo e a precisão que o pedido trouxe (nula quando não
 * veio um número).
 */
final class RegistrarBatidaRecusadaInput
{
    public function __construct(
        public readonly User $pessoa,
        public readonly Tenant $escritorio,
        public readonly \DateTimeImmutable $ocorridaEm,
        public readonly MotivoDaRecusaDeGps $motivo,
        public readonly ?float $precisaoGps,
    ) {
    }

    /** A partir do pedido: a precisão vem como o JSON a trouxe (número, texto, nulo ou outra coisa). */
    public static function doPedido(User $pessoa, Tenant $escritorio, \DateTimeImmutable $chegada, MotivoDaRecusaDeGps $motivo, mixed $precisaoEnviada): self
    {
        return new self($pessoa, $escritorio, $chegada, $motivo, is_numeric($precisaoEnviada) ? (float) $precisaoEnviada : null);
    }
}
