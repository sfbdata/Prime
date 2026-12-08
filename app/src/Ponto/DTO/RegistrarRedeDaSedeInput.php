<?php

declare(strict_types=1);

namespace App\Ponto\DTO;

use App\Entity\Auth\User;
use App\Entity\Tenant\Sede;
use App\Entity\Tenant\Tenant;
use App\Ponto\Service\EnvioLidoDaBatida;
use App\Ponto\Service\PosicaoNaCerca;

/**
 * A batida aceita pelo GPS dentro de uma sede, de que o Ponto aprende a rede (spec
 * `ponto-sem-gps-rede-do-escritorio.md` §3.3): a pessoa e o escritório da sessão, a sede que aceitou, o IP do pedido e
 * a chegada ao servidor. O IP só existe aqui, em memória: o UseCase o embaralha antes de gravar.
 */
final class RegistrarRedeDaSedeInput
{
    public function __construct(
        public readonly User $pessoa,
        public readonly Tenant $escritorio,
        public readonly Sede $sede,
        public readonly ?string $ip,
        public readonly \DateTimeImmutable $chegada,
    ) {
    }

    /**
     * A1 e A2: só a batida que entrou pela cerca dentro de uma sede, com a distância até o raio, enviada na hora. Nulo
     * para home office e geolocalização desligada (sem posição), trabalho externo, aceita só pela margem e fila sem
     * internet.
     */
    public static function daBatidaAceita(User $pessoa, Tenant $escritorio, ?PosicaoNaCerca $posicao, bool $trabalhoExterno, EnvioLidoDaBatida $envio, ?string $ip): ?self
    {
        if ($posicao === null || $posicao->sede === null || !$posicao->estaDentro() || $posicao->aceitaPelaMargem() || $trabalhoExterno || $envio->semInternet) {
            return null;
        }

        return new self($pessoa, $escritorio, $posicao->sede, $ip, $envio->chegada);
    }
}
