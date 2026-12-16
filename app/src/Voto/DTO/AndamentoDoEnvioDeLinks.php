<?php

declare(strict_types=1);

namespace App\Voto\DTO;

/**
 * Andamento do "Enviar links por e-mail" da última rodada: quantas unidades foram para a fila, quantas já saíram, quantas
 * falharam de vez e se acabou. Só números: nada de nome, e-mail nem link.
 */
final readonly class AndamentoDoEnvioDeLinks
{
    public function __construct(
        public bool $existe,
        public int $total,
        public int $enviados,
        public int $falhas,
        public bool $concluido,
        /** O "Faltam N" da tela: unidades aptas com e-mail e ainda sem o link atual enviado. */
        public int $faltam = 0,
        /** Passaram 10 minutos sem resultado novo e ainda há unidade da rodada sem resultado: o envio parou. */
        public bool $parado = false,
        /** Unidades da rodada ainda sem resultado final. */
        public int $restantes = 0,
    ) {
    }

    public static function nenhum(int $faltam = 0): self
    {
        return new self(false, 0, 0, 0, true, $faltam);
    }

    /** @return array{existe: bool, total: int, enviados: int, falhas: int, concluido: bool, faltam: int, parado: bool, restantes: int} */
    public function paraJson(): array
    {
        return ['existe' => $this->existe, 'total' => $this->total, 'enviados' => $this->enviados, 'falhas' => $this->falhas, 'concluido' => $this->concluido, 'faltam' => $this->faltam, 'parado' => $this->parado, 'restantes' => $this->restantes];
    }
}
