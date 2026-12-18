<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Master\Service\RecursosDoSistema;
use App\Service\Tenant\TenantContext;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;

/**
 * A trava da liberação por escritório (spec whatsapp-api-oficial-1812, A8 e A17): o WhatsApp só abre no escritório que
 * o Master liberou na aba "WhatsApp" do painel. Soma-se às outras travas (a chave `whatsapp` de Telas e recursos e a
 * permissão `modules.whatsapp.view`); não substitui nenhuma.
 *
 * O Master passa sempre, como na chave do catálogo: ele confere a tela antes de liberar. Os demais precisam da
 * configuração do escritório da sessão com `liberado_pelo_master`; sem escritório ou sem linha, não está liberado.
 */
final class LiberacaoDoWhatsappNoEscritorio
{
    public function __construct(
        private readonly RecursosDoSistema $recursos,
        private readonly TenantContext $tenantContext,
        private readonly ConfiguracaoDoWhatsappRepository $configuracoes,
    ) {
    }

    public function liberadoParaOUsuarioAtual(): bool
    {
        if ($this->recursos->usuarioEhMaster()) {
            return true;
        }
        $tenant = $this->tenantContext->getCurrentTenant();

        return $tenant !== null && $this->configuracoes->doEscritorio($tenant)?->isLiberadoPeloMaster() === true;
    }
}
