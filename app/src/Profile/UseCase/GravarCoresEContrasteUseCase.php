<?php

declare(strict_types=1);

namespace App\Profile\UseCase;

use App\Dashboard\Repository\PreferenciaDoUsuarioRepository;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Profile\Exception\CoresEContrasteInvalidasException;
use App\Profile\Preferencia\CoresEContraste;

/**
 * Grava cores e contraste do usuário LOGADO neste escritório. Recebe um patch parcial `{cor?, dalt?}`, mescla com o
 * que já está gravado e devolve o estado resultante; `null` volta ao padrão (Restaurar padrão do modal).
 * Valor fora da lista ou chave desconhecida: {@see CoresEContrasteInvalidasException}, nada gravado.
 */
final class GravarCoresEContrasteUseCase
{
    public const CHAVE = 'aparencia.cores';

    public function __construct(
        private readonly PreferenciaDoUsuarioRepository $preferencias,
        private readonly ObterCoresEContrasteUseCase $obter,
    ) {
    }

    /** @return array{cor: string, dalt: string} */
    public function executar(Tenant $tenant, User $usuario, mixed $patch): array
    {
        if ($patch === null) {
            $this->preferencias->apagarDoUsuario($tenant, $usuario, [self::CHAVE]);

            return CoresEContraste::padrao();
        }

        try {
            $patch = CoresEContraste::exigirPatchValido($patch);
        } catch (\InvalidArgumentException) {
            throw new CoresEContrasteInvalidasException();
        }

        $estado = CoresEContraste::normalizar($patch + $this->obter->executar($tenant, $usuario));
        $this->preferencias->gravar($tenant, $usuario, self::CHAVE, $estado);

        return $estado;
    }
}
