<?php

declare(strict_types=1);

namespace App\Voto\UseCase;

use App\Voto\DTO\EnviarComprovantePorEmailInput;
use App\Voto\Exception\CedulaNaoEncontradaException;
use App\Voto\Exception\OperacaoInvalidaNaAssembleiaException;
use App\Voto\Service\CorreioDoComprovante;
use App\Voto\Service\LimiteDosEnviosDoComprovante;
use App\Voto\Service\MontadorDoComprovante;
use App\Voto\Service\UnidadeDoLink;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** Eleitor pede o próprio comprovante. Valida participação e destinatário antes de consumir a tentativa. */
final class EnviarComprovantePorEmailUseCase
{
    public function __construct(
        private readonly UnidadeDoLink $link,
        private readonly MontadorDoComprovante $montador,
        private readonly CorreioDoComprovante $correio,
        private readonly LimiteDosEnviosDoComprovante $limite,
        private readonly ValidatorInterface $validador,
    ) {
    }

    public function executar(EnviarComprovantePorEmailInput $input): void
    {
        $unidade = $this->link->localizar($input->token) ?? throw new CedulaNaoEncontradaException();
        $comprovante = $this->montador->montar($unidade, $input->pauta);
        if (\count($this->validador->validate($input)) > 0) {
            throw new OperacaoInvalidaNaAssembleiaException('Informe um e-mail válido.');
        }
        $this->limite->consumir((int) $unidade->getId());
        $this->correio->enviar($input->email, $comprovante);
    }
}
