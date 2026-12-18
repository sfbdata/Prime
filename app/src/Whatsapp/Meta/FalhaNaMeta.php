<?php

declare(strict_types=1);

namespace App\Whatsapp\Meta;

/**
 * A Graph API respondeu erro ou não respondeu. `codigo` é o `error.code` da Meta (ex.: 131047 fora da janela, 130429
 * vazão, 190 token inválido) ou 0 sem resposta. Os códigos negativos são nossos, nunca vêm da Meta: mídia acima do
 * limite e app da Meta sem configuração, que tentar de novo não resolve. A mensagem é a da Meta, sem token: pode ir
 * para o log.
 */
final class FalhaNaMeta extends \RuntimeException
{
    public const SEM_RESPOSTA = 0;
    public const TOKEN_INVALIDO = 190;
    public const MIDIA_GRANDE_DEMAIS = -1;
    public const SEM_CONFIGURACAO = -2;

    public function __construct(
        public readonly int $codigo,
        string $mensagem,
        public readonly ?int $status = null,
        ?\Throwable $anterior = null,
    ) {
        parent::__construct($mensagem, $codigo, $anterior);
    }

    /** Erro que pode passar sozinho (rede, vazão, 5xx): a fila tenta de novo. */
    public function passageira(): bool
    {
        return self::SEM_RESPOSTA === $this->codigo || 130429 === $this->codigo || ($this->status ?? 0) >= 500;
    }
}
