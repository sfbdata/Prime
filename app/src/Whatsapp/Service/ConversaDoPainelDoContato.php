<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Exception\ConversaDeOutroResponsavel;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;

/**
 * A conversa do painel "Dados do contato" (PR 2.4b), com as travas de toda rota do painel: do escritório e visível para
 * quem pede (B4, 404 igual para "não existe" e "não vê"). Para mudar alguma coisa, vale também o aviso V4: na conversa
 * aberta que outra pessoa conduz, só o primário mexe (o colaborador fala com a pessoa antes).
 */
final readonly class ConversaDoPainelDoContato
{
    public function __construct(
        private ConversaDoWhatsappRepository $conversas,
        private VisibilidadeDasConversas $visibilidade,
    ) {
    }

    /** @throws ConversaNaoEncontrada */
    public function paraVer(User $usuario, Tenant $tenant, int $conversaId): ConversaDoWhatsapp
    {
        $conversa = $this->conversas->doEscritorio($tenant, $conversaId);
        if (null === $conversa || !$this->visibilidade->podeVer($usuario, $tenant, $conversa)) {
            throw new ConversaNaoEncontrada();
        }

        return $conversa;
    }

    /**
     * @throws ConversaNaoEncontrada
     * @throws ConversaDeOutroResponsavel
     */
    public function paraMudar(User $usuario, Tenant $tenant, int $conversaId): ConversaDoWhatsapp
    {
        $conversa = $this->paraVer($usuario, $tenant, $conversaId);
        if ($this->visibilidade->ehDeOutro($usuario, $tenant, $conversa)) {
            throw new ConversaDeOutroResponsavel($conversa->getResponsavel()?->getFullName() ?? '');
        }

        return $conversa;
    }
}
