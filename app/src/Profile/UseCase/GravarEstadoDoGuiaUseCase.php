<?php

declare(strict_types=1);

namespace App\Profile\UseCase;

use App\Dashboard\Repository\PreferenciaDoUsuarioRepository;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Profile\Exception\EstadoDoGuiaInvalidoException;
use App\Profile\Preferencia\EstadoDoGuia;

/**
 * Grava o estado do acesso guiado do usuário LOGADO neste escritório. Recebe um patch parcial (campos de
 * {@see EstadoDoGuia}: `nao`, `fim`, `fonte`, `trat`, `base`, `av`, `pro`, `sessao`), mescla com o que já está gravado
 * (nos níveis e nas fases, campo a campo, sem apagar os irmãos) e devolve o estado resultante.
 * Tipo errado ou chave desconhecida: {@see EstadoDoGuiaInvalidoException}, nada gravado.
 *
 * @phpstan-import-type Estado from EstadoDoGuia
 */
final class GravarEstadoDoGuiaUseCase
{
    public const CHAVE = 'guia.estado';

    public function __construct(
        private readonly PreferenciaDoUsuarioRepository $preferencias,
        private readonly ObterEstadoDoGuiaUseCase $obter,
    ) {
    }

    /** @return Estado */
    public function executar(Tenant $tenant, User $usuario, mixed $patch): array
    {
        try {
            $patch = EstadoDoGuia::exigirPatchValido($patch);
        } catch (\InvalidArgumentException) {
            throw new EstadoDoGuiaInvalidoException();
        }

        $estado = EstadoDoGuia::mesclar($this->obter->executar($tenant, $usuario), $patch);
        $this->preferencias->gravar($tenant, $usuario, self::CHAVE, $estado);

        return $estado;
    }
}
