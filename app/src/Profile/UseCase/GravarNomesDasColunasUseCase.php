<?php

declare(strict_types=1);

namespace App\Profile\UseCase;

use App\Dashboard\Repository\PreferenciaDoUsuarioRepository;
use App\Entity\Auth\User;
use App\Entity\Tenant\Tenant;
use App\Profile\Exception\NomesDasColunasInvalidosException;
use App\Profile\Preferencia\NomesDasColunas;

/**
 * Grava os nomes das colunas do Expediente do usuário LOGADO neste escritório. Recebe o mapa inteiro `{coluna: nome}`
 * (o modal manda todos os campos de uma vez, então dois ajustes seguidos não se apagam) e devolve o que ficou gravado.
 * Mapa sem nenhum nome, ou `null` (Restaurar padrão), apaga a linha: todas as colunas voltam ao nome padrão.
 * Coluna desconhecida ou nome fora da regra: {@see NomesDasColunasInvalidosException}, nada gravado.
 */
final class GravarNomesDasColunasUseCase
{
    public const CHAVE = 'expediente.nomes_colunas';

    public function __construct(
        private readonly PreferenciaDoUsuarioRepository $preferencias,
    ) {
    }

    /** @return array<string, string> */
    public function executar(Tenant $tenant, User $usuario, mixed $mapa): array
    {
        if ($mapa !== null) {
            try {
                $nomes = NomesDasColunas::exigirMapaValido($mapa);
            } catch (\InvalidArgumentException) {
                throw new NomesDasColunasInvalidosException();
            }

            if ($nomes !== []) {
                $this->preferencias->gravar($tenant, $usuario, self::CHAVE, $nomes);

                return $nomes;
            }
        }

        $this->preferencias->apagarDoUsuario($tenant, $usuario, [self::CHAVE]);

        return [];
    }
}
