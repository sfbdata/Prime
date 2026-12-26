<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Exception\ConversaNaoEncontrada;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Service\DigitandoNaCentral;
use App\Whatsapp\Service\VisibilidadeDasConversas;

/**
 * Quem escreve na caixa de resposta avisa os colegas: "{quem} digitando…" na lista e no cabeçalho (desenho 22, F74).
 * Só em conversa que a pessoa vê; nada vai ao banco nem à trilha (é presença de segundos, não fato do atendimento).
 */
final readonly class MarcarDigitandoUseCase
{
    public function __construct(
        private ConversaDoWhatsappRepository $conversas,
        private VisibilidadeDasConversas $visibilidade,
        private DigitandoNaCentral $digitando,
    ) {
    }

    /** @throws ConversaNaoEncontrada */
    public function executar(User $usuario, Tenant $tenant, int $conversaId): void
    {
        $conversa = $this->conversas->doEscritorio($tenant, $conversaId);
        if (null === $conversa || !$this->visibilidade->podeVer($usuario, $tenant, $conversa)) {
            throw new ConversaNaoEncontrada();
        }
        $this->digitando->marcar($tenant, (int) $conversa->getId(), $usuario);
    }
}
