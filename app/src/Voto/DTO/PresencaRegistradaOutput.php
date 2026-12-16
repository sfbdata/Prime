<?php

declare(strict_types=1);

namespace App\Voto\DTO;

/** Resposta da presença pela cédula. `registrada` é false fora da janela, para a unidade não apta e para a equipe. */
final readonly class PresencaRegistradaOutput
{
    public function __construct(
        public bool $registrada,
        public ?\DateTimeImmutable $em = null,
    ) {
    }

    /** @return array{registrada: bool, em: string|null} */
    public function paraJson(): array
    {
        return ['registrada' => $this->registrada, 'em' => $this->em?->format('H:i')];
    }
}
