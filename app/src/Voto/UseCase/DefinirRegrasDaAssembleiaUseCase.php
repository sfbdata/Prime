<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Tenant\Tenant;
use App\Voto\DTO\RegrasDaAssembleiaInput;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Service\SerializacaoDaConfiguracao;

/**
 * Etapa "Regras e prazo" do rascunho: grava o peso do voto e leva às pautas só o que a pessoa escolheu para todas (sigilo,
 * horário, grupos e ordem das candidaturas). O que veio nulo fica como está em cada pauta, e quórum, critério, base, vagas
 * e opções nunca passam por aqui. A recusa de qualquer pauta não grava nenhuma (um flush só, no fim).
 */
final class DefinirRegrasDaAssembleiaUseCase
{
    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly SerializacaoDaConfiguracao $serializacao,
    ) {
    }

    public function executar(Tenant $tenant, int $assembleiaId, RegrasDaAssembleiaInput $input): void
    {
        $this->serializacao->executar($tenant, $assembleiaId, function () use ($tenant, $assembleiaId, $input): void {
            $assembleia = $this->assembleias->buscarDoEscritorio($assembleiaId, $tenant) ?? throw new AssembleiaNaoEncontradaException();
            $assembleia->editar($assembleia->getTitulo(), $input->peso);
            foreach ($assembleia->getPautas() as $pauta) {
                $pauta->definirParticipacao(
                    null === $input->programada ? $pauta->getAbreEm() : ($input->programada ? $input->abreEm : null),
                    null === $input->programada ? $pauta->getEncerraEm() : ($input->programada ? $input->encerraEm : null),
                    $input->grupos ?? $pauta->getGrupos(),
                    $input->ordem ?? $pauta->getOrdemDasCandidaturas(),
                    $input->sigilo ?? $pauta->getSigilo(),
                );
            }
            $this->assembleias->salvar($assembleia, flush: true);
        });
    }
}
