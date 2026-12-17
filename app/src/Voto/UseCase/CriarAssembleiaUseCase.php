<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Tenant\Tenant;
use App\Voto\DTO\AssembleiaInput;
use App\Voto\DTO\PautasDaEtapa1Input;
use App\Voto\Entity\Assembleia;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Service\CnpjDaEntidade;
use App\Voto\Service\PautasDaEtapa1;

/**
 * O gestor cria a assembleia de condomínio em rascunho: título (nome do evento), peso do voto e, se informados, a entidade (nome e CNPJ). As pautas
 * nomeadas na etapa 1 nascem junto (tudo ou nada: um flush só); as unidades entram depois. Sem peso informado, vale o
 * sugerido pela categoria. Devolve o id para a tela seguir.
 */
final class CriarAssembleiaUseCase
{
    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly CnpjDaEntidade $cnpjs,
        private readonly PautasDaEtapa1 $pautasDaEtapa1,
    ) {
    }

    public function executar(Tenant $tenant, AssembleiaInput $input, string $criadaPorNome, ?PautasDaEtapa1Input $pautas = null): int
    {
        $cenario = $input->cenarioDaAssembleia();
        $assembleia = new Assembleia($tenant, $input->titulo, $input->semPeso() ? $cenario->pesoSugerido() : $input->pesoDoVoto(), $criadaPorNome, $cenario);
        $assembleia->definirSimulacao($input->simulacao);
        $assembleia->identificarEntidade($input->entidade, $this->cnpjs->normalizar($input->cnpj));
        $assembleia->definirRotulos($input->rotuloUnidade, $input->rotuloBloco);
        $assembleia->definirLinkDaSalaVirtual($input->linkSalaVirtual);
        $assembleia->definirLinkDaGravacao($input->linkDaGravacao);
        $this->pautasDaEtapa1->aplicar($assembleia, $pautas ?? new PautasDaEtapa1Input());
        $this->assembleias->salvar($assembleia, flush: true);

        return (int) $assembleia->getId();
    }
}
