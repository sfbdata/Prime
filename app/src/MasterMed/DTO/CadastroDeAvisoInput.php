<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

use App\Entity\Auth\User;

/**
 * O que o Master digitou na janela "Novo aviso" (desenho 21, `#novoAviso`): os textos como vieram (o
 * {@see \App\MasterMed\Service\LeitorDosDadosDoAviso} confere tudo). `expira` é a data `AAAA-MM-DD` do "Some em", vazia
 * para um aviso sem prazo.
 */
final class CadastroDeAvisoInput
{
    public function __construct(
        public readonly string $titulo,
        public readonly string $texto,
        public readonly string $expira,
        public readonly User $cadastradoPor,
    ) {
    }
}
