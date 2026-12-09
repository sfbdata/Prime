<?php

declare(strict_types=1);

namespace App\Voto\Service;

use App\Voto\DTO\ComprovanteDeParticipacao;
use App\Voto\Entity\UnidadeDaAssembleia;
use App\Voto\Exception\CedulaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Repository\ParticipacaoNaPautaRepository;
use App\Voto\Repository\PautaDaAssembleiaRepository;

/**
 * Monta o comprovante de participação de uma unidade numa pauta (spec voto-comprovante-email-1311): assembleia, pauta,
 * unidade, hora registrada e o código BJV. Usado pelo envio por e-mail e pelo download do PDF.
 *
 * Sigilo: lê só a participação (unidade + pauta + hora). Nunca consulta opções, números nulos nem abstenção.
 */
final class MontadorDoComprovante
{
    public function __construct(
        private readonly PautaDaAssembleiaRepository $pautas,
        private readonly ParticipacaoNaPautaRepository $participacoes,
        private readonly ComprovanteDoVoto $codigos,
    ) {
    }

    /**
     * @throws CedulaNaoEncontradaException          a pauta não é da assembleia da unidade
     * @throws OperacaoInvalidaNaAssembleiaException a unidade não está apta ou não votou nesta pauta
     */
    public function montar(UnidadeDaAssembleia $unidade, int $pautaId): ComprovanteDeParticipacao
    {
        $pauta = $this->pautas->buscarDaAssembleia($pautaId, $unidade->getAssembleia()) ?? throw new CedulaNaoEncontradaException();
        $hora = $this->participacoes->horariosDaUnidade($unidade)[$pautaId] ?? null;
        if (!$unidade->isApta() || $hora === null) {
            throw new OperacaoInvalidaNaAssembleiaException('Comprovante indisponível para este voto.');
        }

        return new ComprovanteDeParticipacao(
            $unidade->getAssembleia()->getTitulo(),
            $pauta->getTitulo(),
            trim($unidade->getBloco() . ' ' . $unidade->getIdentificacao()),
            $hora,
            $this->codigos->codigo((int) $unidade->getId(), $pautaId, $hora),
            $unidade->getAssembleia()->getCenario()->identificacao(),
        );
    }
}
