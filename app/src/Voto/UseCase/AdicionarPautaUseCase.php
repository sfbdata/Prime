<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Entity\Tenant\Tenant;
use App\Voto\DTO\PautaInput;
use App\Voto\DTO\RegrasDaPautaInput;
use App\Voto\Entity\Assembleia;
use App\Voto\Entity\OpcaoDaPauta;
use App\Voto\Entity\PautaDaAssembleia;
use App\Voto\Exception\AssembleiaNaoEncontradaException;
use App\Voto\Repository\AssembleiaRepository;
use App\Voto\Repository\PautaDaAssembleiaRepository;
use App\Voto\Service\FotosDasCandidaturas;
use App\Voto\Service\OpcoesDaPauta;
use App\Voto\Service\SerializacaoDaConfiguracao;

/**
 * Inclui uma pauta na assembleia em rascunho, no fim da ordem, com as opções numeradas (padrão do condomínio: 1 Sim,
 * 2 Não; regras padrão se a tela não manda) e a ABSTENÇÃO criada sozinha (número 0, não conta como voto válido).
 */
final class AdicionarPautaUseCase
{
    public const ROTULO_DA_ABSTENCAO = 'Abstenção';

    public function __construct(
        private readonly AssembleiaRepository $assembleias,
        private readonly PautaDaAssembleiaRepository $pautas,
        private readonly OpcoesDaPauta $opcoesDaPauta,
        private readonly SerializacaoDaConfiguracao $serializacao,
        private readonly FotosDasCandidaturas $fotos,
    ) {
    }

    public function executar(Tenant $tenant, int $assembleiaId, PautaInput $input, bool $herdar = false): int
    {
        return $this->serializacao->executar($tenant, $assembleiaId, fn (): int => $this->executarComConfiguracaoReservada($tenant, $assembleiaId, $input, $herdar));
    }

    private function executarComConfiguracaoReservada(Tenant $tenant, int $assembleiaId, PautaInput $input, bool $herdar): int
    {
        $pauta = $this->montar($tenant, $assembleiaId, $input, $herdar);
        // A foto 3x4 das candidaturas (só na eleição de pessoas) entra junto com a pauta nova.
        $plano = $this->fotos->planejar($pauta, $input->opcoes, array_map(
            static fn (OpcaoDaPauta $o): array => ['numero' => $o->getNumero(), 'rotulo' => $o->getRotulo()],
            $pauta->getOpcoesDeVoto(),
        ), $input->tipo->eleitoral());
        $this->fotos->gravar($pauta, $plano);
        $this->fotos->confirmar($plano, static function () use ($pauta, $plano): void {
            foreach ($pauta->getOpcoesDeVoto() as $opcao) {
                $opcao->definirFoto($plano->nomeDe($opcao->getNumero()));
            }
        }, fn (bool $flush) => $this->pautas->salvar($pauta, $flush));

        return (int) $pauta->getId();
    }

    /**
     * Monta a pauta (validação, ordem, opções e abstenção) e a deixa pendente na assembleia, sem trava e sem gravar.
     * Quem chama é dono da trava de configuração e da transação (AplicarModeloDePautasUseCase grava o modelo inteiro de uma vez).
     */
    public function montar(Tenant $tenant, int $assembleiaId, PautaInput $input, bool $herdar = false): PautaDaAssembleia
    {
        $assembleia = $this->assembleias->buscarDoEscritorio($assembleiaId, $tenant)
            ?? throw new AssembleiaNaoEncontradaException();

        return $this->montarNa($assembleia, $input, $herdar);
    }

    /**
     * A mesma montagem numa assembleia já carregada (ou ainda não gravada, na criação). `herdar`: a pauta nasce com o
     * horário, os grupos, a ordem das candidaturas e o sigilo da 1ª pauta, as "mesmas regras" da etapa Regras e prazo.
     */
    public function montarNa(Assembleia $assembleia, PautaInput $input, bool $herdar = false): PautaDaAssembleia
    {
        $assembleia->exigirPautasAlteraveis();
        $primeira = $herdar ? ($assembleia->getPautas()->first() ?: null) : null;
        $regras = $input->regras ?? new RegrasDaPautaInput();
        $opcoes = $this->opcoesDaPauta->validar(trim($input->titulo), $input->opcoes, $regras->digitos, $input->tipo->eleitoral());
        $pauta = new PautaDaAssembleia($assembleia, self::proximaOrdem($assembleia), $input->titulo, $input->descricaoLimpa(), $input->tipo);
        $pauta->configurar($regras->criterio, $regras->base, $regras->digitos, $regras->vagas, $regras->quorumPrimeira, $regras->quorumSegunda);
        $pauta->definirParticipacao($regras->abreEm, $regras->encerraEm, $regras->grupos, $regras->ordem, $regras->sigilo);
        if (null !== $primeira) {
            // Horário que já passou não se herda: a pauta nova ficaria presa na recusa do encerramento.
            $vale = null !== $primeira->getEncerraEm() && $primeira->getEncerraEm() > new \DateTimeImmutable();
            $pauta->definirParticipacao($vale ? $primeira->getAbreEm() : null, $vale ? $primeira->getEncerraEm() : null, $primeira->getGrupos(), $primeira->getOrdemDasCandidaturas(), $primeira->getSigilo());
        }
        foreach ($opcoes as $opcao) {
            (new OpcaoDaPauta($pauta, $opcao['numero'], $opcao['rotulo']))->detalhar($opcao['descricao'], $opcao['propostas'], $opcao['composicao'], $opcao['unidade']);
        }
        new OpcaoDaPauta($pauta, 0, self::ROTULO_DA_ABSTENCAO, true);

        return $pauta;
    }

    private static function proximaOrdem(Assembleia $assembleia): int
    {
        $maior = 0;
        foreach ($assembleia->getPautas() as $pauta) {
            $maior = max($maior, $pauta->getOrdem());
        }

        return $maior + 1;
    }
}
