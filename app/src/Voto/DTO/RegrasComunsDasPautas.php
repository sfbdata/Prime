<?php

declare(strict_types=1);

namespace App\Voto\DTO;

use App\Voto\Enum\OrdemDasCandidaturas;
use App\Voto\Enum\SigiloDoVoto;

/**
 * O que as pautas do rascunho têm em comum, para a etapa "Regras e prazo" e para a revisão. Nulo = as pautas diferem (cada
 * uma fica com a sua, a não ser que a pessoa escolha um valor para todas). Sem pautas, `temPautas` é falso.
 */
final readonly class RegrasComunsDasPautas
{
    /** @param list<string>|null $grupos */
    private function __construct(
        public bool $temPautas,
        public ?SigiloDoVoto $sigilo,
        public ?bool $programada,
        public ?\DateTimeImmutable $abreEm,
        public ?\DateTimeImmutable $encerraEm,
        public ?array $grupos,
        public ?OrdemDasCandidaturas $ordem,
    ) {
    }

    /** @param list<PautaNoPainel> $pautas */
    public static function de(array $pautas): self
    {
        $primeira = $pautas[0] ?? null;
        if (null === $primeira) {
            return new self(false, SigiloDoVoto::Secreto, false, null, null, [], OrdemDasCandidaturas::Fixa);
        }
        $iguais = static fn (callable $valor): bool => \count(array_unique(array_map(static fn (PautaNoPainel $p): string => $valor($p), $pautas))) < 2;
        $mesmoHorario = $iguais(static fn (PautaNoPainel $p): string => ($p->getAbreEm()?->format('c') ?? '') . '|' . ($p->getEncerraEm()?->format('c') ?? ''));

        return new self(
            true,
            $iguais(static fn (PautaNoPainel $p): string => $p->getSigilo()->value) ? $primeira->getSigilo() : null,
            $mesmoHorario ? $primeira->programada() : null,
            $mesmoHorario ? $primeira->getAbreEm() : null,
            $mesmoHorario ? $primeira->getEncerraEm() : null,
            $iguais(static fn (PautaNoPainel $p): string => json_encode($p->getGrupos(), \JSON_THROW_ON_ERROR)) ? $primeira->getGrupos() : null,
            $iguais(static fn (PautaNoPainel $p): string => $p->getOrdemDasCandidaturas()->value) ? $primeira->getOrdemDasCandidaturas() : null,
        );
    }
}
