<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\MensagemDoWhatsapp;
use App\Whatsapp\Enum\TipoDeMensagem;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\MensagemNaoEncontrada;
use App\Whatsapp\Repository\MensagemDoWhatsappRepository;

/**
 * A mensagem que a pessoa clicou na central (botão direito, F69), com as regras da conversa dela: do escritório e
 * visível (B4), senão "não encontrada"; para mudar (estrela, destaque, apagar), a conversa aberta de outro
 * responsável só o primário mexe (V4), como na resposta. A reação nunca vira linha da conversa, então nunca é alvo.
 */
final readonly class MensagemNaCentral
{
    public function __construct(
        private MensagemDoWhatsappRepository $mensagens,
        private VisibilidadeDasConversas $visibilidade,
    ) {
    }

    /** @throws MensagemNaoEncontrada */
    public function visivel(User $usuario, Tenant $tenant, int $mensagemId): MensagemDoWhatsapp
    {
        $mensagem = $this->mensagens->doEscritorio($tenant, $mensagemId);
        if (null === $mensagem
            || TipoDeMensagem::Reacao === $mensagem->getTipo()
            || !$this->visibilidade->podeVer($usuario, $tenant, $mensagem->getConversa())) {
            throw new MensagemNaoEncontrada();
        }

        return $mensagem;
    }

    /**
     * @throws MensagemNaoEncontrada
     * @throws ConversaDeOutroResponsavel
     */
    public function paraMudar(User $usuario, Tenant $tenant, int $mensagemId): MensagemDoWhatsapp
    {
        $mensagem = $this->visivel($usuario, $tenant, $mensagemId);
        $conversa = $mensagem->getConversa();
        if ($this->visibilidade->ehDeOutro($usuario, $tenant, $conversa)) {
            throw new ConversaDeOutroResponsavel($conversa->getResponsavel()?->getFullName() ?? '');
        }

        return $mensagem;
    }
}
