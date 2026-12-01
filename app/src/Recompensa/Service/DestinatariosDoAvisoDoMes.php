<?php

declare(strict_types=1);

namespace App\Recompensa\Service;

use App\Indicacao\Repository\IndicacaoRepository;
use App\Recompensa\DTO\IndicadorDeRecompensaOutput;
use App\Recompensa\Entity\LancamentoDeRecompensa;
use App\Recompensa\Enum\TipoDeAvisoDeRecompensa;
use App\Recompensa\Repository\LancamentoDeRecompensaRepository;
use App\Recompensa\UseCase\ConsultarPainelDeRecompensasUseCase;
use Psr\Clock\ClockInterface;

/**
 * Quem recebe cada aviso do mês do extrato de recompensas (desenho 05 Perfis 1.2 VS 03.11.26, L1074 e L1075). Calculado no
 * servidor, sobre o MÊS CORRENTE em America/Sao_Paulo (do dia 1 às 00:00 até agora), e só entre indicadores com e-mail:
 *   - `aumentou`: teve conta criada por indicação no mês OU um lançamento de bônus positivo (crédito) no mês;
 *   - `sem_indicacao`: nenhuma conta criada por indicação no mês.
 * "Indicação aceita" é a conta criada (a mesma contagem do painel). O indicador apagado da lista não entra (o painel já o tira).
 * Os horários do banco são gravados na hora do PHP (America/Sao_Paulo), então se compara a hora de parede como texto.
 */
class DestinatariosDoAvisoDoMes
{
    public const FUSO = 'America/Sao_Paulo';

    public function __construct(
        private readonly ConsultarPainelDeRecompensasUseCase $painel,
        private readonly IndicacaoRepository $indicacoes,
        private readonly LancamentoDeRecompensaRepository $lancamentos,
        private readonly ClockInterface $relogio,
    ) {
    }

    /** @return list<IndicadorDeRecompensaOutput> */
    public function de(TipoDeAvisoDeRecompensa $tipo): array
    {
        $inicio = $this->inicioDoMes();
        $comIndicacao = $this->comIndicacaoDesde($inicio);
        $comCredito = $tipo === TipoDeAvisoDeRecompensa::Aumentou ? $this->comCreditoDesde($inicio) : [];

        $destinatarios = [];
        foreach ($this->painel->executar()->indicadores as $indicador) {
            if (trim($indicador->email) === '') {
                continue;
            }
            $teveIndicacao = isset($comIndicacao[$indicador->userId]);
            $entra = $tipo === TipoDeAvisoDeRecompensa::Aumentou ? $teveIndicacao || isset($comCredito[$indicador->userId]) : !$teveIndicacao;
            if ($entra) {
                $destinatarios[] = $indicador;
            }
        }

        return $destinatarios;
    }

    /** O dia 1 do mês de hoje às 00:00, em hora de parede de São Paulo, no formato do banco. */
    private function inicioDoMes(): string
    {
        return $this->relogio->now()->setTimezone(new \DateTimeZone(self::FUSO))->modify('first day of this month')->setTime(0, 0)->format('Y-m-d H:i:s');
    }

    /** @return array<int, true> indicadores com ao menos uma conta criada por indicação desde o início do mês */
    private function comIndicacaoDesde(string $inicio): array
    {
        $ids = [];
        foreach ($this->indicacoes->contasParaRecompensas() as $conta) {
            if ($conta['conta_criada_em'] >= $inicio) {
                $ids[$conta['indicador_id']] = true;
            }
        }

        return $ids;
    }

    /** @return array<int, true> indicadores com um lançamento de bônus positivo desde o início do mês */
    private function comCreditoDesde(string $inicio): array
    {
        $ids = [];
        foreach ($this->lancamentos->porIndicador() as $userId => $lancamentos) {
            foreach ($lancamentos as $l) {
                if ($l['tipo'] === LancamentoDeRecompensa::TIPO_BONUS && $l['valorCentavos'] > 0 && $l['criadoEm']->format('Y-m-d H:i:s') >= $inicio) {
                    $ids[$userId] = true;
                }
            }
        }

        return $ids;
    }
}
