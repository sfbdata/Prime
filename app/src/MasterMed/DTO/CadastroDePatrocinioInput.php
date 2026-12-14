<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

use App\Entity\Auth\User;

/**
 * O que o Master digitou na janela "Novo patrocínio" (desenho 21, `#novoPat`): os textos como vieram (o
 * {@see \App\MasterMed\Service\LeitorDosDadosDoPatrocinio} confere tudo). `inicio` e `fim` são datas `AAAA-MM-DD`; `ufs` é a
 * lista de UFs separadas por vírgula, vazia para todas as contas.
 */
final class CadastroDePatrocinioInput
{
    public function __construct(
        public readonly string $patrocinador,
        public readonly string $segmento,
        public readonly string $peca,
        public readonly string $valor,
        public readonly string $inicio,
        public readonly string $fim,
        public readonly string $ufs,
        public readonly User $cadastradoPor,
    ) {
    }
}
