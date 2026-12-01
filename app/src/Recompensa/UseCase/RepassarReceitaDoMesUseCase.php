<?php

declare(strict_types=1);

namespace App\Recompensa\UseCase;

use App\Entity\Auth\User;
use App\Recompensa\Entity\MovimentoDoCaixa;
use App\Recompensa\Exception\RecompensaRecusada;
use App\Recompensa\Repository\MovimentoDoCaixaRepository;
use App\Recompensa\Service\ReceitaRecorrenteDoMes;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use Psr\Clock\ClockInterface;

/**
 * "Repassar receita do mês" para o caixa de recompensas (pedido M10.3, 01/12/2026; desenho 05 Perfis 1.2 VS 03.11.26).
 * Risco ALTO: dinheiro. Quem dispara: o Master (ROLE_SUPER_ADMIN no controller). Dado de plataforma, sem tenant.
 *
 * Fluxo: o SERVIDOR calcula a receita mensal recorrente de hoje ({@see ReceitaRecorrenteDoMes}) e o repasse
 * `round(receita x percentual / 100)`, com o percentual que o Master gravou (padrão 20, ver
 * {@see ConsultarCaixaDeRecompensasUseCase}). Nada vem do navegador. Grava uma entrada `receita_do_mes` com a descrição
 * "N% da receita do mês", no escopo de auditoria de plataforma (MovimentoDoCaixa é Auditavel).
 * Regra (422, nada gravado): repasse zero (sem receita ou percentual 0) recusa com "Sem receita no mês para repassar.".
 */
final class RepassarReceitaDoMesUseCase
{
    public const SEM_RECEITA = 'Sem receita no mês para repassar.';

    public function __construct(
        private readonly MovimentoDoCaixaRepository $movimentos,
        private readonly ConsultarCaixaDeRecompensasUseCase $caixa,
        private readonly ReceitaRecorrenteDoMes $receita,
        private readonly EscopoDeAuditoriaDePlataforma $escopoDePlataforma,
        private readonly ClockInterface $relogio,
    ) {
    }

    /** @throws RecompensaRecusada */
    public function executar(?User $ator): void
    {
        $percentual = $this->caixa->percentual();
        $repasse = ConsultarCaixaDeRecompensasUseCase::repasseDe($this->receita->centavos(), $percentual);
        if ($repasse < 1) {
            throw new RecompensaRecusada(self::SEM_RECEITA);
        }
        $movimento = MovimentoDoCaixa::receitaDoMes($repasse, $percentual, $ator, $this->relogio->now());
        $this->escopoDePlataforma->executar(fn () => $this->movimentos->salvar($movimento, flush: true));
    }
}
