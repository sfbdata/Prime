<?php

declare(strict_types=1);

namespace App\Whatsapp\Service;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\ConversaDoWhatsapp;
use App\Whatsapp\Exception\AtendimentoDeOutraPessoaException;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;

/**
 * A conversa pelo id, só se for do escritório e se a pessoa a vê (B4, {@see VisibilidadeDasConversas}). Senão, "não
 * encontrada", sem dizer qual dos dois: a rota responde 404. Primeiro passo de toda ação do atendimento (PR 2.3).
 */
final readonly class ConversaVisivel
{
    public function __construct(
        private ConversaDoWhatsappRepository $conversas,
        private VisibilidadeDasConversas $visibilidade,
    ) {
    }

    /** @throws ConversaNaoEncontrada */
    public function buscar(User $usuario, Tenant $tenant, int $conversaId): ConversaDoWhatsapp
    {
        $conversa = $conversaId > 0 ? $this->conversas->doEscritorio($tenant, $conversaId) : null;
        if (null === $conversa || !$this->visibilidade->podeVer($usuario, $tenant, $conversa)) {
            throw new ConversaNaoEncontrada();
        }

        return $conversa;
    }

    /**
     * A conversa visível, para mudar o atendimento: se ela está aberta com outra pessoa e quem pede não é o primário
     * (aviso V4, {@see VisibilidadeDasConversas::ehDeOutro}), a ação é recusada.
     *
     * @throws ConversaNaoEncontrada
     * @throws AtendimentoDeOutraPessoaException
     */
    public function buscarParaMudarOAtendimento(User $usuario, Tenant $tenant, int $conversaId): ConversaDoWhatsapp
    {
        $conversa = $this->buscar($usuario, $tenant, $conversaId);
        if ($this->visibilidade->ehDeOutro($usuario, $tenant, $conversa)) {
            throw new AtendimentoDeOutraPessoaException();
        }

        return $conversa;
    }
}
