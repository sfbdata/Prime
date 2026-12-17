<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Tenant\Tenant;
use App\Voto\DTO\AssembleiaInput;
use App\Voto\DTO\PautasDaEtapa1Input;
use App\Voto\Entity\Assembleia;
use App\Voto\Enum\PesoDoVoto;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Service\CnpjDaEntidade;
use App\Voto\Service\FotosDasCandidaturas;
use App\Voto\Service\PautasDaEtapa1;
use App\Voto\Service\SerializacaoDaConfiguracao;

/**
 * Etapa 1 do rascunho: título, cenário, entidade, CNPJ e as pautas nomeadas ali (a entidade recusa depois de publicada).
 * O peso só muda se vier no formulário ou se a categoria mudar com a lista ainda vazia ou para Voto simples (o
 * sugerido pela nova categoria).
 */
final class EditarAssembleiaUseCase
{
    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly SerializacaoDaConfiguracao $serializacao,
        private readonly CnpjDaEntidade $cnpjs,
        private readonly PautasDaEtapa1 $pautasDaEtapa1,
        private readonly FotosDasCandidaturas $fotos,
    ) {
    }

    public function executar(Tenant $tenant, int $assembleiaId, AssembleiaInput $input, ?PautasDaEtapa1Input $pautas = null): void
    {
        $this->serializacao->executar($tenant, $assembleiaId, function () use ($tenant, $assembleiaId, $input, $pautas): void {
            $this->executarComConfiguracaoReservada($tenant, $assembleiaId, $input, $pautas ?? new PautasDaEtapa1Input());
        });
    }

    private function executarComConfiguracaoReservada(Tenant $tenant, int $assembleiaId, AssembleiaInput $input, PautasDaEtapa1Input $pautas): void
    {
        $assembleia = $this->assembleias->buscarDoEscritorio($assembleiaId, $tenant)
            ?? throw new AssembleiaNaoEncontradaException();
        $cnpj = $this->cnpjs->normalizar($input->cnpj);
        $assembleia->editar($input->titulo, self::peso($assembleia, $input));
        $assembleia->definirCenario($input->cenarioDaAssembleia());
        $assembleia->definirSimulacao($input->simulacao);
        $assembleia->identificarEntidade($input->entidade, $cnpj);
        $assembleia->definirRotulos($input->rotuloUnidade, $input->rotuloBloco);
        $assembleia->definirLinkDaSalaVirtual($input->linkSalaVirtual);
        $assembleia->definirLinkDaGravacao($input->linkDaGravacao);
        $fotosSemDono = $this->pautasDaEtapa1->aplicar($assembleia, $pautas);
        $this->assembleias->salvar($assembleia, flush: true);
        // A foto da pauta removida só sai do armazenamento depois de gravar.
        $this->fotos->descartar($fotosSemDono, 'pauta removida');
    }

    private static function peso(Assembleia $assembleia, AssembleiaInput $input): PesoDoVoto
    {
        if (!$input->semPeso()) {
            return $input->pesoDoVoto();
        }
        $cenario = $input->cenarioDaAssembleia();

        // O Voto simples não tem a etapa do peso: ao virar simples vale um voto por pessoa, mesmo com a lista pronta.
        return $cenario !== $assembleia->getCenario() && ($cenario->simples() || $assembleia->getUnidades()->isEmpty()) ? $cenario->pesoSugerido() : $assembleia->getPeso();
    }
}
