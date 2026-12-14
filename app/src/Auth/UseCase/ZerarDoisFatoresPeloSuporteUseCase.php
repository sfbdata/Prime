<?php

declare(strict_types=1);

namespace App\Auth\UseCase;

use App\Auth\DoisFatores\AvisoDeSeguranca;
use App\Auth\DoisFatores\MudancaComCorteDeSessoes;
use App\Auth\DoisFatores\TrilhaDosDoisFatores;
use App\Entity\Auth\User;

/**
 * História: quem perdeu o aparelho e os códigos de recuperação não entra mais. Depois de conferir quem pede (fora do
 * sistema), o suporte roda `app:auth:zerar-duas-etapas <email> --confirmar` (spec duas-etapas). Quem roda em
 * produção é o Samuel.
 *
 * Fluxo, numa transação com a linha travada: desliga a verificação (segredo, passo e códigos, inclusive uma ativação
 * em curso) e registra na trilha, sem ator. Pós-condições: todas as sessões e as séries de "Manter conectado" caem; a
 * próxima entrada pede só a senha; a pessoa recebe o aviso por e-mail.
 */
final class ZerarDoisFatoresPeloSuporteUseCase
{
    public function __construct(
        private readonly MudancaComCorteDeSessoes $mudanca,
        private readonly TrilhaDosDoisFatores $trilha,
        private readonly AvisoDeSeguranca $aviso,
    ) {
    }

    public function executar(User $usuario): void
    {
        $this->mudanca->aplicar($usuario, function (User $u): void {
            $u->desligarDoisFatores();
            $this->trilha->registrar(TrilhaDosDoisFatores::ZERADO_PELO_SUPORTE, $u, [], peloConsole: true);
        });
        $this->aviso->enviar($usuario, AvisoDeSeguranca::ZERADA_PELO_SUPORTE);
    }
}
