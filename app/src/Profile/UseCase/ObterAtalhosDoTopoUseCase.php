<?php

declare(strict_types=1);

namespace App\Profile\UseCase;

use App\Dashboard\Repository\PreferenciaDoUsuarioRepository;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Profile\Preferencia\AtalhosDoTopo;

/**
 * A lista completa (12) e normalizada dos atalhos do topo do usuário LOGADO neste escritório. Sem linha, o padrão.
 */
final class ObterAtalhosDoTopoUseCase
{
    public function __construct(
        private readonly PreferenciaDoUsuarioRepository $preferencias,
    ) {
    }

    /** @return list<array{k: string, on: bool}> */
    public function executar(Tenant $tenant, User $usuario): array
    {
        $chave = GravarAtalhosDoTopoUseCase::CHAVE;
        $valor = $this->preferencias->valoresDoUsuario($tenant, $usuario, [$chave])[$chave] ?? null;

        return $valor === null ? AtalhosDoTopo::padrao() : AtalhosDoTopo::normalizar($valor);
    }
}
