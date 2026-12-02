<?php

declare(strict_types=1);

namespace App\Profile\UseCase;

use App\Dashboard\Repository\PreferenciaDoUsuarioRepository;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Profile\Preferencia\NomesDasColunas;

/** Nomes das colunas do Expediente do usuário LOGADO neste escritório: só as renomeadas. Sem linha, `[]`. */
final class ObterNomesDasColunasUseCase
{
    public function __construct(
        private readonly PreferenciaDoUsuarioRepository $preferencias,
    ) {
    }

    /** @return array<string, string> */
    public function executar(Tenant $tenant, User $usuario): array
    {
        $chave = GravarNomesDasColunasUseCase::CHAVE;

        return NomesDasColunas::normalizar($this->preferencias->valoresDoUsuario($tenant, $usuario, [$chave])[$chave] ?? null);
    }
}
