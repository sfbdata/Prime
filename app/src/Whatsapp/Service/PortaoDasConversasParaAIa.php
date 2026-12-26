<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Master\Service\RecursosDoSistema;
use App\Service\PermissionChecker;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Exception\WhatsappForaDoAlcance;
use App\Whatsapp\Repository\ConfiguracaoDoWhatsappRepository;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;

/**
 * As travas do WhatsApp para a IA, com escritório EXPLÍCITO (PR 2.7 "Perguntar ao Claude" e PR 2.8 ferramentas do
 * conector, spec whatsapp-api-oficial-1812, B12). O conector MCP roda sem sessão: nada aqui lê a sessão.
 *
 * Todas valem juntas e nenhuma tem passe de Master: a chave `whatsapp` do Master ligada, o escritório liberado pelo Master,
 * `modules.whatsapp.view` de quem pede e o acesso que NÃO vem só do papel de Master (B5, {@see MasterNaoLeConversas}).
 * A conversa pelo id ainda passa pela B4 ({@see VisibilidadeDasConversas::podeVer}): a que a pessoa não vê é 404.
 */
final readonly class PortaoDasConversasParaAIa
{
    public const CHAVE_DO_RECURSO = 'whatsapp';
    public const MODULO = 'whatsapp';

    public function __construct(
        private RecursosDoSistema $recursos,
        private ConfiguracaoDoWhatsappRepository $configuracoes,
        private PermissionChecker $permissionChecker,
        private MasterNaoLeConversas $masterNaoLe,
        private ConversaDoWhatsappRepository $conversas,
        private VisibilidadeDasConversas $visibilidade,
    ) {
    }

    public function alcanca(User $usuario, Tenant $tenant): bool
    {
        return $this->recursos->estaAtivo(self::CHAVE_DO_RECURSO)
            && $this->configuracoes->doEscritorio($tenant)?->isLiberadoPeloMaster() === true
            && $this->permissionChecker->canAccessModule($usuario, $tenant, self::MODULO)
            && !$this->masterNaoLe->soMaster($usuario, $tenant);
    }

    /** @throws WhatsappForaDoAlcance */
    public function exigir(User $usuario, Tenant $tenant): void
    {
        if (!$this->alcanca($usuario, $tenant)) {
            throw new WhatsappForaDoAlcance();
        }
    }

    /**
     * A conversa do escritório que a pessoa vê, depois das travas.
     *
     * @throws WhatsappForaDoAlcance
     * @throws ConversaNaoEncontrada
     */
    public function conversa(User $usuario, Tenant $tenant, int $conversaId): ConversaDoWhatsapp
    {
        $this->exigir($usuario, $tenant);
        $conversa = $this->conversas->doEscritorio($tenant, $conversaId);
        if (null === $conversa || !$this->visibilidade->podeVer($usuario, $tenant, $conversa)) {
            throw new ConversaNaoEncontrada();
        }

        return $conversa;
    }
}
