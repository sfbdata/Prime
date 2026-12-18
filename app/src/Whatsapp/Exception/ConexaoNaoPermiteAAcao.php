<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/**
 * A conexão do escritório não está na situação que a ação pede (concluir sem o aceite, trocar o nome sem número
 * conectado, número já usado por outro escritório). A mensagem é a chave do catálogo. Vira 409.
 */
final class ConexaoNaoPermiteAAcao extends \RuntimeException
{
    public function __construct(string $chave)
    {
        parent::__construct($chave);
    }
}
