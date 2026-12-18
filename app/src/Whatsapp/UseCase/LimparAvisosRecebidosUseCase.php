<?php

declare(strict_types=1);

namespace App\Whatsapp\UseCase;

use App\Whatsapp\Repository\EventoRecebidoDoWhatsappRepository;
use Psr\Clock\ClockInterface;

/**
 * Apaga os ids de aviso da Meta com mais de 30 dias (`whatsapp_evento_recebido`). Eles só servem para o reenvio não
 * duplicar, e a Meta reenvia por até 7 dias. Devolve quantos saíram.
 */
final readonly class LimparAvisosRecebidosUseCase
{
    public const DIAS = 30;

    public function __construct(
        private EventoRecebidoDoWhatsappRepository $eventos,
        private ClockInterface $relogio,
    ) {
    }

    public function executar(): int
    {
        return $this->eventos->limparAntigos(\DateTimeImmutable::createFromInterface($this->relogio->now()), self::DIAS);
    }
}
