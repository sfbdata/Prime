<?php

declare(strict_types=1);

namespace App\Profile\UseCase;

use App\Dashboard\Repository\PreferenciaDoUsuarioRepository;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Profile\Exception\AtalhosDoTopoInvalidosException;
use App\Profile\Preferencia\AtalhosDoTopo;

/**
 * Guarda a ordem e as marcas dos atalhos do topo do usuário LOGADO, no escritório da sessão. Valor: lista
 * `[{"k": string, "on": bool}]` só com chaves do {@see AtalhosDoTopo}, sem repetir, com ao menos uma ligada. `null`
 * apaga ("Restaurar padrão"). Qualquer outra coisa: {@see AtalhosDoTopoInvalidosException}, nada gravado.
 */
final class GravarAtalhosDoTopoUseCase
{
    public const CHAVE = 'topo.atalhos';

    public function __construct(
        private readonly PreferenciaDoUsuarioRepository $preferencias,
    ) {
    }

    public function executar(Tenant $tenant, User $usuario, mixed $atalhos): void
    {
        if ($atalhos === null) {
            $this->preferencias->apagarDoUsuario($tenant, $usuario, [self::CHAVE]);

            return;
        }

        try {
            $lista = AtalhosDoTopo::exigirValido($atalhos);
        } catch (\InvalidArgumentException) {
            throw new AtalhosDoTopoInvalidosException();
        }

        $this->preferencias->gravar($tenant, $usuario, self::CHAVE, $lista);
    }
}
