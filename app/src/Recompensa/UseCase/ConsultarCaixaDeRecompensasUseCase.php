<?php

declare(strict_types=1);

namespace App\Recompensa\UseCase;

use App\Master\Repository\ConfiguracaoGlobalRepository;
use App\Recompensa\DTO\CaixaDeRecompensasOutput;
use App\Recompensa\Repository\MovimentoDoCaixaRepository;
use App\Recompensa\Service\ReceitaRecorrenteDoMes;

/**
 * Lê o bloco "Caixa de recompensas" da seção Recompensas do /master (pedido M10.3, 01/12/2026; desenho 05 Perfis 1.2 VS
 * 03.11.26). Só leitura. Quem dispara: o Master, junto do painel (o controller exige ROLE_SUPER_ADMIN). Dado de
 * plataforma, sem tenant.
 *
 * Saldo = entradas menos saídas do livro. "A pagar" vem do painel (soma do saldo dos indicadores). O repasse mostrado é
 * o que o botão "Repassar receita do mês" gravaria hoje: round(receita recorrente x percentual / 100); o percentual
 * padrão é {@see PERCENTUAL_PADRAO} até o Master mexer. Seis movimentos, os mais recentes.
 */
final class ConsultarCaixaDeRecompensasUseCase
{
    public const PERCENTUAL_PADRAO = 20;
    public const MOVIMENTOS_NA_TELA = 6;

    public function __construct(
        private readonly MovimentoDoCaixaRepository $movimentos,
        private readonly ConfiguracaoGlobalRepository $configuracoes,
        private readonly ReceitaRecorrenteDoMes $receita,
    ) {
    }

    /** @param bool $comReceita falso: receita e repasse nulos (medir as contas custa; o painel só precisa no GET e no repasse) */
    public function executar(int $aPagarCentavos, bool $comReceita = true): CaixaDeRecompensasOutput
    {
        $percentual = $this->percentual();
        $receita = $comReceita ? $this->receita->centavos() : null;

        return new CaixaDeRecompensasOutput(
            $this->movimentos->saldoCentavos(),
            $aPagarCentavos,
            $percentual,
            $receita,
            $receita === null ? null : self::repasseDe($receita, $percentual),
            $this->movimentos->ultimos(self::MOVIMENTOS_NA_TELA),
        );
    }

    /** O percentual do repasse automático: o gravado pelo Master (0 a 100) ou o padrão. */
    public function percentual(): int
    {
        $gravado = $this->configuracoes->repassePercentDoCaixa();

        return $gravado !== null && $gravado <= 100 ? $gravado : self::PERCENTUAL_PADRAO;
    }

    /** A fatia da receita que vai ao caixa, em centavos, arredondada. */
    public static function repasseDe(int $receitaCentavos, int $percentual): int
    {
        return (int) round($receitaCentavos * $percentual / 100);
    }
}
