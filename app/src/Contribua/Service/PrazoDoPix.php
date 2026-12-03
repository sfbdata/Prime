<?php

declare(strict_types=1);

namespace App\Contribua\Service;

use App\Contribua\Entity\AssinaturaDeEspaco;
use Psr\Clock\ClockInterface;

/**
 * O "tempo limite para conclusão do pagamento" do Pix recorrente: o servidor decide se venceu, a tela só mostra.
 * O prazo mora em {@see AssinaturaDeEspaco::pixVenceEm()}; aqui só entra o relógio (injetado, para o teste fixar a hora).
 * No instante exato do vencimento o Pix já está vencido.
 */
final class PrazoDoPix
{
    public function __construct(private readonly ClockInterface $relogio)
    {
    }

    public function venceu(AssinaturaDeEspaco $pedido): bool
    {
        return $this->relogio->now() >= $pedido->pixVenceEm();
    }

    /** Segundos que faltam (nunca negativo), contados no servidor. */
    public function segundosRestantes(AssinaturaDeEspaco $pedido): int
    {
        return max(0, $pedido->pixVenceEm()->getTimestamp() - $this->relogio->now()->getTimestamp());
    }

    /** Pedidos criados até este instante já venceram (filtro grosso da conciliação; `venceu` decide pedido a pedido). */
    public function criadosAteVencer(): \DateTimeImmutable
    {
        return $this->relogio->now()->modify('-' . AssinaturaDeEspaco::MINUTOS_DO_PIX . ' minutes');
    }
}
