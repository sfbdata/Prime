<?php

declare(strict_types=1);

namespace App\Whatsapp\Exception;

/**
 * O token guardado da conexão não abre: conexão sem número, blob adulterado, de outro escritório ou de outro número,
 * ou cifrado com outra chave. Quem recebe trata como "reconecte o WhatsApp"; a mensagem não carrega dado do blob.
 */
final class TokenIlegivel extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('O acesso guardado do WhatsApp não pôde ser lido. Conecte o número de novo.');
    }
}
