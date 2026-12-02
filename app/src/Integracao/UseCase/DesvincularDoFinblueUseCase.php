<?php

declare(strict_types=1);

namespace App\Integracao\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Integracao\DTO\IntegracaoFinblueOutput;
use App\Integracao\Entity\EventoDaIntegracaoFinblue;
use App\Integracao\Exception\AcaoDaIntegracaoInvalidaException;
use App\Integracao\Exception\SemPermissaoNaIntegracaoException;
use App\Integracao\Repository\IntegracaoFinblueRepository;
use App\Integracao\Service\PrimarioDoEscritorio;
use App\Integracao\Service\VisaoDaIntegracaoFinblue;
use Psr\Clock\ClockInterface;

/**
 * O primário confirma "Desvincular" no modal: o resumo do token sai e o token do FinBlue morre na hora (a próxima
 * leitura dele recebe `401 token_invalido`). Nenhuma pasta é apagada, nem aqui nem no FinBlue. Sem vínculo, 409.
 */
final class DesvincularDoFinblueUseCase
{
    public function __construct(
        private readonly PrimarioDoEscritorio $primario,
        private readonly IntegracaoFinblueRepository $repository,
        private readonly VisaoDaIntegracaoFinblue $visao,
        private readonly ClockInterface $relogio,
    ) {
    }

    /** @throws SemPermissaoNaIntegracaoException|AcaoDaIntegracaoInvalidaException */
    public function executar(Tenant $tenant, User $usuario): IntegracaoFinblueOutput
    {
        $this->primario->exigir($usuario, $tenant);
        $integracao = $this->repository->doEscritorio($tenant) ?? throw new AcaoDaIntegracaoInvalidaException();
        try {
            $integracao->desvincular(EventoDaIntegracaoFinblue::Desvinculado, $this->relogio->now());
        } catch (\DomainException) {
            throw new AcaoDaIntegracaoInvalidaException();
        }
        $this->repository->salvar($integracao, flush: true);

        return $this->visao->montar($integracao);
    }
}
