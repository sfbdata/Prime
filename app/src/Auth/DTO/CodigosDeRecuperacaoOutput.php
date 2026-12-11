<?php

declare(strict_types=1);

namespace App\Auth\DTO;

/**
 * Os oito códigos de recuperação, para mostrar uma vez só (na ativação e ao gerar novos). `corte` é o instante em que
 * as outras sessões caíram (só na ativação): o controller marca a sessão atual logo depois dele.
 */
final readonly class CodigosDeRecuperacaoOutput
{
    /** @param list<string> $codigos */
    public function __construct(
        #[\SensitiveParameter]
        public array $codigos,
        public ?\DateTimeImmutable $corte = null,
    ) {
    }
}
