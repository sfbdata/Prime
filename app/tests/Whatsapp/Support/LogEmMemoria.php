<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Support;

use Psr\Log\AbstractLogger;

/** Logger de memória: o teste confere que o log tem o código da Meta e nunca o token nem o PIN. */
final class LogEmMemoria extends AbstractLogger
{
    /** @var list<array{nivel: mixed, mensagem: string, contexto: array<mixed>}> */
    public array $registros = [];

    /** @param array<mixed> $context */
    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->registros[] = ['nivel' => $level, 'mensagem' => (string) $message, 'contexto' => $context];
    }

    public function tudoComoTexto(): string
    {
        return (string) json_encode($this->registros, \JSON_UNESCAPED_UNICODE);
    }
}
