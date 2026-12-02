<?php

declare(strict_types=1);

namespace App\Integracao\UseCase;

use App\Integracao\Entity\EventoDaIntegracaoFinblue;
use App\Integracao\Entity\IntegracaoFinblue;
use App\Integracao\Repository\IntegracaoFinblueRepository;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use Psr\Clock\ClockInterface;

/**
 * O FinBlue desfaz o vínculo do lado dele (`POST /api/finblue/desvincular`, contrato §4.1, item 3): o resumo do token
 * sai e o token morre na hora. A auditoria do escritório registra, sem pessoa ("Integração desvinculada pelo FinBlue"
 * no histórico do modal). Quem chama já autenticou o token: sem vínculo não chega aqui.
 */
final class DesvincularPeloFinblueUseCase
{
    public function __construct(
        private readonly IntegracaoFinblueRepository $repository,
        private readonly EscopoDeAuditoriaDePlataforma $escopoDeAuditoria,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function executar(IntegracaoFinblue $integracao): void
    {
        $integracao->desvincular(EventoDaIntegracaoFinblue::DesvinculadoPeloFinblue, $this->relogio->now());
        $this->escopoDeAuditoria->executarComoConta(
            (int) $integracao->getTenant()->getId(),
            fn () => $this->repository->salvar($integracao, flush: true),
        );
    }
}
