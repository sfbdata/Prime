<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Service\VisibilidadeDasConversas;
use Doctrine\ORM\EntityManagerInterface;

/** Abrir a conversa na central marca lida (desenho, `mudar(id, {lido:true})`): some o contador verde da lista. */
final readonly class MarcarConversaLidaUseCase
{
    public function __construct(
        private EntityManagerInterface $em,
        private ConversaDoWhatsappRepository $conversas,
        private VisibilidadeDasConversas $visibilidade,
    ) {
    }

    /** @throws ConversaNaoEncontrada */
    public function executar(User $usuario, Tenant $tenant, int $conversaId): void
    {
        $conversa = $this->conversas->doEscritorio($tenant, $conversaId);
        if (null === $conversa || !$this->visibilidade->podeVer($usuario, $tenant, $conversa)) {
            throw new ConversaNaoEncontrada();
        }
        if (!$conversa->isLida()) {
            $conversa->marcarLida();
            $this->em->flush();
        }
    }
}
