<?php

declare(strict_types=1);

namespace App\Shared\DepositoDeBackup;

use App\Shared\Armazenamento\Exception\FalhaDeArmazenamento;

/**
 * O depósito remoto recusou, não respondeu, ou o que ficou gravado não confere. É uma {@see FalhaDeArmazenamento}:
 * pane, nunca "o arquivo não existe".
 *
 * A mensagem leva só a operação, o status HTTP e o código do S3: nunca credencial, URL assinada nem corpo de resposta.
 */
final class FalhaNoDeposito extends FalhaDeArmazenamento
{
    /** @param bool $passageira vale tentar de novo (rede, 5xx, limite de requisições)? */
    public function __construct(string $mensagem, public readonly bool $passageira = false, ?\Throwable $anterior = null)
    {
        parent::__construct($mensagem, 0, $anterior);
    }
}
