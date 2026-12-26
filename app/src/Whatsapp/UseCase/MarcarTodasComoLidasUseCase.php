<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Repository\ConversaDoWhatsappRepository;
use App\Whatsapp\Service\VisibilidadeDasConversas;

/**
 * "Marcar todas como lidas" (engrenagem da central): só as conversas que a pessoa vê (B4), do escritório dela. Não vai
 * para a trilha (lida e não lida não são registradas). Devolve quantas mudaram.
 */
final readonly class MarcarTodasComoLidasUseCase
{
    public function __construct(
        private ConversaDoWhatsappRepository $conversas,
        private VisibilidadeDasConversas $visibilidade,
    ) {
    }

    public function executar(User $usuario, Tenant $tenant): int
    {
        $consulta = $this->conversas->consultaDasNaoLidas($tenant, 'c');
        $this->visibilidade->restringir($consulta, 'c', $usuario, $tenant);
        $ids = array_map('intval', array_column($consulta->getQuery()->getScalarResult(), 'id'));

        return $this->conversas->marcarLidas($tenant, $ids);
    }
}
