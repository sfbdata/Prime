<?php

declare(strict_types=1);

namespace App\Ponto\UseCase;

use App\Ponto\DTO\AlterarAssinaturaComSelfieInput;
use App\Ponto\Entity\JornadaColaborador;
use App\Ponto\Exception\AssinaturaComSelfieRecusadaException;
use App\Ponto\Repository\JornadaColaboradorRepository;
use App\Ponto\Service\AssinaturaComSelfie;
use App\Ponto\Service\HistoricoDeJornadas;
use Psr\Clock\ClockInterface;

/**
 * O administrador do escritório liga ou desliga, na aba Jornada, a assinatura da folha com selfie e localização de uma
 * pessoa (spec ponto-folha-code128-e-selfie, M16.1, §3 e §5; desenho 20, `assForte`). A escolha fica na versão da
 * jornada que vale hoje e em todas as versões que passam a valer depois de hoje: a troca agendada não desfaz a escolha.
 * As versões passadas ficam como estão (a folha de um mês fechado não muda de regra).
 *
 * Sem versão valendo hoje nem agendada, recusa: criar uma versão só para guardar a escolha mudaria a pessoa (os campos
 * legados da versão nova viram horário, o alerta passa a ser o da versão e não o do escritório, e os avisos de ponto
 * passam a chamá-la). Até ter jornada própria, vale o padrão do escritório.
 *
 * Quem chama já validou `admin.users.manage` e o vínculo ativo da pessoa no escritório da URL.
 */
final class AlterarAssinaturaComSelfieUseCase
{
    public function __construct(
        private readonly JornadaColaboradorRepository $jornadas,
        private readonly AssinaturaComSelfie $assinaturaComSelfie,
        private readonly ClockInterface $relogio,
    ) {
    }

    /** @throws AssinaturaComSelfieRecusadaException sem a liberação do Master, ou sem versão da jornada de hoje nem futura */
    public function executar(AlterarAssinaturaComSelfieInput $input): void
    {
        if (!$this->assinaturaComSelfie->liberadaPeloMaster()) {
            throw new AssinaturaComSelfieRecusadaException(AssinaturaComSelfieRecusadaException::RECUSA_NAO_LIBERADA);
        }
        $alvos = $this->versoesDeHojeEmDiante($this->jornadas->historicoDe($input->pessoa, $input->escritorio));
        if ($alvos === []) {
            throw new AssinaturaComSelfieRecusadaException(AssinaturaComSelfieRecusadaException::RECUSA_SEM_JORNADA);
        }

        foreach ($alvos as $versao) {
            $versao->setAssinaturaComSelfie($input->ligada);
        }
        $this->jornadas->gravar();
    }

    /**
     * A versão que vale hoje (se houver) e as que passam a valer depois de hoje, cada uma uma vez (a primeira versão
     * que cobre os dias anteriores vale hoje mesmo começando depois). Só a data conta.
     *
     * @return list<JornadaColaborador>
     */
    private function versoesDeHojeEmDiante(?HistoricoDeJornadas $historico): array
    {
        if ($historico === null) {
            return [];
        }
        $agora = $this->relogio->now();
        $hoje = $agora->format('Y-m-d');
        $alvos = [];
        $vigente = $historico->vigenteEm($agora);
        if ($vigente !== null) {
            $alvos[] = $vigente;
        }
        foreach ($historico->versoes() as $versao) {
            if ($versao !== $vigente && $versao->getValeAPartirDe()->format('Y-m-d') > $hoje) {
                $alvos[] = $versao;
            }
        }

        return $alvos;
    }
}
