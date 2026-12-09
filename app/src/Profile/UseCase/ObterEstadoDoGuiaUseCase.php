<?php

declare(strict_types=1);

namespace App\Profile\UseCase;

use App\Dashboard\Repository\PreferenciaDoUsuarioRepository;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Profile\Preferencia\EstadoDoGuia;

/**
 * O estado do acesso guiado do usuário LOGADO neste escritório. Sem linha, {@see EstadoDoGuia::padrao()}.
 *
 * @phpstan-import-type Estado from EstadoDoGuia
 */
final class ObterEstadoDoGuiaUseCase
{
    public function __construct(
        private readonly PreferenciaDoUsuarioRepository $preferencias,
    ) {
    }

    /** @return Estado */
    public function executar(Tenant $tenant, User $usuario): array
    {
        $chave = GravarEstadoDoGuiaUseCase::CHAVE;

        return EstadoDoGuia::normalizar($this->preferencias->valoresDoUsuario($tenant, $usuario, [$chave])[$chave] ?? null);
    }
}
