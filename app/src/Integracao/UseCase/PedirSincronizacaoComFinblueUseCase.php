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
 * "Sincronizar agora" (desenho bj-config.js): o FinBlue ainda não recebe avisos, então nada sai daqui; o pedido fica
 * no histórico e a tela explica que as pastas serão buscadas na próxima vez que o FinBlue abrir o Controle geral de
 * pastas. Sem vínculo, 409.
 */
final class PedirSincronizacaoComFinblueUseCase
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
            $integracao->pedirSincronizacao($this->relogio->now());
        } catch (\DomainException) {
            throw new AcaoDaIntegracaoInvalidaException();
        }
        $this->repository->salvar($integracao, flush: true);

        return $this->visao->montar($integracao);
    }
}
