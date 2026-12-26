<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Whatsapp\Entity\CampanhaDoWhatsapp;
use App\Whatsapp\Exception\PedidoRecusadoNoWhatsapp;
use App\Whatsapp\Repository\CampanhaDoWhatsappRepository;
use App\Whatsapp\Repository\DestinoDaCampanhaRepository;
use App\Whatsapp\Service\PrimarioDoWhatsapp;

/**
 * O andamento de um envio para a aba Envios (desenho 22): "i de N", enviadas, entregues, lidas, falhas e quem ficou
 * fora por motivo. Só o primário (§5). Não grava nada.
 */
final readonly class ConsultarCampanhaDoWhatsappUseCase
{
    public function __construct(
        private CampanhaDoWhatsappRepository $campanhas,
        private DestinoDaCampanhaRepository $destinos,
        private PrimarioDoWhatsapp $primario,
    ) {
    }

    /**
     * @return array{campanha: CampanhaDoWhatsapp, feitos: int, total: int, numeros: array<string, mixed>}
     */
    public function executar(User $usuario, Tenant $tenant, int $campanhaId): array
    {
        $this->primario->exigir($usuario, $tenant);
        $campanha = $this->campanhas->doEscritorioPorId($tenant, $campanhaId)
            ?? throw new PedidoRecusadoNoWhatsapp('Envio não encontrado.');
        $numeros = $this->destinos->numeros($campanha);

        return [
            'campanha' => $campanha,
            'feitos' => max(0, $campanha->getTotal() - $numeros['na_fila']),
            'total' => $campanha->getTotal(),
            'numeros' => $numeros,
        ];
    }
}
