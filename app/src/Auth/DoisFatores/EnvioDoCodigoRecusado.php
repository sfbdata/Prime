<?php

declare(strict_types=1);

namespace App\Auth\DoisFatores;

/**
 * O código por e-mail não saiu (spec entrada-google-apple-codigo-por-email, "Regras do código"): cedo demais para
 * reenviar (`espere`, com os segundos que faltam), limite de envios alcançado (`limite`, com os minutos até liberar)
 * ou falha do e-mail (`falhou`). Não é RuntimeException: os controllers tratam a chave ausente do servidor por ela.
 */
final class EnvioDoCodigoRecusado extends \DomainException
{
    public const ESPERE = 'espere';
    public const LIMITE = 'limite';
    public const FALHOU = 'falhou';

    private function __construct(public readonly string $motivo, public readonly int $segundos)
    {
        parent::__construct('Código da verificação em duas etapas não enviado: ' . $motivo . '.');
    }

    public static function espere(int $segundos): self
    {
        return new self(self::ESPERE, max(1, $segundos));
    }

    public static function limite(int $segundos): self
    {
        return new self(self::LIMITE, max(60, $segundos));
    }

    public static function falhou(): self
    {
        return new self(self::FALHOU, 0);
    }

    /** Para a mensagem: os minutos até liberar, arredondados para cima. */
    public function minutos(): int
    {
        return max(1, (int) ceil($this->segundos / 60));
    }
}
