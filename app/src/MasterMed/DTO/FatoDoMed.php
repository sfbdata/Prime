<?php

declare(strict_types=1);

namespace App\MasterMed\DTO;

/**
 * Um fato do Med que passou pelo envelope e pela lista fechada (spec master-med 7.1 e 8). `dados` traz só as chaves
 * do tipo, já conferidas; `aconteceuEm` está em UTC.
 */
final class FatoDoMed
{
    /** @param array<string, mixed> $dados */
    public function __construct(
        public readonly string $idDaMensagem,
        public readonly int $versao,
        public readonly string $tipo,
        public readonly \DateTimeImmutable $aconteceuEm,
        public readonly array $dados,
    ) {
    }

    /** A família do tipo, o que vem antes do ponto (`conta`, `usuario`, `ordem`...). */
    public function familia(): string
    {
        return explode('.', $this->tipo, 2)[0];
    }

    public function inteiro(string $campo): int
    {
        $valor = $this->dados[$campo];
        \assert(\is_int($valor));

        return $valor;
    }

    public function inteiroOuNulo(string $campo): ?int
    {
        $valor = $this->dados[$campo];
        \assert($valor === null || \is_int($valor));

        return $valor;
    }

    public function texto(string $campo): string
    {
        $valor = $this->dados[$campo];
        \assert(\is_string($valor));

        return $valor;
    }

    public function textoOuNulo(string $campo): ?string
    {
        $valor = $this->dados[$campo];
        \assert($valor === null || \is_string($valor));

        return $valor;
    }
}
