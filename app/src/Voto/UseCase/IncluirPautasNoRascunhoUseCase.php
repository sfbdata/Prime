<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Tenant\Tenant;
use App\Voto\DTO\PautasDaEtapa1Input;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Service\PautasDaEtapa1;
use App\Voto\Service\SerializacaoDaConfiguracao;

/**
 * "Nova assembleia" com um rascunho escolhido na lista (desenho 18, campo "Assembleia"): as pautas digitadas entram nele,
 * no fim da ordem. Só cria pautas: nome, entidade, peso e as pautas que o rascunho já tem ficam como estão. A permissão
 * sobre o rascunho (equipe da assembleia) é conferida antes, pelo controller.
 */
final class IncluirPautasNoRascunhoUseCase
{
    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly PautasDaEtapa1 $pautasDaEtapa1,
        private readonly SerializacaoDaConfiguracao $serializacao,
    ) {
    }

    public function executar(Tenant $tenant, int $assembleiaId, PautasDaEtapa1Input $pautas): void
    {
        $this->serializacao->executar($tenant, $assembleiaId, function () use ($tenant, $assembleiaId, $pautas): void {
            $assembleia = $this->assembleias->buscarDoEscritorio($assembleiaId, $tenant) ?? throw new AssembleiaNaoEncontradaException();
            $assembleia->exigirPautasAlteraveis();
            if ([] === $pautas->novasPreenchidas()) {
                throw new OperacaoInvalidaNaAssembleiaException('Informe o que será votado.');
            }
            if ($assembleia->getCenario()->simples() && !$assembleia->getPautas()->isEmpty()) {
                throw new OperacaoInvalidaNaAssembleiaException('O Voto simples tem uma pergunta só. Crie outro evento para a nova pergunta.');
            }
            // A descrição digitada é da primeira pauta criada agora; as que o rascunho já tem ficam como estão.
            $this->pautasDaEtapa1->criar($assembleia, $pautas);
            $this->assembleias->salvar($assembleia, flush: true);
        });
    }
}
