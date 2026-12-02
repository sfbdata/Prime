<?php

declare(strict_types=1);

namespace App\Integracao\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Integracao\DTO\IntegracaoFinblueOutput;
use App\Integracao\Exception\AcaoDaIntegracaoInvalidaException;
use App\Integracao\Exception\SemPermissaoNaIntegracaoException;
use App\Integracao\Repository\IntegracaoFinblueRepository;
use App\Integracao\Service\PrimarioDoEscritorio;
use App\Integracao\Service\VisaoDaIntegracaoFinblue;
use Psr\Clock\ClockInterface;

/**
 * O primário desiste do código gerado ("Cancelar" no quadro do código): o código deixa de valer na hora e a
 * integração volta a "Não vinculado ao FinBlue". Sem código pendente, 409.
 */
final class CancelarCodigoDeVinculoUseCase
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
            $integracao->cancelarCodigo($this->relogio->now());
        } catch (\DomainException) {
            throw new AcaoDaIntegracaoInvalidaException();
        }
        $this->repository->salvar($integracao, flush: true);

        return $this->visao->montar($integracao);
    }
}
