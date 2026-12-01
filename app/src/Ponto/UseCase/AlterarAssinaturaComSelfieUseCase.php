<?php

declare(strict_types=1);

namespace App\Ponto\UseCase;

use App\Ponto\DTO\AlterarAssinaturaComSelfieInput;
use App\Ponto\Exception\AssinaturaComSelfieRecusadaException;
use App\Ponto\Repository\JornadaColaboradorRepository;
use App\Ponto\Service\AssinaturaComSelfie;

/**
 * O administrador do escritório liga ou desliga, na aba Jornada, a assinatura da folha com selfie e localização de uma
 * pessoa (spec ponto-folha-code128-e-selfie, M16.1, §5; desenho 20, `assForte`). A escolha fica na versão da jornada
 * que vale hoje; as outras versões ficam como estão.
 *
 * Sem versão valendo hoje, recusa: criar uma versão só para guardar a escolha mudaria a pessoa (os campos legados da
 * versão nova viram horário, o alerta passa a ser o da versão e não o do escritório, e os avisos de ponto passam a
 * chamá-la). Até ter jornada própria, vale o padrão do escritório.
 *
 * Quem chama já validou `admin.users.manage` e o vínculo ativo da pessoa no escritório da URL.
 */
final class AlterarAssinaturaComSelfieUseCase
{
    public function __construct(
        private readonly JornadaColaboradorRepository $jornadas,
        private readonly AssinaturaComSelfie $assinaturaComSelfie,
    ) {
    }

    /** @throws AssinaturaComSelfieRecusadaException sem a liberação do Master, ou sem versão da jornada valendo hoje */
    public function executar(AlterarAssinaturaComSelfieInput $input): void
    {
        if (!$this->assinaturaComSelfie->liberadaPeloMaster()) {
            throw new AssinaturaComSelfieRecusadaException(AssinaturaComSelfieRecusadaException::RECUSA_NAO_LIBERADA);
        }
        $vigente = $this->jornadas->findByUserETenant($input->pessoa, $input->escritorio);
        if ($vigente === null) {
            throw new AssinaturaComSelfieRecusadaException(AssinaturaComSelfieRecusadaException::RECUSA_SEM_JORNADA);
        }

        $vigente->setAssinaturaComSelfie($input->ligada);
        $this->jornadas->gravar();
    }
}
