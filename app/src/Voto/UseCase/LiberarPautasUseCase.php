<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Tenant\Tenant;
use App\Voto\DTO\ResultadoDoLoteDePautas;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Service\LoteDePautas;

/**
 * A mesa libera várias pautas ao mesmo tempo (desenho 18 de 16/12, "Liberar pautas"): as marcadas abrem com a mesma
 * convocação, a mesma duração e a mesma hora. Cada uma abre pela regra de sempre ({@see AbrirPautaUseCase}).
 */
final class LiberarPautasUseCase
{
    public function __construct(
        private readonly AbrirPautaUseCase $abrir,
        private readonly LoteDePautas $lote,
    ) {
    }

    /** @param list<int> $pautaIds */
    public function executar(Tenant $tenant, int $assembleiaId, array $pautaIds, int $convocacao, ?int $minutos, string $nome, ?\DateTimeImmutable $agora = null): ResultadoDoLoteDePautas
    {
        if ([] === $pautaIds) {
            throw new OperacaoInvalidaNaAssembleiaException('Marque ao menos uma pauta para liberar.');
        }
        $agora ??= new \DateTimeImmutable();
        // Minutos fora do limite recusam o pedido uma vez só, antes da primeira pauta.
        AbrirPautaUseCase::prazo($minutos, $agora);

        return $this->lote->executar($tenant, $assembleiaId, $pautaIds, function (int $pautaId) use ($tenant, $assembleiaId, $convocacao, $minutos, $nome, $agora): void {
            $this->abrir->executar($tenant, $assembleiaId, $pautaId, $convocacao, $minutos, $nome, $agora);
        });
    }
}
