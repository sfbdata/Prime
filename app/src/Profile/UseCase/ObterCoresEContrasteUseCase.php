<?php

declare(strict_types=1);

namespace App\Profile\UseCase;

use App\Dashboard\Repository\PreferenciaDoUsuarioRepository;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Profile\Preferencia\CoresEContraste;

/** Cores e contraste do usuário LOGADO neste escritório. Sem linha, `{cor: padrao, dalt: nao}`. */
final class ObterCoresEContrasteUseCase
{
    public function __construct(
        private readonly PreferenciaDoUsuarioRepository $preferencias,
    ) {
    }

    /** @return array{cor: string, dalt: string} */
    public function executar(Tenant $tenant, User $usuario): array
    {
        $chave = GravarCoresEContrasteUseCase::CHAVE;

        return CoresEContraste::normalizar($this->preferencias->valoresDoUsuario($tenant, $usuario, [$chave])[$chave] ?? null);
    }
}
