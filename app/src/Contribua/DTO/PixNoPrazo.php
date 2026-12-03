<?php

declare(strict_types=1);

namespace App\Contribua\DTO;

use App\Contribua\Enum\EstadoDoPixNoPrazo;

/** Resposta de "encerrar o Pix vencido": o estado e, dentro do prazo, os segundos que faltam (contados no servidor). */
final readonly class PixNoPrazo
{
    public function __construct(
        public EstadoDoPixNoPrazo $estado,
        public ?int $segundosRestantes = null,
    ) {
    }

    /** @return array{estado: string, segundosRestantes: ?int} */
    public function paraJson(): array
    {
        return ['estado' => $this->estado->value, 'segundosRestantes' => $this->segundosRestantes];
    }
}
