<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Exception\ConexaoNaoPermiteAAcao;
use App\Whatsapp\Exception\SoOPrimarioConfiguraOWhatsapp;
use App\Whatsapp\Exception\WhatsappNaoConfiguradoNoServidor;
use App\Whatsapp\Meta\ClienteDaMeta;
use App\Whatsapp\Meta\FalhaNaMeta;
use App\Whatsapp\Meta\PerfilComercial;
use App\Whatsapp\Repository\ConexaoWhatsappRepository;
use App\Whatsapp\Service\PassosDaConexaoNaMeta;
use App\Whatsapp\Service\PrimarioNaConexaoDoWhatsapp;

/**
 * A foto do perfil do WhatsApp, lida na Meta a cada pedido (decisão A20 da spec whatsapp-api-oficial-1812): nada é
 * guardado. A URL expira, então nunca vai para log nem cache. Sem número conectado, sem chave ou com a Meta fora do ar,
 * a foto é nula: a tela mostra o lugar vazio, não um erro.
 */
final class LerPerfilDoWhatsappUseCase
{
    public function __construct(
        private readonly PrimarioNaConexaoDoWhatsapp $primario,
        private readonly ConexaoWhatsappRepository $conexoes,
        private readonly ClienteDaMeta $meta,
        private readonly PassosDaConexaoNaMeta $passos,
    ) {
    }

    /** @throws SoOPrimarioConfiguraOWhatsapp */
    public function executar(User $usuario, Tenant $tenant): PerfilComercial
    {
        $this->primario->exigir($usuario, $tenant);
        $conexao = $this->conexoes->doEscritorio($tenant);
        if (null === $conexao) {
            return new PerfilComercial(null);
        }
        try {
            // Direto na Meta, sem `naMeta()`: a falha aqui não é recusa e não precisa de linha de log.
            return $this->meta->lerPerfil($this->passos->acessoDaConectada($conexao));
        } catch (FalhaNaMeta|ConexaoNaoPermiteAAcao|WhatsappNaoConfiguradoNoServidor) {
            return new PerfilComercial(null);
        }
    }
}
