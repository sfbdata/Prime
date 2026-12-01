<?php

declare(strict_types=1);

namespace App\Ponto\DTO;

use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;

/**
 * A decisão da janela "Cadastro facial" (M19.1): "Continuar" com a caixa marcada (autoriza) ou "Não autorizo". A
 * pessoa e o escritório são os da sessão, nunca um id do pedido. O IP e o navegador vêm do pedido, como prova do
 * aceite, sem validação: a entidade tira o UTF-8 inválido e o NUL e corta no tamanho da coluna.
 */
final class DecisaoFacialInput
{
    public function __construct(
        public readonly User $pessoa,
        public readonly Tenant $escritorio,
        public readonly ?string $ip = null,
        public readonly ?string $navegador = null,
    ) {
    }
}
