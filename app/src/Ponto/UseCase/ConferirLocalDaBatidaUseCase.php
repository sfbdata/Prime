<?php

declare(strict_types=1);

namespace App\Ponto\UseCase;

use App\Ponto\DTO\ConferenciaDeLocalOutput;
use App\Ponto\DTO\ConferirLocalDaBatidaInput;
use App\Ponto\Entity\ConferenciaDeLocal;
use App\Ponto\Entity\RegistroPonto;
use App\Ponto\Enum\AcaoDaTrilhaDoPonto;
use App\Ponto\Enum\ResultadoDaConferenciaDeLocal;
use App\Ponto\Exception\ConferenciaDeLocalRecusadaException;
use App\Ponto\Model\LeituraDoGps;
use App\Ponto\Repository\ConferenciaDeLocalRepository;
use App\Ponto\Repository\RegistroPontoRepository;
use App\Ponto\Service\CercaDoPonto;
use App\Ponto\Service\DetalheDaTrilhaDoPonto;
use App\Ponto\Service\PosicaoNaCerca;
use App\Ponto\Service\TrilhaDoPonto;
use App\Repository\SedeRepository;
use Psr\Clock\ClockInterface;

/**
 * Confere o local de uma batida aceita pela rede do escritório (spec `ponto-sem-gps-rede-do-escritorio.md` §5.2).
 *
 * Quem: a tela do Ponto da própria pessoa, sozinha, logo depois da batida sem GPS que entrou pela rede (K1 e K2).
 * Para quê: registrar ao lado da batida onde o GPS do aparelho disse que ela estava, quando a leitura chega em até
 * {@see ConferenciaDeLocal::PRAZO_EM_MINUTOS} minutos. A batida nunca muda: nem o NSR, nem o comprovante, nem a folha.
 *
 * Na ordem: a batida é da própria pessoa e do escritório da sessão (V1) e entrou pela rede (V2), senão 404; a hora do
 * servidor está no prazo (V3), senão 422; a batida ainda não tem conferência (V4), senão 409; a leitura é válida como
 * na batida (V5), senão 422. A leitura passa pela cerca com as sedes ativas do escritório (V6): dentro grava
 * `conferido`, fora com certeza grava `divergente`, incerta não grava nada. O registro e o evento da trilha vão na mesma
 * transação (V7 e V8); o pedido que perde a corrida para a única do banco recebe o 409.
 */
final class ConferirLocalDaBatidaUseCase
{
    public function __construct(
        private readonly RegistroPontoRepository $batidas,
        private readonly ConferenciaDeLocalRepository $conferencias,
        private readonly SedeRepository $sedes,
        private readonly CercaDoPonto $cerca,
        private readonly TrilhaDoPonto $trilha,
        private readonly ClockInterface $relogio,
    ) {
    }

    /** @throws ConferenciaDeLocalRecusadaException */
    public function executar(ConferirLocalDaBatidaInput $input): ConferenciaDeLocalOutput
    {
        $agora = $this->relogio->now();
        $batida = $this->batidaPelaRede($input);
        $this->exigirNoPrazo($batida, $agora);
        $this->exigirSemConferencia($input, $batida);
        $leitura = LeituraDoGps::doPedido($input->latitude, $input->longitude, $input->precisaoGps);

        $posicao = $this->cerca->avaliar($this->sedes->ativasDoEscritorio($input->escritorio), $leitura->latitude, $leitura->longitude, $leitura->precisao);
        if ($posicao->situacao === PosicaoNaCerca::INCERTA) {
            return ConferenciaDeLocalOutput::incerta();
        }
        $conferencia = ConferenciaDeLocal::daLeitura($batida, $leitura, $posicao, $agora);
        $this->trilha->emTransacao(fn () => $this->gravarComOEvento($input, $conferencia));

        return ConferenciaDeLocalOutput::gravada($conferencia->getResultado());
    }

    /** V1 e V2: a batida da própria pessoa, neste escritório, aceita pela rede; qualquer outra é 404. */
    private function batidaPelaRede(ConferirLocalDaBatidaInput $input): RegistroPonto
    {
        $batida = $this->batidas->daPessoaPeloId($input->pessoa, $input->escritorio, $input->batidaId);
        if ($batida === null || !$batida->isValidadaPelaRede()) {
            throw ConferenciaDeLocalRecusadaException::naoEncontrada();
        }

        return $batida;
    }

    /** V3: até {@see ConferenciaDeLocal::PRAZO_EM_MINUTOS} minutos da hora da batida. */
    private function exigirNoPrazo(RegistroPonto $batida, \DateTimeImmutable $agora): void
    {
        $hora = $batida->getDataHora();
        if ($hora === null || !ConferenciaDeLocal::dentroDoPrazo($hora, $agora)) {
            throw ConferenciaDeLocalRecusadaException::prazoTerminou();
        }
    }

    /** V4: uma conferência por batida. */
    private function exigirSemConferencia(ConferirLocalDaBatidaInput $input, RegistroPonto $batida): void
    {
        if ($this->conferencias->existeDaBatida($input->escritorio, (int) $batida->getId())) {
            throw ConferenciaDeLocalRecusadaException::jaConferido();
        }
    }

    /** V7 e V8: a conferência e o evento no mesmo COMMIT; quem perdeu para a única do banco não grava evento. */
    private function gravarComOEvento(ConferirLocalDaBatidaInput $input, ConferenciaDeLocal $conferencia): void
    {
        if (!$this->conferencias->gravar($conferencia)) {
            throw ConferenciaDeLocalRecusadaException::jaConferido();
        }
        $acao = $conferencia->getResultado() === ResultadoDaConferenciaDeLocal::Conferido
            ? AcaoDaTrilhaDoPonto::LocalDaBatidaConferido
            : AcaoDaTrilhaDoPonto::LocalDaBatidaDivergente;
        $this->trilha->registrar($input->escritorio, $input->pessoa, $acao->value, DetalheDaTrilhaDoPonto::daConferenciaDeLocal($conferencia));
    }
}
