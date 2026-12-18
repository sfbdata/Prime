<?php

declare(strict_types=1);

namespace App\Tests\Whatsapp\Falso;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/** Guarda o que foi para a fila, com a espera de cada mensagem, sem levar a nenhum handler. */
final class BarramentoFalso implements MessageBusInterface
{
    /** @var list<array{mensagem: object, espera: int}> */
    public array $enviadas = [];

    public function dispatch(object $message, array $stamps = []): Envelope
    {
        $envelope = Envelope::wrap($message, $stamps);
        $this->enviadas[] = ['mensagem' => $envelope->getMessage(), 'espera' => $envelope->last(DelayStamp::class)?->getDelay() ?? 0];

        return $envelope;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $classe
     *
     * @return list<array{mensagem: T, espera: int}>
     */
    public function doTipo(string $classe): array
    {
        /** @var list<array{mensagem: T, espera: int}> */
        return array_values(array_filter($this->enviadas, static fn (array $e): bool => $e['mensagem'] instanceof $classe));
    }
}
