<?php

declare(strict_types=1);

namespace App\Integracao\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Integracao\DTO\IntegracaoFinblueOutput;
use App\Integracao\Exception\SemPermissaoNaIntegracaoException;
use App\Integracao\Repository\IntegracaoFinblueRepository;
use App\Integracao\Service\PrimarioDoEscritorio;
use App\Integracao\Service\VisaoDaIntegracaoFinblue;

/**
 * O primário abre a seção INTEGRAÇÕES do modal Configurações: o modal pede o estado do vínculo com o FinBlue do
 * escritório da sessão. Sem integração gravada, "Não vinculado ao FinBlue". Só leitura.
 */
final class ObterIntegracaoFinblueUseCase
{
    public function __construct(
        private readonly PrimarioDoEscritorio $primario,
        private readonly IntegracaoFinblueRepository $repository,
        private readonly VisaoDaIntegracaoFinblue $visao,
    ) {
    }

    /** @throws SemPermissaoNaIntegracaoException */
    public function executar(Tenant $tenant, User $usuario): IntegracaoFinblueOutput
    {
        $this->primario->exigir($usuario, $tenant);

        return $this->visao->montar($this->repository->doEscritorio($tenant));
    }
}
