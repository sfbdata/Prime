<?php

declare(strict_types=1);

namespace App\Recompensa\UseCase;

use App\Master\Entity\ConfiguracaoGlobal;
use App\Master\Repository\ConfiguracaoGlobalRepository;
use App\Recompensa\DTO\AlterarRepasseDoCaixaInput;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use Psr\Clock\ClockInterface;

/**
 * Troca o percentual do "Repasse automático" do caixa de recompensas (pedido M10.3, 01/12/2026; padrão 20, de 0 a 100).
 * Grava em `configuracao_global` (chave `indicacao.repassePercent`), no escopo de auditoria de plataforma: a troca entra
 * na Trilha de Auditoria com quem e quando, como o intervalo entre convites. A faixa é conferida no
 * {@see AlterarRepasseDoCaixaInput}.
 */
final class AlterarRepasseDoCaixaUseCase
{
    public function __construct(
        private readonly ConfiguracaoGlobalRepository $configuracoes,
        private readonly EscopoDeAuditoriaDePlataforma $escopoDePlataforma,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function executar(AlterarRepasseDoCaixaInput $input): void
    {
        $agora = $this->relogio->now();
        $this->escopoDePlataforma->executar(function () use ($input, $agora): void {
            $linha = $this->configuracoes->buscarUnica() ?? new ConfiguracaoGlobal();
            $linha->definirRepassePercentDoCaixa($input->percentual, $input->ator, $agora);
            $this->configuracoes->salvar($linha, flush: true);
        });
    }
}
