<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Tenant\Tenant;
use App\Voto\DTO\ResultadoDoLoteDePautas;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Service\LoteDePautas;

/**
 * A mesa encerra de uma vez as pautas abertas (desenho 18 de 16/12, "Encerrar as N pautas abertas"). Recebe as que a
 * mesa viu na confirmação: a pauta aberta por outra pessoa depois disso continua aberta. Cada uma encerra pela regra de
 * sempre ({@see EncerrarPautaUseCase}), com a mesma hora.
 */
final class EncerrarPautasUseCase
{
    public function __construct(
        private readonly EncerrarPautaUseCase $encerrar,
        private readonly LoteDePautas $lote,
    ) {
    }

    /** @param list<int> $pautaIds */
    public function executar(Tenant $tenant, int $assembleiaId, array $pautaIds, string $nome, string $motivo, ?\DateTimeImmutable $agora = null): ResultadoDoLoteDePautas
    {
        if ([] === $pautaIds) {
            throw new OperacaoInvalidaNaAssembleiaException('Nenhuma pauta aberta.');
        }
        $agora ??= new \DateTimeImmutable();

        return $this->lote->executar($tenant, $assembleiaId, $pautaIds, function (int $pautaId) use ($tenant, $assembleiaId, $nome, $motivo, $agora): void {
            $this->encerrar->executar($tenant, $assembleiaId, $pautaId, $nome, $motivo, $agora);
        });
    }
}
