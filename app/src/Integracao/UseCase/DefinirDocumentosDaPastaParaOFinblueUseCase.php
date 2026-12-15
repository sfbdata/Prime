<?php

declare(strict_types=1);

namespace App\Integracao\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Integracao\DTO\DocumentosDaPastaFinblueInput;
use App\Integracao\DTO\IntegracaoFinblueOutput;
use App\Integracao\Exception\AcaoDaIntegracaoInvalidaException;
use App\Integracao\Exception\SemPermissaoNaIntegracaoException;
use App\Integracao\Repository\IntegracaoFinblueRepository;
use App\Integracao\Service\PrimarioDoEscritorio;
use App\Integracao\Service\VisaoDaIntegracaoFinblue;
use Psr\Clock\ClockInterface;

/**
 * "Documentos da pasta enviados ao FinBlue" (desenho bj-config-v3.js, `fbUi`): liga ou desliga o contrato de honorários
 * e o documento de identificação, e escolhe referência ou cópia. Só o primário; sem vínculo, 409. Cada mudança grava
 * o próprio evento no histórico (um flush por mudança, para que nenhuma se perca atrás da última). Repetir o que já
 * está valendo não grava nada. Nada é enviado por aqui: a rota de documentos da API vem em outro PR.
 */
final class DefinirDocumentosDaPastaParaOFinblueUseCase
{
    public function __construct(
        private readonly PrimarioDoEscritorio $primario,
        private readonly IntegracaoFinblueRepository $repository,
        private readonly VisaoDaIntegracaoFinblue $visao,
        private readonly ClockInterface $relogio,
    ) {
    }

    /** @throws SemPermissaoNaIntegracaoException|AcaoDaIntegracaoInvalidaException */
    public function executar(Tenant $tenant, User $usuario, DocumentosDaPastaFinblueInput $pedido): IntegracaoFinblueOutput
    {
        $this->primario->exigir($usuario, $tenant);
        $integracao = $this->repository->doEscritorio($tenant) ?? throw new AcaoDaIntegracaoInvalidaException();
        try {
            $integracao->enviarContrato($pedido->contrato, $this->relogio->now());
            $this->repository->salvar($integracao, flush: true);
            $integracao->enviarIdentificacao($pedido->identificacao, $this->relogio->now());
            $this->repository->salvar($integracao, flush: true);
            $integracao->escolherModoDosDocumentos($pedido->modo, $this->relogio->now());
            $this->repository->salvar($integracao, flush: true);
        } catch (\DomainException) {
            throw new AcaoDaIntegracaoInvalidaException();
        }

        return $this->visao->montar($integracao);
    }
}
