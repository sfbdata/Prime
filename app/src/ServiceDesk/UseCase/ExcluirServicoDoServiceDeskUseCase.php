<?php

declare(strict_types=1);

namespace App\ServiceDesk\UseCase;

use App\ServiceDesk\Exception\ServicoDoServiceDeskNaoEncontrado;
use App\ServiceDesk\Repository\ServicoDoServiceDeskRepository;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;

/** Exclui um serviço do catálogo do Service Desk. Auditado no escopo de plataforma; id que não existe é 404. */
final class ExcluirServicoDoServiceDeskUseCase
{
    public function __construct(
        private readonly ServicoDoServiceDeskRepository $servicos,
        private readonly EscopoDeAuditoriaDePlataforma $escopoDePlataforma,
    ) {
    }

    /** @throws ServicoDoServiceDeskNaoEncontrado */
    public function executar(int $id): void
    {
        $servico = $this->servicos->buscar($id) ?? throw new ServicoDoServiceDeskNaoEncontrado();

        $this->escopoDePlataforma->executar(fn () => $this->servicos->remover($servico, flush: true));
    }
}
