<?php

declare(strict_types=1);

namespace App\ServiceDesk\UseCase;

use App\Entity\Auth\User;
use App\Master\Entity\ConfiguracaoGlobal;
use App\Master\Repository\ConfiguracaoGlobalRepository;
use App\ServiceDesk\Enum\ChaveDaCobranca;
use App\Shared\Audit\EscopoDeAuditoriaDePlataforma;
use Psr\Clock\ClockInterface;

/**
 * Liga ou desliga uma das cinco chaves do cartão "Cobrança do Service Desk" (Financeiro do Master). Grava em
 * `configuracao_global` (`serviceDesk.<chave>`), no escopo de auditoria de plataforma: a troca entra na Trilha de
 * Auditoria com quem e quando, sem escritório. Ligar a cobrança é decisão do Master; nada é cobrado por esta chave sozinha.
 */
final class AlterarCobrancaDoServiceDeskUseCase
{
    public function __construct(
        private readonly ConfiguracaoGlobalRepository $configuracoes,
        private readonly EscopoDeAuditoriaDePlataforma $escopoDePlataforma,
        private readonly ClockInterface $relogio,
    ) {
    }

    public function executar(ChaveDaCobranca $chave, bool $ligado, ?User $master): void
    {
        $agora = $this->relogio->now();

        $this->escopoDePlataforma->executar(function () use ($chave, $ligado, $master, $agora): void {
            $linha = $this->configuracoes->buscarUnica() ?? new ConfiguracaoGlobal();
            $linha->definirCobrancaDoServiceDesk($chave->value, $ligado, $master, $agora);
            $this->configuracoes->salvar($linha, flush: true);
        });
    }
}
