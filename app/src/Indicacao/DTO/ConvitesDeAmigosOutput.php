<?php

declare(strict_types=1);

namespace App\Indicacao\DTO;

/**
 * Os contadores e a lista "Convites enviados" da tela Convidar Amigos (desenho 19 VS 30.11.26). Os contadores saem da
 * própria lista, como no desenho: ENVIADOS é o total, depois ACEITOS, AGUARDANDO (em aberto) e EXPIRADOS OU CANCELADOS.
 */
final class ConvitesDeAmigosOutput
{
    /** @param list<ConviteDeAmigoOutput> $convites */
    public function __construct(
        public readonly array $convites,
    ) {
    }

    public function enviados(): int
    {
        return \count($this->convites);
    }

    public function aceitos(): int
    {
        return $this->contar(ConviteDeAmigoOutput::ACEITO);
    }

    public function aguardando(): int
    {
        return $this->contar(ConviteDeAmigoOutput::ENVIADO);
    }

    public function expiradosOuCancelados(): int
    {
        return $this->contar(ConviteDeAmigoOutput::EXPIRADO) + $this->contar(ConviteDeAmigoOutput::CANCELADO);
    }

    /** "Limpar concluídos" só tem o que fazer com algum convite que não está em aberto. */
    public function temConcluidos(): bool
    {
        return $this->aguardando() < $this->enviados();
    }

    private function contar(string $situacao): int
    {
        return \count(array_filter($this->convites, static fn (ConviteDeAmigoOutput $c): bool => $c->situacao === $situacao));
    }
}
